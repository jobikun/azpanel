<?php
declare(strict_types=1);

use app\controller\AwsApi;
use app\controller\InternalCloudflareDns;
use app\service\AwsLaunchOptions;
use app\service\AwsPanelException;
use app\service\Ec2Ipv6;
use app\service\Ec2LaunchNetwork;
use Aws\Command;
use Aws\Ec2\Ec2Client;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;

require __DIR__ . '/../vendor/autoload.php';

$checks = 0;
function checkNetwork(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks++;
}

function rejectsNetwork(callable $operation, string $class = AwsPanelException::class): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        checkNetwork($error instanceof $class, 'Unexpected error: ' . $error);
        return $error;
    }
    throw new RuntimeException('Accepted an unsafe operation');
}

/** SDK request serialization, no network. */
function networkClient(array $steps, array &$calls): Ec2Client
{
    $mock = new MockHandler();
    foreach ($steps as $result) {
        $mock->append(static function ($cmd) use (&$calls, $result) {
            $calls[] = [$cmd->getName(), $cmd->toArray()];
            return is_array($result) ? new Result($result) : $result;
        });
    }
    return new Ec2Client([
        'region' => 'us-east-1', 'version' => 'latest', 'retries' => 0,
        'handler' => $mock, 'credentials' => ['key' => 'fixture', 'secret' => 'fixture'],
    ]);
}

$id = 'i-12345678';
$old = '2001:db8::10';
$new = '2001:db8::11';
$stable = '2001:db8::12';
function snapshot(array $addresses, string $eni = 'eni-12345678', bool $primary = false): array
{
    return ['Reservations' => [['Instances' => [[
        'InstanceId' => 'i-12345678', 'State' => ['Name' => 'running'], 'InstanceType' => 't3.small',
        'SubnetId' => 'subnet-12345678', 'VpcId' => 'vpc-12345678',
        'NetworkInterfaces' => [
            [
                'NetworkInterfaceId' => 'eni-22222222', 'Attachment' => ['DeviceIndex' => 1],
                'Ipv6Addresses' => [['Ipv6Address' => '2001:db8::99']],
            ],
            [
                'NetworkInterfaceId' => $eni, 'Attachment' => ['DeviceIndex' => 0, 'NetworkCardIndex' => 0],
                'SubnetId' => 'subnet-12345678', 'VpcId' => 'vpc-12345678',
                'Ipv6Addresses' => array_map(static fn($address) => ['Ipv6Address' => $address, 'IsPrimaryIpv6' => $primary], $addresses),
            ],
        ],
    ]]]]];
}
$subnet = ['Subnets' => [['Ipv6CidrBlockAssociationSet' => [[
    'Ipv6CidrBlock' => '2001:db8::/64', 'Ipv6CidrBlockState' => ['State' => 'associated'],
]]]]];
$routes = ['RouteTables' => [['RouteTableId' => 'rtb-12345678', 'Routes' => [['DestinationIpv6CidrBlock' => '::/0']]]]];
$assigned = ['AssignedIpv6Addresses' => [$new], 'NetworkInterfaceId' => 'eni-12345678'];
$calls = [];
$ec2 = networkClient([snapshot([$old, $stable]), $subnet, $routes, $routes, $assigned, snapshot([$old, $stable, $new]), [], snapshot([$stable, $new])], $calls);
$changed = Ec2Ipv6::change($ec2, $id, true, $old);
checkNetwork($changed['old_ip'] === $old && $changed['new_ip'] === $new && $changed['network_interface_id'] === 'eni-12345678', 'Primary ENI selected');
checkNetwork(array_column($calls, 0) === ['DescribeInstances', 'DescribeSubnets', 'DescribeRouteTables', 'DescribeRouteTables',
    'AssignIpv6Addresses', 'DescribeInstances', 'UnassignIpv6Addresses', 'DescribeInstances'], 'Verify before and after unassign');
checkNetwork($calls[4][1]['NetworkInterfaceId'] === 'eni-12345678' && $calls[6][1]['NetworkInterfaceId'] === 'eni-12345678'
    && $calls[6][1]['Ipv6Addresses'] === [$old], 'Only remove the selected address');
checkNetwork($calls[4][1]['@retries'] === 0 && $calls[6][1]['@retries'] === 0, 'No automatic replays');

foreach ([
    [snapshot([$old, $stable]), ''], [snapshot([$old]), $stable], [snapshot([$old], 'eni-12345678', true), $old],
] as [$result, $expected]) {
    $calls = [];
    $ec2 = networkClient([$result], $calls);
    rejectsNetwork(fn() => Ec2Ipv6::change($ec2, $id, true, $expected));
    checkNetwork(count($calls) === 1, 'Refuse ambiguous, stale and primary address replacement');
}
$calls = [];
$ec2 = networkClient([snapshot([$old]), $subnet, $routes, $routes, $assigned, snapshot([$old, $new], 'eni-22222223')], $calls);
rejectsNetwork(fn() => Ec2Ipv6::change($ec2, $id, true));
checkNetwork(!in_array('UnassignIpv6Addresses', array_column($calls, 0), true), 'Do not remove old IP after ENI change');
$calls = [];
$ec2 = networkClient([snapshot([]), $subnet, $routes, $routes, $assigned, snapshot([$new])], $calls);
checkNetwork(Ec2Ipv6::change($ec2, $id, false)['new_ip'] === $new, 'Add IPv6');
$calls = [];
$ec2 = networkClient([snapshot([$new])], $calls);
checkNetwork(Ec2Ipv6::change($ec2, $id, false)['old_ip'] === $new && count($calls) === 1, 'Idempotent add');
rejectsNetwork(fn() => Ec2Ipv6::change($ec2, 'invalid', true));
rejectsNetwork(fn() => AwsApi::getRegionOptStatus($ec2, 'unlisted'));
rejectsNetwork(fn() => AwsApi::enableRegion($ec2, 'us-east-1'));
checkNetwork(count($calls) === 1 && AwsApi::getQuota('invalid', '', '') === 'null', 'Reject unknown regions before SDK');
checkNetwork(AwsPanelException::message(new InvalidArgumentException('secret'), 'failed') === 'failed', 'No raw exception messages');

$plan = AwsLaunchOptions::build([
    'vm_name' => 'one,two,three,four,five,six', 'vm_location' => 'us-east-1', 'vm_size' => 't3.micro',
    'vm_image' => 'ubuntu-24.04', 'vm_disk_size' => '32', 'key_name' => 'demo',
    'management_cidr' => '192.0.2.8', 'ipv6_network' => 'true',
]) + ['imageId' => 'ami-12345678', 'device' => '/dev/sda1'];
$setup = [
    ['Vpc' => ['VpcId' => 'vpc-12345678']], ['Subnet' => ['SubnetId' => 'subnet-12345678']],
    [], [], ['Vpcs' => [['VpcId' => 'vpc-12345678', 'Ipv6CidrBlockAssociationSet' => [[
        'Ipv6CidrBlock' => '2001:db8::/56', 'Ipv6CidrBlockState' => ['State' => 'associated'],
    ]]]]], [], [], $subnet,
    ['InternetGateway' => ['InternetGatewayId' => 'igw-12345678']], [], [], $routes, [], [], ['GroupId' => 'sg-12345678'],
];
$launch = ['Instances' => [['InstanceId' => $id]]];
$steps = [...$setup, []];
foreach ($plan['instances'] as $instance) {
    array_push($steps, $launch, snapshot([$new]));
}
$calls = [];
$ec2 = networkClient($steps, $calls);
$batch = new Ec2LaunchNetwork($ec2);
foreach ($plan['instances'] as $instance) {
    $result = AwsApi::launch($ec2, $plan, $instance, $batch);
    checkNetwork($result['ipv6_addr'] === $new && $result['instance_id'] === $id, 'Primary IP on new instance');
}
$counts = array_count_values(array_column($calls, 0));
foreach (['CreateVpc', 'CreateSubnet', 'CreateInternetGateway', 'CreateSecurityGroup', 'AuthorizeSecurityGroupIngress'] as $operation) {
    checkNetwork($counts[$operation] === 1, $operation . ' once for six instances');
}
$tokens = [];
foreach ($calls as [$operation, $params]) {
    if ($operation === 'RunInstances') {
        $tokens[] = $params['ClientToken'];
        $nic = $params['NetworkInterfaces'][0];
        checkNetwork($nic['Groups'] === ['sg-12345678'] && $nic['SubnetId'] === 'subnet-12345678'
            && $params['@retries'] === 0, 'Shared network and one launch attempt');
    }
}
checkNetwork(count(array_unique($tokens)) === 6, 'Independent idempotency token per instance');

$rejection = new AwsException('secret', new Command('RunInstances'), [
    'code' => 'VcpuLimitExceeded', 'response' => new Response(400),
]);
$timeout = new AwsException('secret', new Command('RunInstances'), ['connection_error' => true]);
$cleanup = ['DeleteSecurityGroup', 'DeleteSubnet', 'DetachInternetGateway', 'DeleteInternetGateway', 'DeleteVpc'];
foreach ([
    [[$timeout], true], [[[], $rejection], true], [[[], $timeout], false],
    [[[], $launch, snapshot([$new]), $rejection], false],
] as [$scenario, $rollback]) {
    $calls = [];
    $ec2 = networkClient([...$setup, ...$scenario, [], [], [], [], []], $calls);
    $batch = new Ec2LaunchNetwork($ec2);
    if (count($scenario) === 4) {
        AwsApi::launch($ec2, $plan, $plan['instances'][0], $batch);
    }
    $error = rejectsNetwork(fn() => AwsApi::launch($ec2, $plan, $plan['instances'][1], $batch), AwsException::class);
    checkNetwork(AwsPanelException::message($error, 'failed') === 'failed', 'Hide raw AWS errors');
    $deletes = array_values(array_intersect(array_column($calls, 0), $cleanup));
    checkNetwork($deletes === ($rollback ? $cleanup : []), 'Only roll back unused network after a definite rejection or before submit');
}
$calls = [];
$ec2 = networkClient([...$setup, $timeout, $timeout, [], [], [], []], $calls);
$batch = new Ec2LaunchNetwork($ec2);
$error = rejectsNetwork(fn() => AwsApi::launch($ec2, $plan, $plan['instances'][0], $batch));
checkNetwork(str_contains($error->getMessage(), 'sg-12345678') && !str_contains($error->getMessage(), 'secret')
    && array_slice(array_column($calls, 0), -5) === $cleanup, 'Report residual IDs and continue cleanup');

$tmp = sys_get_temp_dir() . '/azpanel-aws-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
$app = new think\App($tmp);
$app->config->set(['default' => 'test', 'connections' => ['test' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_strict' => true,
]]], 'database');
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $tmp . '/cache/']]], 'cache');
$app->config->set(['type' => 'file', 'path' => $tmp . '/sessions/'], 'session');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $tmp . '/log/']]], 'log');
$app->initialize();
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, $e . PHP_EOL);
    exit(1);
});
$db = $app->db;
$db->execute('CREATE TABLE aws (id INTEGER PRIMARY KEY, user_id INTEGER, disable INTEGER)');
$db->execute('INSERT INTO aws VALUES (10, 7, 0), (11, 8, 0), (12, 7, 1)');
$db->execute('CREATE TABLE aws_server (id INTEGER PRIMARY KEY, resource_key TEXT UNIQUE, account_id INTEGER, region TEXT,
    instance_id TEXT, name TEXT, ip_version TEXT, current_ip TEXT, status TEXT, instance_type TEXT, remark TEXT,
    last_seen_at INTEGER, created_at INTEGER, updated_at INTEGER)');
foreach ([[10, 'us-east-1', $id], [11, 'us-east-1', $id], [10, 'us-west-1', $id], [10, 'us-east-1', 'i-11111111']] as [$account, $region, $instanceId]) {
    InternalCloudflareDns::cacheCreatedAwsInstance($account, $region, [
        'instance_id' => $instanceId, 'public_ip' => '192.0.2.2', 'ipv6_addr' => $old, 'remark' => 'preserve',
    ]);
}
checkNetwork($db->table('aws_server')->count() === 8, 'Seed cache');
foreach ([[7, 11], [7, 12], [8, 10]] as [$userId, $accountId]) {
    checkNetwork(!InternalCloudflareDns::cacheVerifiedAwsIpv6($userId, $accountId, 'us-east-1', $changed['instance']), 'Reject foreign or disabled cache update');
}
checkNetwork(InternalCloudflareDns::cacheVerifiedAwsIpv6(7, 10, 'us-east-1', $changed['instance']), 'Write verified snapshot');
checkNetwork($db->table('aws_server')->count() === 10 && $db->table('aws_server')->where('current_ip', $old)->count() === 3,
    'Prune only selected instance and preserve foreign cache, secondary ENI, other regions and IPv4');
checkNetwork($db->table('aws_server')->where('current_ip', $new)->value('remark') === 'preserve', 'Preserve remarks');
// Exercise the authenticated internal integration's post-authorization path with an offline SDK.
$api = (new ReflectionClass(InternalCloudflareDns::class))->newInstanceWithoutConstructor();
$swap = new ReflectionMethod($api, 'changeAwsIpv4');
$instance = snapshot([]);
$primary = ['NetworkInterfaceId' => 'eni-12345678', 'PrivateIpAddress' => '10.0.1.8'];
$instance['Reservations'][0]['Instances'][0]['NetworkInterfaces'][1] += $primary;
$previous = ['PublicIp' => '192.0.2.2', 'AllocationId' => 'eipalloc-11111111'];
$original = ['Addresses' => [$previous + $primary + ['AssociationId' => 'eipassoc-11111111']]];
$allocated = ['PublicIp' => '192.0.2.3', 'AllocationId' => 'eipalloc-22222222'];
$binding = ['AssociationId' => 'eipassoc-22222222'];
$calls = [];
$ec2 = networkClient([$instance, $original, $allocated, $original, $binding,
    ['Addresses' => [$allocated + $primary + $binding]], ['Addresses' => [$previous]], []], $calls);
$response = $swap->invoke($api, $ec2, 7, 10, 'us-east-1', $id);
checkNetwork($response['allocation_id'] === $allocated['AllocationId'] && $response['new_ip'] === '192.0.2.3'
    && $response['old_ip'] === '192.0.2.2' && $response['cached'] && !isset($response['instance']), 'Internal IPv4 response');
checkNetwork(array_column($calls, 0) === ['DescribeInstances', 'DescribeAddresses', 'AllocateAddress', 'DescribeAddresses',
    'AssociateAddress', 'DescribeAddresses', 'DescribeAddresses', 'ReleaseAddress']
    && $calls[7][1]['AllocationId'] === $previous['AllocationId'], 'Only release the verified former allocation');
checkNetwork($db->table('aws_server')->where('current_ip', '192.0.2.3')->count() === 1
    && !InternalCloudflareDns::cacheChangedAwsIpv4(8, 10, 'us-east-1', $changed['instance'], '192.0.2.4'), 'IPv4 cache owner checks');
$calls = [];
$quota = new AwsException('secret', new Command('AllocateAddress'), [
    'code' => 'AddressLimitExceeded', 'response' => new Response(400),
]);
$ec2 = networkClient([$instance, $original, $quota], $calls);
rejectsNetwork(fn() => $swap->invoke($api, $ec2, 7, 10, 'us-east-1', $id));
checkNetwork(array_column($calls, 0) === ['DescribeInstances', 'DescribeAddresses', 'AllocateAddress'], 'Quota exhaustion cannot release regional EIPs');
$calls = [];
$instance['Reservations'][0]['Instances'][0]['PublicIpAddress'] = '192.0.2.2';
$ec2 = networkClient([$instance, $original], $calls);
$restart = new ReflectionMethod($api, 'changeAwsViaStopStart');
rejectsNetwork(fn() => $restart->invoke($api, $ec2, 7, 10, 'us-east-1', $id));
checkNetwork(array_column($calls, 0) === ['DescribeInstances', 'DescribeAddresses'], 'Never stop an EIP-backed instance to rotate its IP');
echo "AWS network: $checks offline checks passed\n";

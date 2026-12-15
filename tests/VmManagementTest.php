<?php
declare(strict_types=1);

// Offline only. The real EC2 serializer feeds an in-memory handler, and ARM uses
// an isolated ThinkPHP application, an SQLite in-memory database and mock HTTP.
use app\controller\AzureApi;
use app\controller\UserAzureServer;
use app\model\Aws as AwsAccount;
use app\service\Ec2Management;
use Aws\Ec2\Ec2Client;
use Aws\MockHandler as Ec2Mock;
use Aws\Result;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use think\exception\HttpResponseException;

$loader = require getenv('AZPANEL_TEST_AUTOLOAD') ?: __DIR__ . '/../vendor/autoload.php';
$loader->addPsr4('app\\', dirname(__DIR__) . '/app');
$checks = 0;

function checkVm(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    ++$checks;
}

function vmReject(callable $call, string $label, string $type = InvalidArgumentException::class): void
{
    try {
        $call();
    } catch (Throwable $e) {
        checkVm($e instanceof $type, "$label: {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Unexpected acceptance: $label");
}

$mock = new Ec2Mock();
$ec2 = new Ec2Client([
    'version' => 'latest', 'region' => 'us-east-1',
    'credentials' => ['key' => 'offline', 'secret' => 'offline'],
    'handler' => $mock, 'retries' => 0,
]);
function expectEc2(string $action, array $params, array $result = []): void
{
    global $mock;
    $mock->append(static function ($cmd, $request) use ($action, $params, $result) {
        $wire = [];
        foreach (explode('&', (string) $request->getBody()) as $pair) {
            [$key, $value] = explode('=', $pair, 2);
            $wire[urldecode($key)] = urldecode($value);
        }
        unset($wire['Version']);
        checkVm($cmd->getName() === $action && $wire == ['Action' => $action] + $params,
            "$action serialization: " . json_encode($wire));
        return new Result($result);
    });
}

$id = 'i-0123456789abcdef0';
$short = 'i-12345678';
$ids = ['InstanceId.1' => $id, 'InstanceId.2' => $short];
expectEc2('DescribeInstances', ['MaxResults' => '500'], ['Reservations' => [['ReservationId' => 'a']], 'NextToken' => 'p+/2']);
expectEc2('DescribeInstances', ['MaxResults' => '500', 'NextToken' => 'p+/2'], ['Reservations' => [['ReservationId' => 'b']]]);
checkVm(array_column(Ec2Management::inventory($ec2)['Reservations'], 'ReservationId') === ['a', 'b'], 'Merge EC2 pages');
$mock->append(new Result(['NextToken' => 'bad']));
vmReject(fn() => Ec2Management::inventory($ec2), 'Malformed inventory', RuntimeException::class);
foreach (['start' => 'StartInstances', 'stop' => 'StopInstances', 'restart' => 'RebootInstances', 'terminate' => 'TerminateInstances'] as $input => $name) {
    expectEc2($name, $ids, ['ok' => true]);
    checkVm(Ec2Management::power($ec2, $input, [$id, $short, $id], $input === 'terminate' ? 'TERMINATE 2' : '')['ok'], $name);
}
expectEc2('TerminateInstances', ['InstanceId.1' => $id]);
Ec2Management::power($ec2, 'terminateInstances', [$id], $id);
foreach ([
    ['start', [], ''], ['stop', array_fill(0, 101, $id), ''], ['start', ['123'], ''], ['somethingElse', [$id], ''],
    ['terminate', [$id], ''], ['terminateInstances', [$id], $short], ['terminate', [$id, $short], 'TERMINATE 1'],
    ['terminate', [$id, $id], 'TERMINATE 2'],
] as $case) {
    vmReject(fn() => Ec2Management::power($ec2, ...$case), 'Invalid action, selection or termination confirmation');
}

$configure = static fn($action, $value) => Ec2Management::configure($ec2, [
    'instance_id' => $id, 'action' => $action, 'value' => $value,
]);
expectEc2('CreateTags', ['ResourceId.1' => $id, 'Tag.1.Key' => 'Name', 'Tag.1.Value' => '华东 + web']);
$configure('rename', ' 华东 + web ');
foreach ([true, false] as $enabled) {
    expectEc2('ModifyInstanceAttribute', ['InstanceId' => $id, 'DisableApiTermination.Value' => $enabled ? 'true' : 'false']);
    $configure('protection', $enabled);
    expectEc2($enabled ? 'MonitorInstances' : 'UnmonitorInstances', ['InstanceId.1' => $id]);
    $configure('monitoring', $enabled);
}
foreach (['running', 'stopping', 'stopped'] as $state) {
    expectEc2('DescribeInstances', ['InstanceId.1' => $id], [
        'Reservations' => [['Instances' => [['InstanceId' => $id, 'Architecture' => 'x86_64', 'State' => ['Name' => $state]]]]],
    ]);
    if ($state !== 'stopped') {
        vmReject(fn() => $configure('resize', 't3.micro'), "Cannot resize $state instance");
        continue;
    }
    expectEc2('ModifyInstanceAttribute', ['InstanceId' => $id, 'InstanceType.Value' => 't3.micro']);
    $configure('resize', 't3.micro');
}
foreach ([['x86_64','a1.medium'], ['arm64','t3.micro'], ['','c7g.medium']] as [$arch,$target]) {
    expectEc2('DescribeInstances', ['InstanceId.1' => $id], [
        'Reservations' => [['Instances' => [['InstanceId' => $id, 'Architecture' => $arch, 'State' => ['Name' => 'stopped']]]]],
    ]);
    vmReject(fn() => $configure('resize', $target), 'Reject unknown and incompatible architectures');
}
foreach ([['rename', "bad\nname"], ['rename', ' '], ['rename', str_repeat('a', 257)], ['resize', 'bad'],
    ['monitoring', 'false'], ['protection', 0], ['unknown', false]] as [$action, $value]) {
    vmReject(fn() => $configure($action, $value), "Reject invalid $action");
}
checkVm(count($mock) === 0, 'Every expected SDK request was made');

$tmp = sys_get_temp_dir() . '/azpanel-vm-' . bin2hex(random_bytes(8));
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
$db->execute('CREATE TABLE aws (id INTEGER PRIMARY KEY, quota TEXT, disable INTEGER)');
foreach ([
    ['{"us-east-1":8}', 0, '8 vCPU'],
    [json_encode('{"us-east-1":0}'), 0, '0 vCPU'],
    ['{"us-east-1":"null"}', 1, '未获取'],
    ['broken', 1, '暂无配额数据'],
] as $index => [$quota, $disabled, $label]) {
    $db->table('aws')->insert(['id' => $index + 1, 'quota' => $quota, 'disable' => $disabled]);
    $account = AwsAccount::find($index + 1);
    checkVm(AwsAccount::quotaAvailable($account->regionQuotas()) === !$disabled, 'Use any selected quota region');
    checkVm(str_contains($account->getQuotaText(), $label), 'Missing Tokyo and legacy quota formats');
}
checkVm(AzureApi::powerState(['statuses' => [['code'=>'PowerState/stopped'], ['code'=>'ProvisioningState/succeeded']]])
    === 'PowerState/stopped', 'Power state independent of array order');
checkVm(AzureApi::powerState([]) === 'PowerState/unknown', 'Missing status is not running');
$db->execute('CREATE TABLE azure (id INTEGER PRIMARY KEY, user_id INTEGER, az_token TEXT, az_token_updated_at INTEGER)');
$db->execute('CREATE TABLE azure_server (id INTEGER PRIMARY KEY, user_id INTEGER, vm_id TEXT, name TEXT, user_remark TEXT)');
$db->table('azure')->insert(['id' => 10, 'user_id' => 1, 'az_token' => 'offline-token', 'az_token_updated_at' => time()]);
$vm = '339e886f-4444-5555-8888-cafecafe0000';
$sub = 'bbcafeca-1111-2222-3333-cafecafecccc';
$path = "/subscriptions/$sub/resourceGroups/app-prod/providers/Microsoft.Compute/virtualMachines/demo";
$server = [
    'at_subscription_id' => $sub, 'resource_group' => 'app-prod', 'account_id' => 10,
    'vm_id' => $vm, 'name' => 'demo', 'request_url' => $path,
];
$arm = new MockHandler();
$stack = HandlerStack::create($arm);
$history = [];
$stack->push(Middleware::history($history));
$client = new Client(['handler' => $stack]);
$delete = static fn(array $changes) => AzureApi::deleteVirtualMachine((object) ($changes + $server), $client);
foreach ([
    ['request_url' => "https://example.invalid$path"], ['request_url' => "$path?x=1"],
    ['request_url' => "/subscriptions/$sub/resourceGroups/app-prod"], ['resource_group' => 'other'],
    ['name' => 'other'], ['at_subscription_id' => $vm],
] as $changes) {
    vmReject(fn() => $delete($changes), 'Invalid ARM path or mismatched VM');
}
checkVm(!$history, 'No request for a mismatched resource');
foreach ([[], ['properties' => ['vmId' => $sub]], ['properties' => ['vmId' => $vm]]] as $index => $live) {
    $arm->append(new Response(200, [], json_encode($live)));
    vmReject(fn() => $delete($index === 2 ? ['vm_id' => ''] : []), 'Missing or changed immutable VM ID');
}
checkVm(array_map(fn($item) => $item['request']->getMethod(), $history) === ['GET', 'GET', 'GET'], 'No stale-record writes');
$matching = json_encode(['properties' => ['vmId' => strtoupper($vm)]]);
foreach ([200, 202, 204] as $code) {
    $arm->append(new Response(200, [], $matching), new Response($code));
    $delete([]);
    foreach (array_slice($history, -2) as $i => $item) {
        $request = $item['request'];
        checkVm($request->getMethod() === ['GET', 'DELETE'][$i] && $request->getUri()->getHost() === 'management.azure.com'
            && $request->getUri()->getPath() === $path && str_starts_with($request->getUri()->getQuery(), 'api-version=')
            && $request->getHeaderLine('Authorization') === 'Bearer offline-token'
            && !$item['options']['allow_redirects'], "ARM VM-only target, headers and method for $code");
    }
}
$arm->append(new Response(200, [], $matching), new Response(302, ['Location' => 'https://example.invalid/']));
vmReject(fn() => $delete([]), 'Refuse redirected deletion', RuntimeException::class);

$db->table('azure_server')->insert(['id' => 1, 'user_id' => 1, 'vm_id' => $vm, 'name' => 'demo', 'user_remark' => 'original']);
$app->db->execute('CREATE TABLE user (id INTEGER PRIMARY KEY, email TEXT, status INTEGER DEFAULT 1, is_admin INTEGER DEFAULT 0)');
$app->db->execute('INSERT INTO user(id) VALUES (1),(2)');
session('is_login', 1);
session('cloud_csrf', 'test');
session('user_id', 2);
function vmController(string $action, string $csrf = 'test'): UserAzureServer
{
    global $app;
    $request = (new think\Request())->setMethod('POST')->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost'])
        ->withHeader(['content-type' => 'application/json', 'x-cloud-csrf' => $csrf])
        ->withInput('{"remark":"updated","confirm":"wrong-name"}');
    $request->setAction($action);
    $app->instance('request', $request);
    $app->instance(think\Request::class, $request);
    return new UserAzureServer($app);
}
foreach (['remark', 'delete', 'destroy'] as $action) {
    vmReject(fn() => vmController($action, ''), 'No CSRF token', HttpResponseException::class);
    checkVm((int) vmController($action)->$action($vm)->getData()['status'] === 0, "Wrong owner: $action");
}
checkVm($db->table('azure_server')->where('id', 1)->value('user_remark') === 'original', 'No change to another user’s record');
session('user_id', 1);
checkVm((int) vmController('destroy')->destroy($vm)->getData()['status'] === 0, 'Owner must repeat exact name');
checkVm((int) vmController('remark')->remark($vm)->getData()['status'] === 1
    && $db->table('azure_server')->where('id', 1)->value('user_remark') === 'updated', 'Owner can edit remark');
checkVm((int) vmController('delete')->delete($vm)->getData()['status'] === 1
    && $db->table('azure_server')->count() === 0, 'Owner can remove local record');
echo "VM management: $checks checks passed\n";

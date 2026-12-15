<?php
declare(strict_types=1);

use app\service\Ec2Address;
use Aws\Command;
use Aws\Ec2\Ec2Client;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;

require __DIR__ . '/../vendor/autoload.php';

$checks = 0;
function addressCheck(bool $value, string $name): void
{
    global $checks;
    if (!$value) {
        throw new RuntimeException($name);
    }
    $checks++;
}

function addressCase(array $steps, bool $extra, string $expected, bool $fail = false, string $id = 'i-12345678'): void
{
    $mock = new MockHandler();
    $sent = [];
    $writes = [];
    foreach ($steps as [$name, $result]) {
        $mock->append(function ($cmd, $request) use (&$sent, &$writes, $result) {
            $sent[] = $cmd->getName();
            if (!str_starts_with($cmd->getName(), 'Describe')) {
                $writes[] = [$cmd['@retries'], (string) $request->getBody()];
            }
            return is_callable($result) ? $result($cmd) : (is_array($result) ? new Result($result) : $result);
        });
    }
    $client = new Ec2Client([
        'region'=>'us-east-1', 'version'=>'latest', 'retries'=>0,
        'credentials'=>['key'=>'dummy', 'secret'=>'dummy'], 'handler'=>$mock,
    ]);
    try {
        $message = Ec2Address::change($client, $id, $extra);
        addressCheck(!$fail, 'expected failure');
    } catch (InvalidArgumentException $e) {
        $message = $e->getMessage();
        addressCheck($fail, 'unexpected failure ' . $message);
    }
    addressCheck(str_contains($message, $expected), $message);
    addressCheck($sent === array_column($steps, 0), 'Unexpected request sequence ' . implode(', ', $sent));
    foreach ($writes as [$retries, $body]) {
        addressCheck($retries === 0 && !str_contains($body, 'retries'), 'no SDK replay on address writes');
        if (str_contains($body, 'Action=AssociateAddress')) {
            parse_str($body, $fields);
            addressCheck($fields['AllowReassociation'] === 'false' && isset($fields['NetworkInterfaceId'],
                $fields['AllocationId'], $fields['PrivateIpAddress']), 'EC2 wire format and no reassignment from another ENI');
        }
    }
}

$eni = 'eni-12345678';
$primary = '10.0.1.10';
$secondary = '10.0.1.11';
$instance = ['InstanceId'=>'i-12345678', 'State'=>['Name'=>'running'], 'NetworkInterfaces'=>[
    ['NetworkInterfaceId'=>'eni-22222222','Attachment'=>['DeviceIndex'=>1], 'PrivateIpAddress'=>'10.0.2.2'],
    ['NetworkInterfaceId'=>$eni, 'Attachment'=>['DeviceIndex'=>0], 'PrivateIpAddress'=>$primary],
]];
$old = ['AllocationId'=>'eipalloc-00000001', 'PublicIp'=>'192.0.2.1'];
$new = ['AllocationId'=>'eipalloc-00000002', 'PublicIp'=>'192.0.2.2'];
$primaryBind = ['NetworkInterfaceId'=>$eni, 'PrivateIpAddress'=>$primary, 'AssociationId'=>'eipassoc-12345678'];
$extraBind = ['NetworkInterfaceId'=>$eni, 'PrivateIpAddress'=>$secondary, 'AssociationId'=>'eipassoc-12345679'];
$describe = ['DescribeInstances', ['Reservations'=>[['Instances'=>[$instance]]]]];
$oldBind = ['AssociationId'=>'eipassoc-11111111'] + $primaryBind;
$current = ['DescribeAddresses', ['Addresses'=>[$old+$oldBind]]];
$none = ['DescribeAddresses',['Addresses'=>[]]];
$allocate = ['AllocateAddress', $new];
$assign = ['AssignPrivateIpAddresses', ['NetworkInterfaceId'=>$eni, 'AssignedPrivateIpAddresses'=>[
    ['PrivateIpAddress'=>$secondary],
]]];
$associate = function ($ip) use ($eni, $new, $primary, $extraBind, $primaryBind) {
    return ['AssociateAddress', function ($cmd) use ($eni, $new, $ip, $primary, $extraBind, $primaryBind) {
        addressCheck($cmd['NetworkInterfaceId'] === $eni && $cmd['PrivateIpAddress'] === $ip, 'target ENI and private IP');
        addressCheck($cmd['AllocationId'] === $new['AllocationId'] && !$cmd['AllowReassociation'], 'new allocation only');
        return new Result(['AssociationId'=>($ip === $primary ? $primaryBind : $extraBind)['AssociationId']]);
    }];
};
$release = function ($item) {
    return ['ReleaseAddress', function ($cmd) use ($item) {
        addressCheck($cmd['AllocationId']===$item['AllocationId'], 'release only specified EIP');
        return new Result();
    }];
};
$bound = ['DescribeAddresses', ['Addresses'=>[$new+$primaryBind]]];
$unused = ['DescribeAddresses', ['Addresses'=>[$new]]];
$replace = [$describe, $current, $allocate, $current];
$ok = [...$replace, $associate($primary), $bound];

addressCase([], false, '无效', true, 'invalid');
addressCase([['DescribeInstances',['Reservations'=>[]]]], false, '正在运行', true);
addressCase([$describe, $current, ['AllocateAddress', new RuntimeException('connection failure')]], false, '未更改原地址', true);
addressCase([...$ok, ['DescribeAddresses', ['Addresses'=>[$old]]], $release($old)], false, '已释放');
addressCase([...$ok, $current], false, '未确认释放');
addressCase([...$ok, ['DescribeAddresses', ['Addresses'=>[$old]]], ['ReleaseAddress',new RuntimeException('denied')]], false, '继续计费');
// The first read may lag the association. Only DescribeAddresses should be retried.
addressCase([$describe, $none, $allocate, $none, $associate($primary), $unused, $bound], false, '192.0.2.2');
addressCase([$describe, $current, $allocate, $assign, $associate($secondary),
    ['DescribeAddresses',['Addresses'=>[$new+$extraBind]]]], true, '操作系统');
addressCase([$describe, $current, $allocate, $assign, $associate($secondary), $bound], true, '暂未确认', true);
addressCase([$describe, $current, $allocate, $assign, ['AssociateAddress',new RuntimeException('timeout')]], true, '未确认', true);
addressCase([$describe, $current, $allocate, ['AssignPrivateIpAddresses',new RuntimeException('full')],
    $unused, $release($new)], true, '已释放', true);
$denied = ['AssociateAddress', new AwsException('denied', new Command('AssociateAddress'), ['response'=>new Response(403)])];
addressCase([$describe, $current, $allocate, $assign, $denied, $unused, $release($new),
    ['UnassignPrivateIpAddresses', function ($cmd) use ($secondary) {
        addressCheck($cmd['PrivateIpAddresses']===[$secondary], 'unassign secondary only');
        return new Result();
    }]], true, '已清理', true);
addressCase([...$replace, $denied, $bound], false, '未确认', true);
// Repeated changes use a single association per allocation. No pre-emptive disassociation.
$third = ['AllocationId'=>'eipalloc-00000003', 'PublicIp'=>'192.0.2.3'];
$next = ['AssociationId'=>'eipassoc-12345680'];
addressCase([$describe, $bound, ['AllocateAddress', $third], $bound,
    ['AssociateAddress', function ($cmd) use ($third, $next) {
        addressCheck($cmd['AllocationId'] === $third['AllocationId'], 'second replacement uses fresh EIP');
        return new Result($next);
    }], ['DescribeAddresses',['Addresses'=>[$third+$next+$primaryBind]]], $unused, $release($new)
], false, '192.0.2.2 已释放');
// The target changed, the new allocation was already bound, or AWS returned stale data.
addressCase([$describe, $current, $allocate, $none, $unused, $release($new)], false, '已取消更换', true);
addressCase([$describe, $none, $allocate, $current, $bound], false, '请核对新弹性 IP', true);
addressCase([$describe, $current, ['AllocateAddress', $old]], false, '未更改原地址', true);
addressCase([...$replace, $denied, $unused, $release($new)], false, '已清理', true);
addressCase([...$replace, ['AssociateAddress', new RuntimeException('timeout')]], false, '未确认', true);
addressCase([...$replace, $associate($primary), ['DescribeAddresses',['Addresses'=>[$new+$oldBind]]]], false, '暂未确认', true);
addressCase([...$replace, $associate($primary), ['DescribeAddresses',['Addresses'=>[
    ['InstanceId'=>'i-99999999']+$new+$primaryBind,
]]]], false, '暂未确认', true);
foreach ([$old+$extraBind, $old+['ServiceManaged'=>'alb'], ['PublicIp'=>'192.0.2.8']+$old] as $changed) {
    addressCase([...$ok, ['DescribeAddresses', ['Addresses'=>[$changed]]]], false, '未确认释放');
}

// The regional list is not sufficient to release an IP. One target is now in use.
$mock = new MockHandler();
$client = new Ec2Client([
    'region'=>'us-east-1', 'version'=>'latest', 'retries'=>0,
    'credentials'=>['key'=>'dummy', 'secret'=>'dummy'], 'handler'=>$mock,
]);
$vpc = ['Domain'=>'vpc'];
$mock->append(
    function ($cmd) use ($old, $primaryBind, $new, $third, $vpc) {
        addressCheck($cmd->getName() === 'DescribeAddresses' && !isset($cmd['Filters']), 'no unsupported domain filter');
        return new Result(['Addresses'=>[
            $vpc+$old+$primaryBind, $vpc+$new, $vpc+$third,
            $vpc+$old+['ServiceManaged'=>'alb'], $old+['Domain'=>'standard'],
        ]]);
    },
    new Result(['Addresses'=>[$vpc+$new+$primaryBind]]),
    new Result(['Addresses'=>[$vpc+$third]]),
    $release($third)[1]
);
addressCheck(Ec2Address::releaseUnusedInRegion($client) === [['192.0.2.3'], ['192.0.2.2']], 'reverify every regional release');
addressCheck(!count($mock), 'all regional address checks ran');
echo "EC2 IPv4: $checks checks passed\n";

<?php
declare(strict_types=1);

use app\controller\AwsApi;
use app\service\AwsLaunchOptions;
use Aws\Ec2\Ec2Client;
use Aws\MockHandler;
use Aws\Result;

require __DIR__ . '/../vendor/autoload.php';

$total = 0;
function awsLaunchCheck(bool $pass, string $label): void
{
    global $total;
    if (!$pass) {
        throw new RuntimeException($label);
    }
    $total++;
}

function awsLaunchReject(callable $call, string $label): void
{
    try {
        $call();
    } catch (InvalidArgumentException $e) {
        awsLaunchCheck(true, $label);
        return;
    }
    throw new RuntimeException('Accepted ' . $label);
}

$base = [
    'vm_name' => 'web-01,web-02', 'vm_location' => 'us-east-1', 'vm_size' => 't3.micro',
    'vm_image' => 'ubuntu-24.04', 'vm_disk_size' => '32', 'key_name' => 'demo',
    'management_cidr' => '192.0.2.8',
];
foreach ([
    ['vm_name' => 'a,a'], ['vm_name' => 'invalid name'], ['vm_name' => "web\nserver"],
    ['vm_remark' => 'one'], ['vm_location' => 'unknown'], ['vm_image' => 'unknown'],
    ['vm_disk_size' => '32.5'], ['vm_disk_size' => 65537], ['iops' => 2999],
    ['iops' => 16001], ['throughput' => 751], ['throughput' => '125 MiB'],
    ['tags' => 'Name=bad'], ['tags' => 'AWS:test=x'], ['tags' => "a=1\na=2"],
    ['tags' => 'missing'], ['key_name' => ''], ['management_cidr' => '0.0.0.0/0'],
    ['management_cidr' => '10.0.0.3/24'], ['management_cidr' => '256.2.3.4'],
    ['vm_image' => 'Windows_Server_2022', 'vm_size' => 't4g.micro'],
    ['vm_image' => 'Windows_Server_2025', 'auth_mode' => 'password'],
    ['vm_image' => 'Windows_Server_2025', 'vm_script' => 'echo hi'],
    ['vm_script' => str_repeat('x', 16384)], ['auth_mode' => 'profile'],
    ['auth_mode' => 'password', 'vm_passwd' => 'short'], ['ipv6_network' => 'bad'],
] as $i => $invalid) {
    awsLaunchReject(fn() => AwsLaunchOptions::build($invalid + $base), "case $i");
}
$linux = AwsLaunchOptions::build([
    'auth_mode'=>'profile', 'vm_size'=>'t4g.micro', 'vm_script'=>'echo ready',
] + $base, 'Sample Password 1!');

$script = $linux['instances'][0]['userDataRaw'];
awsLaunchCheck(str_contains($linux['imageName'], 'arm64'), 'ARM image lookup');
awsLaunchCheck(!str_contains($script, 'Sample Password') && str_contains($script, 'chpasswd -e'), 'password hash only');
awsLaunchCheck(str_contains($script, 'systemctl is-active --quiet ssh.socket')
    && str_contains($script, 'systemctl daemon-reload && systemctl restart ssh.socket')
    && str_contains($script, 'systemctl reload sshd || systemctl reload ssh'), 'socket and classic SSH reload');
awsLaunchCheck(str_contains(AwsLaunchOptions::build(['vm_size' => 'a1.medium'] + $base)['imageName'], 'arm64'), 'A1 on Graviton');
awsLaunchReject(fn() => AwsLaunchOptions::build(['vm_image' => 'Windows_Server_2022', 'vm_size' => 'a1.medium'] + $base), 'Windows on A1');
awsLaunchCheck(str_ends_with($script, "\necho ready"), 'custom init');
awsLaunchCheck(!isset($linux['options']['KeyName']), 'no throwaway key pair');
awsLaunchCheck(!isset($linux['ebs']['Encrypted']), 'unselected encryption follows default');
awsLaunchCheck($linux['IpPermissions'] === [[
    'IpProtocol' => 'tcp', 'FromPort' => 22, 'ToPort' => 22,
    'IpRanges' => [['CidrIp' => '192.0.2.8/32']],
]], 'limited SSH');
$plan = AwsLaunchOptions::build([
    'tags'=>"Tier=qa\nOwner=测试", 'encrypted'=>'on', 'keep_disk'=>'on',
    'termination_protection'=>true, 'detailed_monitoring'=>true, 'imdsv2'=>true,
    'throughput'=>250, 'iops'=>6000, 'allow_https'=>true,
] + $base);
$windows = AwsLaunchOptions::build([
    'vm_image'=>'Windows_Server_2022', 'ipv6_network'=>'true', 'allow_http'=>true,
] + $base);
awsLaunchCheck($windows['IpPermissions'][0]['FromPort'] === 3389, 'RDP');
awsLaunchCheck($windows['IpPermissions'][1]['Ipv6Ranges'][0]['CidrIpv6'] === '::/0', 'IPv6 public HTTP');
awsLaunchCheck($windows['instances'][0]['userDataRaw'] === '', 'no Bash on Windows');

$images = new Result(['Images'=>[[
    'ImageId'=>'ami-12345678', 'RootDeviceName'=>'/dev/sda1',
    'BlockDeviceMappings'=>[['DeviceName'=>'/dev/sda1', 'Ebs'=>['VolumeSize'=>20]]],
]]]);
$mock = new MockHandler();
$ec2 = new Ec2Client([
    'version'=>'latest', 'region'=>'us-east-1', 'credentials'=>['key'=>'dummy', 'secret'=>'dummy'], 'handler'=>$mock,
]);
$mock->append($images);
awsLaunchReject(fn()=>AwsApi::prepareLaunch($ec2, ['ebs'=>['VolumeSize'=>10]]+$plan), 'AMI minimum');
$mock->append($images, new Result(['KeyPairs'=>[['KeyName'=>'demo', 'KeyType'=>'ed25519']]]));
awsLaunchReject(fn()=>AwsApi::prepareLaunch($ec2, $windows), 'Windows RSA');
$mock->append($images, new Result(['KeyPairs'=>[['KeyName'=>'demo', 'KeyType'=>'rsa']]]));
$plan += AwsApi::prepareLaunch($ec2, $plan);
$mock->append(
    new Result(['GroupId'=>'sg-12345678']),
    function ($cmd) {
        awsLaunchCheck($cmd->getName()==='AuthorizeSecurityGroupIngress', 'authorize ingress');
        awsLaunchCheck($cmd['IpPermissions'][1]['ToPort']===443, 'HTTPS');
        return new Result();
    },
    function ($cmd) {
        awsLaunchCheck($cmd->getName()==='RunInstances', 'launch');
        awsLaunchCheck($cmd['MetadataOptions']['HttpTokens']==='required', 'IMDSv2');
        awsLaunchCheck($cmd['Monitoring']['Enabled'] && $cmd['DisableApiTermination'], 'monitor & protect');
        awsLaunchCheck($cmd['KeyName']==='demo', 'existing key');
        awsLaunchCheck($cmd['SecurityGroupIds']===['sg-12345678'], 'security group');
        awsLaunchCheck($cmd['TagSpecifications'][0]['Tags'][2]['Value']==='测试', 'tag');
        awsLaunchCheck($cmd['BlockDeviceMappings'][0]['DeviceName']==='/dev/sda1', 'AMI root');
        awsLaunchCheck($cmd['BlockDeviceMappings'][0]['Ebs'] === [
            'VolumeType'=>'gp3','VolumeSize'=>32,'Iops'=>6000,'Throughput'=>250,
            'DeleteOnTermination'=>false,'Encrypted'=>true,
        ], 'gp3 options');
        return new Result(['Instances'=>[['InstanceId'=>'i-12345678']]]);
    },
    new Result(['Reservations'=>[['Instances'=>[['State'=>['Name'=>'running'],'PublicIpAddress'=>'192.0.2.1']]]]])
);
$launched = AwsApi::launch($ec2,$plan,$plan['instances'][0]);
awsLaunchCheck($launched['public_ip']==='192.0.2.1', 'read IP');
$mock->append(new Result(['Instances'=>[['InstanceId'=>'i-12345678']]]));
AwsApi::runInstances($ec2, $plan, $plan['instances'][0], 'sg-12345678', 'subnet-12345678');
$nic = $mock->getLastCommand()['NetworkInterfaces'][0];
awsLaunchCheck($nic['Ipv6AddressCount']===1 && $nic['AssociatePublicIpAddress'], 'dual stack NIC');
echo "AWS Launch: $total offline checks passed\n";

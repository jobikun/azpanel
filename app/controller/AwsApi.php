<?php

namespace app\controller;

use app\BaseController;
use app\service\AwsPanelException;
use app\service\Ec2LaunchNetwork;
use app\service\Ec2Management;
use Aws\ServiceQuotas\ServiceQuotasClient;

class AwsApi extends BaseController
{
    // These static SDK helpers may only be called by the application's authorized handlers.
    protected function initialize()
    {
        abort(404);
    }

    public static function normalizeInstanceAction(string $action): string
    {
        $actions = [
            'start' => 'startInstances',
            'startInstances' => 'startInstances',
            'stop' => 'stopInstances',
            'stopInstances' => 'stopInstances',
            'restart' => 'rebootInstances',
            'reboot' => 'rebootInstances',
            'rebootInstances' => 'rebootInstances',
            'terminate' => 'terminateInstances',
            'terminateInstances' => 'terminateInstances',
        ];

        if (! isset($actions[$action])) {
            throw new AwsPanelException('不支持的 EC2 操作');
        }

        return $actions[$action];
    }

    public static function manageInstances(object $session, string $action, array $instance_ids): array
    {
        if ($instance_ids === []) {
            throw new AwsPanelException('No AWS EC2 instances selected.');
        }

        $action = self::normalizeInstanceAction($action);
        return $session->$action([
            'InstanceIds' => $instance_ids,
        ])->toArray();
    }

    public static function getQuota(string $region, string $ak, string $sk, ?string $proxy_url = null)
    {
        if (!isset(AwsList::instanceRegion()[$region])) {
            return 'null';
        }
        try {
            $request_params = [
                'region' => $region,
                'version' => 'latest',
                'credentials' => [
                    'key' => $ak,
                    'secret' => $sk,
                ],
            ];

            if ($proxy_url !== null) {
                $request_params['http'] = ProxyController::createAwsHttpOptions($proxy_url);
            }

            $client = new ServiceQuotasClient($request_params);

            $result = $client->getServiceQuota([
                'QuotaCode' => 'L-1216C47A',
                'ServiceCode' => 'ec2',
            ]);
        } catch (\Exception $e) {
            return 'null';
        }

        $value = $result['Quota']['Value'] ?? null;
        return is_numeric($value) ? (int) $value : 'null';
    }

    public static function createAWSClient(
        string $region,
        string $access_key,
        string $secret_key,
        bool $use_proxy = false,
        string $mode = 'quota',
        ?string $proxy_url = null
    ) {
        if (!isset(AwsList::instanceRegion()[$region])) {
            throw new AwsPanelException('请选择有效的 AWS 区域');
        }
        $request_params = [
            'region' => $region,
            'version' => 'latest',
            'credentials' => [
                'key' => $access_key,
                'secret' => $secret_key,
            ],
        ];
        if ($use_proxy && $proxy_url !== null) {
            $request_params['http'] = ProxyController::createAwsHttpOptions($proxy_url);
        }
        if ($mode === 'quota') {
            $client = new ServiceQuotasClient($request_params);
        } else {
            $client = new \Aws\Ec2\Ec2Client($request_params);
        }

        return $client;
    }

    /**
     * Account API（管理区域开通状态）为全局服务，固定走 us-east-1 端点。
     */
    public static function createAccountClient(string $access_key, string $secret_key, ?string $proxy_url = null): \Aws\Account\AccountClient
    {
        $request_params = [
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => [
                'key' => $access_key,
                'secret' => $secret_key,
            ],
        ];
        if ($proxy_url !== null) {
            $request_params['http'] = ProxyController::createAwsHttpOptions($proxy_url);
        }

        return new \Aws\Account\AccountClient($request_params);
    }

    /**
     * @return string ENABLED / ENABLED_BY_DEFAULT / DISABLED / ENABLING / DISABLING
     */
    public static function getRegionOptStatus(object $client, string $region): string
    {
        if (!isset(AwsList::instanceRegion()[$region])) {
            throw new AwsPanelException('请选择有效的 AWS 区域');
        }
        $result = $client->getRegionOptStatus([
            'RegionName' => $region,
        ]);

        return (string) $result['RegionOptStatus'];
    }

    public static function enableRegion(object $client, string $region): void
    {
        if (!isset(AwsList::instanceRegion()[$region]) || !in_array($region, AwsList::optInRegions(), true)) {
            throw new AwsPanelException('请选择可申请开通的 AWS 区域');
        }
        $client->enableRegion([
            '@retries' => 0,
            'RegionName' => $region,
        ]);
    }

    public static function getRegionQuota(object $session, string $region)
    {
        $result = $session->getServiceQuota([
            'QuotaCode' => 'L-1216C47A',
            'ServiceCode' => 'ec2',
        ]);
        return intval($result['Quota']['Value']) ?? null;
    }

    public static function createVpc(object $session): string
    {
        $result = $session->createVpc([
            '@retries' => 0,
            'CidrBlock' => '172.31.0.0/16',
            'AmazonProvidedIpv6CidrBlock' => true,
        ]);
        return $result['Vpc']['VpcId'];
    }

    public static function createSubnet(object $session, string $vpc_id): string
    {
        $result = $session->createSubnet([
            '@retries' => 0,
            'VpcId' => $vpc_id,
            'CidrBlock' => '172.31.0.0/16',
        ]);
        return $result['Subnet']['SubnetId'];
    }

    /** Validate the image and key pair before a batch creates any network resources. */
    public static function prepareLaunch(object $session, array $plan): array
    {
        $result = $session->describeImages([
            'Filters' => [
                ['Name' => 'name', 'Values' => [$plan['imageName']]],
                ['Name' => 'state', 'Values' => ['available']],
                ['Name' => 'root-device-type', 'Values' => ['ebs']],
                ['Name' => 'architecture', 'Values' => [AwsList::isArmInstanceType($plan['size']) ? 'arm64' : 'x86_64']],
            ],
            'Owners' => [$plan['imageOwner']],
        ]);
        $images = $result['Images'] ?? [];
        usort($images, static fn($a, $b) => strcmp($b['CreationDate'] ?? '', $a['CreationDate'] ?? ''));
        $image = $images[0] ?? [];
        if (empty($image['ImageId']) || empty($image['RootDeviceName'])) {
            throw new AwsPanelException('该区域未返回兼容的 EBS 镜像，请更换区域或镜像');
        }
        foreach ($image['BlockDeviceMappings'] ?? [] as $disk) {
            $min = $disk['Ebs']['VolumeSize'] ?? 0;
            if ($disk['DeviceName'] === $image['RootDeviceName'] && $plan['ebs']['VolumeSize'] < $min) {
                throw new AwsPanelException("所选镜像的系统盘至少需要 {$min} GiB");
            }
        }
        if (isset($plan['options']['KeyName'])) {
            $key = $plan['options']['KeyName'];
            $found = $session->describeKeyPairs(['KeyNames' => [$key]])['KeyPairs'][0] ?? [];
            if (($found['KeyName'] ?? null) !== $key || $plan['windows'] && ($found['KeyType'] ?? '') !== 'rsa') {
                throw new AwsPanelException('请检查密钥对所在区域，Windows 实例需使用 RSA 密钥对');
            }
        }
        return ['imageId' => $image['ImageId'], 'device' => $image['RootDeviceName']];
    }

    public static function createSecurityGroup(object $session, string $name, ?string $vpc_id = null): string
    {
        $params = [
            '@retries' => 0,
            'Description' => $name,
            'GroupName' => $name,
        ];
        if (isset($vpc_id)) {
            $params['VpcId'] = $vpc_id;
        }
        $result = $session->createSecurityGroup($params);
        return $result['GroupId'];
    }

    public static function authorizeSecurityGroupIngress(object $session, string $groupId, array $IpPermissions): void
    {
        $session->authorizeSecurityGroupIngress([
            '@retries' => 0,
            'GroupId' => $groupId,
            'IpPermissions' => $IpPermissions,
        ]);
    }

    public static function runInstances(object $session, array $plan, array $instance, string $groupId, ?string $subnet): string
    {
        $tags = array_merge([['Key' => 'Name', 'Value' => $instance['name']]], $plan['tags']);
        $request = $plan['options'] + [
            'BlockDeviceMappings' => [['DeviceName' => $plan['device'], 'Ebs' => $plan['ebs']]],
            'ImageId' => $plan['imageId'],
            'InstanceType' => $plan['size'],
            'MinCount' => 1, 'MaxCount' => 1,
            'TagSpecifications' => [['ResourceType' => 'instance', 'Tags' => $tags]],
            'ClientToken' => bin2hex(random_bytes(24)),
            '@retries' => 0,
        ];
        if ($instance['userDataRaw'] !== '') {
            $request['UserData'] = base64_encode($instance['userDataRaw']);
        }
        if ($subnet !== null) {
            $request['NetworkInterfaces'] = [[
                'DeviceIndex' => 0, 'SubnetId' => $subnet, 'Groups' => [$groupId],
                'AssociatePublicIpAddress' => true, 'Ipv6AddressCount' => 1,
                'DeleteOnTermination' => true,
            ]];
        } else {
            $request['SecurityGroupIds'] = [$groupId];
        }
        $id = $session->runInstances($request)['Instances'][0]['InstanceId'] ?? '';
        if (!is_string($id) || !preg_match('/^i-(?:[0-9a-f]{8}|[0-9a-f]{17})$/D', $id)) {
            throw new AwsPanelException('AWS 未返回有效的实例 ID，请核对云端实例列表');
        }
        return $id;
    }

    public static function createInternetGateway(object $session): string
    {
        $result = $session->createInternetGateway(['@retries' => 0]);
        return $result['InternetGateway']['InternetGatewayId'];
    }

    public static function attachInternetGateway(object $session, string $internetGatewayId, string $vpc_id): void
    {
        $session->attachInternetGateway([
            '@retries' => 0,
            'InternetGatewayId' => $internetGatewayId,
            'VpcId' => $vpc_id,
        ]);
    }

    public static function modifyVpcAttribute(object $session, string $vpc_id): void
    {
        $session->modifyVpcAttribute([
            '@retries' => 0,
            'VpcId' => $vpc_id,
            'EnableDnsHostnames' => [
                'Value' => true,
            ],
        ]);
    }

    public static function getNetworkInterfaceId(object $session, string $InstanceId): string
    {
        $result = $session->describeInstances([
            'Filters' => [
                [
                    'Name' => 'instance-id',
                    'Values' => [
                        $InstanceId,
                    ],
                ],
            ],
        ]);
        return Ec2Management::primaryInterface($result['Reservations'][0]['Instances'][0])['NetworkInterfaceId'];
    }

    public static function ensureVpcIpv6CidrBlock(object $session, string $vpc_id, bool $requested = false): string
    {
        for ($i = 0; $i < 30; $i++) {
            $vpc = $session->describeVpcs(['VpcIds' => [$vpc_id]])['Vpcs'][0] ?? [];
            if (($vpc['VpcId'] ?? '') !== $vpc_id) {
                throw new AwsPanelException('无法确认当前 VPC，请检查网络权限');
            }
            foreach ($vpc['Ipv6CidrBlockAssociationSet'] ?? [] as $association) {
                $state = $association['Ipv6CidrBlockState']['State'] ?? null;
                if ($state === 'associated') {
                    return $association['Ipv6CidrBlock'];
                }
                if ($state !== 'disassociated') {
                    $requested = true;
                }
            }
            // CreateVpc already requested a block. Its association can initially be invisible.
            if (!$requested) {
                $session->associateVpcCidrBlock([
                    '@retries' => 0,
                    'AmazonProvidedIpv6CidrBlock' => true,
                    'VpcId' => $vpc_id,
                ]);
                $requested = true;
            }
            sleep(2);
        }
        throw new AwsPanelException('等待 VPC 的 IPv6 网段分配超时，请检查网络配置');
    }

    public static function calculatingIpv6Subnets(string $ipv6_cidr): string
    {
        $subnets_64 = [];
        $networks = \IPTools\Network::parse($ipv6_cidr)->moveTo('64');
        foreach ($networks as $network) {
            $subnets_64[] = (string) $network;
        }
        return $subnets_64[array_rand($subnets_64)];
    }

    public static function getAvailableIpv6SubnetCidr(object $session, string $vpc_id, string $ipv6_cidr): string
    {
        $result = $session->describeSubnets([
            'Filters' => [
                [
                    'Name' => 'vpc-id',
                    'Values' => [
                        $vpc_id,
                    ],
                ],
            ],
        ]);

        $used = [];
        foreach ($result['Subnets'] ?? [] as $subnet) {
            foreach ($subnet['Ipv6CidrBlockAssociationSet'] ?? [] as $association) {
                if (($association['Ipv6CidrBlockState']['State'] ?? null) !== 'disassociated') {
                    $used[$association['Ipv6CidrBlock']] = true;
                }
            }
        }

        $networks = \IPTools\Network::parse($ipv6_cidr)->moveTo('64');
        foreach ($networks as $network) {
            $cidr = (string) $network;
            if (!isset($used[$cidr])) {
                return $cidr;
            }
        }

        throw new \RuntimeException('No available IPv6 /64 subnet CIDR found in VPC ' . $vpc_id . '.');
    }

    public static function getSubnetIpv6CidrBlock(object $session, string $subnet_id): ?string
    {
        $result = $session->describeSubnets([
            'SubnetIds' => [
                $subnet_id,
            ],
        ]);

        foreach ($result['Subnets'][0]['Ipv6CidrBlockAssociationSet'] ?? [] as $association) {
            if (($association['Ipv6CidrBlockState']['State'] ?? null) === 'associated') {
                return $association['Ipv6CidrBlock'];
            }
        }

        return null;
    }

    public static function associateSubnetCidrBlock(object $session, string $use_ipv6_subnet, string $subnet_id): void
    {
        $session->associateSubnetCidrBlock([
            '@retries' => 0,
            'Ipv6CidrBlock' => $use_ipv6_subnet,
            'SubnetId' => $subnet_id,
        ]);
    }

    public static function ensureSubnetIpv6CidrBlock(object $session, string $vpc_id, string $subnet_id, bool $vpcIpv6Requested = false): string
    {
        $subnet_cidr = self::getSubnetIpv6CidrBlock($session, $subnet_id);
        if ($subnet_cidr !== null) {
            return $subnet_cidr;
        }

        $result = $session->describeSubnets([
            'SubnetIds' => [
                $subnet_id,
            ],
        ]);
        $has_pending_association = false;
        foreach ($result['Subnets'][0]['Ipv6CidrBlockAssociationSet'] ?? [] as $association) {
            if (($association['Ipv6CidrBlockState']['State'] ?? null) !== 'disassociated') {
                $has_pending_association = true;
                break;
            }
        }

        if (!$has_pending_association) {
            $vpc_cidr = self::ensureVpcIpv6CidrBlock($session, $vpc_id, $vpcIpv6Requested);
            self::associateSubnetCidrBlock($session, self::getAvailableIpv6SubnetCidr($session, $vpc_id, $vpc_cidr), $subnet_id);
        }

        for ($i = 0; $i < 30; $i++) {
            $subnet_cidr = self::getSubnetIpv6CidrBlock($session, $subnet_id);
            if ($subnet_cidr !== null) {
                return $subnet_cidr;
            }
            sleep(2);
        }

        throw new \RuntimeException('Timed out waiting for subnet IPv6 CIDR block association.');
    }

    public static function assignIpv6Addresses(object $session, string $NetworkInterfaceId): string
    {
        $result = $session->assignIpv6Addresses([
            '@retries' => 0,
            'NetworkInterfaceId' => $NetworkInterfaceId,
            'Ipv6AddressCount' => 1,
        ]);
        $ip = $result['AssignedIpv6Addresses'][0] ?? '';
        if (($result['NetworkInterfaceId'] ?? null) !== $NetworkInterfaceId || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            throw new AwsPanelException('未能确认 IPv6 分配结果，请刷新实例后核对网卡地址');
        }
        return $ip;
    }

    public static function unassignIpv6Addresses(object $session, string $NetworkInterfaceId, array $ipv6_addresses): void
    {
        if ($ipv6_addresses === []) {
            return;
        }

        $session->unassignIpv6Addresses([
            '@retries' => 0,
            'NetworkInterfaceId' => $NetworkInterfaceId,
            'Ipv6Addresses' => $ipv6_addresses,
        ]);
    }

    public static function ensureRouteTableIpv6Route(object $session, string $vpc_id, string $subnet_id): void
    {
        $route_table_id = self::getRouteTableIdForSubnet($session, $vpc_id, $subnet_id);

        $route_table = $session->describeRouteTables([
            'RouteTableIds' => [
                $route_table_id,
            ],
        ]);
        foreach ($route_table['RouteTables'][0]['Routes'] ?? [] as $route) {
            if (($route['DestinationIpv6CidrBlock'] ?? null) === '::/0') {
                return;
            }
        }

        $internet_gateway_id = self::describeInternetGateways($session, $vpc_id);
        $session->createRoute([
            '@retries' => 0,
            'DestinationIpv6CidrBlock' => '::/0',
            'GatewayId' => $internet_gateway_id,
            'RouteTableId' => $route_table_id,
        ]);
    }

    public static function getRouteTableIdForSubnet(object $session, string $vpc_id, string $subnet_id): string
    {
        $result = $session->describeRouteTables([
            'Filters' => [
                [
                    'Name' => 'association.subnet-id',
                    'Values' => [
                        $subnet_id,
                    ],
                ],
            ],
        ]);
        if (($result['RouteTables'] ?? []) !== []) {
            return $result['RouteTables'][0]['RouteTableId'];
        }

        $result = $session->describeRouteTables([
            'Filters' => [
                [
                    'Name' => 'vpc-id',
                    'Values' => [
                        $vpc_id,
                    ],
                ],
                [
                    'Name' => 'association.main',
                    'Values' => [
                        'true',
                    ],
                ],
            ],
        ]);
        if (($result['RouteTables'] ?? []) !== []) {
            return $result['RouteTables'][0]['RouteTableId'];
        }

        throw new \RuntimeException('No route table found for subnet ' . $subnet_id . '.');
    }

    public static function describeRouteTables(object $session, string $vpc_id): string
    {
        $result = $session->describeRouteTables([
            'Filters' => [
                [
                    'Name' => 'vpc-id',
                    'Values' => [
                        $vpc_id,
                    ],
                ],
            ],
        ]);
        return $result['RouteTables'][0]['Associations'][0]['RouteTableId'];
    }

    public static function describeInternetGateways(object $session, string $vpc_id): string
    {
        $result = $session->describeInternetGateways([
            'Filters' => [
                [
                    'Name' => 'attachment.vpc-id',
                    'Values' => [
                        $vpc_id,
                    ],
                ],
            ],
        ]);
        return $result['InternetGateways'][0]['InternetGatewayId'];
    }

    public static function createRoute(object $session, string $InternetGatewayId, string $RouteTableId): void
    {
        $session->createRoute([
            '@retries' => 0,
            'DestinationIpv6CidrBlock' => '::/0',
            'GatewayId' => $InternetGatewayId,
            'RouteTableId' => $RouteTableId,
        ]);
        $session->createRoute([
            '@retries' => 0,
            'DestinationCidrBlock' => '0.0.0.0/0',
            'GatewayId' => $InternetGatewayId,
            'RouteTableId' => $RouteTableId,
        ]);
    }

    public static function countRegionVpc(object $session, string $region): int
    {
        $result = $session->describeVpcs();
        return count($result['Vpcs']);
    }

    public static function launch(object $client, array $plan, array $instance, ?Ec2LaunchNetwork $network = null): array
    {
        $network ??= new Ec2LaunchNetwork($client);
        $id = $network->submit($plan, $instance);

        // A successful RunInstances may precede DescribeInstances visibility. Never retry a
        // chargeable launch because a read failed, a subnet is private or an IP is pending.
        $info = [];
        for ($i = 0; $i < 5; $i++) {
            try {
                $result = $client->describeInstances(['InstanceIds' => [$id]]);
                $info = $result['Reservations'][0]['Instances'][0] ?? [];
                if (($info['State']['Name'] ?? 'pending') !== 'pending') {
                    break;
                }
            } catch (\Aws\Exception\AwsException $e) {
                if ($e->getAwsErrorCode() !== 'InvalidInstanceID.NotFound') {
                    break;
                }
            } catch (\Throwable $e) {
                break;
            }
            if ($i < 4) {
                sleep(1);
            }
        }
        return [
            'instance_id' => $id,
            'public_ip' => $info['PublicIpAddress'] ?? '',
            'ipv6_addr' => Ec2Management::primaryInterface($info)['Ipv6Addresses'][0]['Ipv6Address'] ?? '',
            'status' => $info['State']['Name'] ?? 'pending',
        ];
    }
}

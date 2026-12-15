<?php
declare(strict_types=1);

namespace app\service;

use app\controller\AwsApi;

final class Ec2Ipv6
{
    /** The old address stays assigned until the new address is visible on the same primary ENI. */
    public static function change(object $client, string $id, bool $replace, string $expected = ''): array
    {
        Ec2Management::id($id);
        [$instance, $eni, $addresses] = self::snapshot($client, $id);
        $interface = $eni['NetworkInterfaceId'];
        if (!$replace && $addresses) {
            $existing = array_key_first($addresses);
            return self::result($instance, $interface, $existing, $existing);
        }
        if ($expected !== '' && !isset($addresses[$expected])) {
            throw new AwsPanelException('所选 IPv6 不在当前主网卡上，请刷新后核对地址');
        }
        if (count($addresses) > 1 && $expected === '') {
            throw new AwsPanelException('主网卡有多个 IPv6，请从缓存列表选择需要更换的地址');
        }
        $old = $expected !== '' ? $expected : (array_key_first($addresses) ?? '');
        if ($old !== '' && $addresses[$old]) {
            throw new AwsPanelException('AWS 不允许解绑标记为主 IPv6 的地址');
        }

        AwsApi::ensureSubnetIpv6CidrBlock($client, $eni['VpcId'], $eni['SubnetId']);
        AwsApi::ensureRouteTableIpv6Route($client, $eni['VpcId'], $eni['SubnetId']);
        $new = AwsApi::assignIpv6Addresses($client, $interface);
        if (isset($addresses[$new])) {
            throw new AwsPanelException('未确认新分配的 IPv6，请刷新后核对地址');
        }
        $verified = self::verify($client, $id, $interface, $new, $old, false);
        if ($old !== '') {
            AwsApi::unassignIpv6Addresses($client, $interface, [$old]);
            $verified = self::verify($client, $id, $interface, $new, $old, true);
        }
        return self::result($verified, $interface, $old, $new);
    }

    private static function snapshot(object $client, string $id): array
    {
        $result = $client->describeInstances(['InstanceIds' => [$id]]);
        $instance = $result['Reservations'][0]['Instances'][0] ?? [];
        if (($instance['InstanceId'] ?? '') !== $id || ($instance['State']['Name'] ?? '') !== 'running') {
            throw new AwsPanelException('请选择当前区域中正在运行的实例');
        }
        $eni = Ec2Management::primaryInterface($instance);
        if (empty($eni['NetworkInterfaceId']) || empty($eni['VpcId']) || empty($eni['SubnetId'])
            || $eni['VpcId'] !== ($instance['VpcId'] ?? '') || $eni['SubnetId'] !== ($instance['SubnetId'] ?? '')) {
            throw new AwsPanelException('无法确认实例主网卡、VPC 与子网，请刷新后重试');
        }
        $addresses = [];
        foreach ($eni['Ipv6Addresses'] ?? [] as $entry) {
            $ip = $entry['Ipv6Address'] ?? '';
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw new AwsPanelException('主网卡的 IPv6 信息不完整，请刷新后核对地址');
            }
            $addresses[$ip] = (bool) ($entry['IsPrimaryIpv6'] ?? false);
        }
        return [$instance, $eni, $addresses];
    }

    private static function verify(object $client, string $id, string $interface, string $new, string $old, bool $removed): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt) {
                usleep(250000);
            }
            [$instance, $eni, $addresses] = self::snapshot($client, $id);
            if ($eni['NetworkInterfaceId'] !== $interface || ($addresses[$old] ?? false)) {
                break;
            }
            if (isset($addresses[$new]) && ($old === '' || isset($addresses[$old]) !== $removed)) {
                return $instance;
            }
        }
        throw new AwsPanelException('IPv6 更新结果未确认，请先核对主网卡上的新旧地址，避免重复分配');
    }

    private static function result(array $instance, string $interface, string $old, string $new): array
    {
        return ['instance' => $instance, 'network_interface_id' => $interface, 'old_ip' => $old, 'new_ip' => $new];
    }
}

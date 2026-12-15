<?php
declare(strict_types=1);

namespace app\service;

use Aws\Exception\AwsException;
use Throwable;

/** Work only with the device-index-zero ENI returned by the selected AWS account. */
final class Ec2Address
{
    public static function change(object $ec2, string $id, bool $additional): string
    {
        return self::assign($ec2, $id, $additional)['message'];
    }

    public static function assign(object $ec2, string $id, bool $additional): array
    {
        if (!preg_match('/^i-(?:[0-9a-f]{8}|[0-9a-f]{17})$/D', $id)) {
            throw new AwsPanelException('EC2 实例 ID 无效');
        }
        $instance = $ec2->describeInstances(['InstanceIds' => [$id]])['Reservations'][0]['Instances'][0] ?? [];
        if (($instance['InstanceId'] ?? '') !== $id || ($instance['State']['Name'] ?? '') !== 'running') {
            throw new AwsPanelException('请选择当前区域中正在运行的实例');
        }
        $primary = Ec2Management::primaryInterface($instance);
        $eni = $primary['NetworkInterfaceId'] ?? '';
        $ip = $primary['PrivateIpAddress'] ?? '';
        if (!$eni || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new AwsPanelException('主网卡没有可用的私有 IPv4 地址');
        }

        // Verify DescribeAddresses permission before allocating billable resources.
        $old = self::primaryBinding($ec2, $eni, $ip, $id);
        if (!$additional && $old && ($primary['Association']['PublicIp'] ?? $old['PublicIp']) !== $old['PublicIp']) {
            throw new AwsPanelException('当前主 IP 的绑定信息有变，请刷新后重试');
        }

        try {
            // Never replay a billable write after an ambiguous SDK timeout.
            $allocated = $ec2->allocateAddress(['Domain' => 'vpc', '@retries' => 0]);
        } catch (Throwable $error) {
            $reason = $error instanceof AwsException && $error->getAwsErrorCode() === 'AddressLimitExceeded'
                ? '弹性 IP 配额不足' : '分配结果未确认，请核对本区域的弹性 IP、权限与配额';
            throw new AwsPanelException($reason . '。未更改原地址。');
        }
        $allocation = $allocated['AllocationId'] ?? '';
        $public = $allocated['PublicIp'] ?? '';
        if (!$allocation || !filter_var($public, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || $allocation === ($old['AllocationId'] ?? null) || $public === ($old['PublicIp'] ?? null)) {
            throw new AwsPanelException('分配响应不完整，请核对区域内的弹性 IP。未更改原地址。');
        }
        if ($additional) {
            try {
                $assigned = $ec2->assignPrivateIpAddresses([
                    'NetworkInterfaceId' => $eni, 'SecondaryPrivateIpAddressCount' => 1,
                    '@retries' => 0,
                ]);
                $secondary = $assigned['AssignedPrivateIpAddresses'][0]['PrivateIpAddress'] ?? '';
                $known = array_column($primary['PrivateIpAddresses'] ?? [], 'PrivateIpAddress');
                if (($assigned['NetworkInterfaceId'] ?? $eni) !== $eni || $secondary === $ip
                    || in_array($secondary, $known, true) || !filter_var($secondary, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    throw new AwsPanelException();
                }
                $ip = $secondary;
            } catch (Throwable $error) {
                $cleanup = self::releaseUnused($ec2, $allocation, $public)
                    ? '本次分配的弹性 IP 已释放。' : "请检查弹性 IP {$public} 是否闲置并继续计费。";
                throw new AwsPanelException("无法确认辅助私有 IP，请核对网卡 {$eni} 的地址和配额。{$cleanup}");
            }
        } else {
            // Allocation can take time. Avoid replacing an address changed in the meantime.
            try {
                $unchanged = self::primaryBinding($ec2, $eni, $ip, $id) === $old;
            } catch (Throwable $error) {
                $unchanged = false;
            }
            if (!$unchanged) {
                $cleanup = self::releaseUnused($ec2, $allocation, $public)
                    ? '新弹性 IP 已释放。' : "请核对新弹性 IP {$public} 是否仍在计费。";
                throw new AwsPanelException("无法确认原绑定未变化，已取消更换。{$cleanup}");
            }
        }
        try {
            // EC2 replaces the target's old EIP automatically. Disallow taking the
            // new allocation from another resource. Never detach the old one first.
            $association = $ec2->associateAddress([
                'AllocationId' => $allocation, 'NetworkInterfaceId' => $eni,
                'PrivateIpAddress' => $ip, 'AllowReassociation' => false, '@retries' => 0,
            ]);
        } catch (Throwable $error) {
            // Do not roll back an ambiguous timeout. A stale DescribeAddresses read can
            // report an address as idle while the association is being propagated.
            if ($error instanceof AwsException && $error->getStatusCode() >= 400 && $error->getStatusCode() < 500
                && $error->getStatusCode() !== 408 && self::releaseUnused($ec2, $allocation, $public)) {
                if ($additional) {
                    try {
                        $ec2->unassignPrivateIpAddresses([
                            'NetworkInterfaceId' => $eni, 'PrivateIpAddresses' => [$ip], '@retries' => 0,
                        ]);
                    } catch (Throwable $cleanup) {
                        throw new AwsPanelException("绑定被拒绝，新弹性 IP 已释放。请手动核对网卡 {$eni} 的辅助私有 IP {$ip}。");
                    }
                }
                throw new AwsPanelException('AWS 拒绝绑定，已清理本次新增地址。请核对网络和权限。');
            }
            throw new AwsPanelException("绑定结果未确认，未主动释放原地址。请核对弹性 IP {$public} 和网卡 {$eni} 上的 {$ip} 后再操作。");
        }

        // Association visibility can lag the write. Retry only the read, never the binding.
        $bound = self::read($ec2, $allocation, $public);
        for ($i = 0; $i < 2 && empty($bound['AssociationId']); $i++) {
            usleep(250000 * ($i + 1));
            $bound = self::read($ec2, $allocation, $public);
        }
        if (($bound['NetworkInterfaceId'] ?? null) !== $eni || ($bound['PrivateIpAddress'] ?? null) !== $ip
            || ($bound['InstanceId'] ?? $id) !== $id || empty($bound['AssociationId'])
            || ($association['AssociationId'] ?? null) !== $bound['AssociationId']) {
            throw new AwsPanelException("已提交绑定，暂未确认结果。请核对 {$public} 与 {$ip} 的关联及闲置地址，避免重复分配。");
        }
        $message = $additional
            ? "已将新弹性 IP {$public} 绑定到辅助私有 IPv4 {$ip}，可能需要在操作系统内手动配置网卡。"
            : "主公网 IPv4 已换为 {$public}。";
        if (!$additional && $old && $old['AllocationId'] !== $allocation) {
            $message .= self::releaseUnused($ec2, $old['AllocationId'], $old['PublicIp'])
                ? "原弹性 IP {$old['PublicIp']} 已释放。" : "原弹性 IP {$old['PublicIp']} 未确认释放，可能继续计费，请手动核对。";
        }
        return [
            'message' => $message,
            'old_ip' => $old['PublicIp'] ?? $primary['Association']['PublicIp'] ?? 'null',
            'new_ip' => $public,
            'allocation_id' => $allocation,
            'instance' => $instance,
        ];
    }

    public static function autoAssignedIpv4(object $ec2, string $id, array $instance): string
    {
        $primary = Ec2Management::primaryInterface($instance);
        $eni = $primary['NetworkInterfaceId'] ?? '';
        $private = $primary['PrivateIpAddress'] ?? '';
        $public = $primary['Association']['PublicIp'] ?? $instance['PublicIpAddress'] ?? '';
        if (($instance['InstanceId'] ?? '') !== $id || ($instance['State']['Name'] ?? '') !== 'running'
            || !$eni || !filter_var($private, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !filter_var($public, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !empty($primary['Association']['AllocationId']) || self::primaryBinding($ec2, $eni, $private, $id)) {
            throw new AwsPanelException('停机换 IP 仅支持主网卡使用自动分配公网 IPv4 的运行中实例');
        }
        return $public;
    }

    private static function primaryBinding(object $ec2, string $eni, string $ip, string $id): array
    {
        $current = $ec2->describeAddresses(['Filters' => [
            ['Name' => 'network-interface-id', 'Values' => [$eni]],
            ['Name' => 'private-ip-address', 'Values' => [$ip]],
        ]])['Addresses'] ?? null;
        if ($current === []) {
            return [];
        }
        $old = $current[0] ?? [];
        if (!is_array($current) || count($current) !== 1 || ($old['NetworkInterfaceId'] ?? null) !== $eni
            || ($old['PrivateIpAddress'] ?? null) !== $ip || ($old['InstanceId'] ?? $id) !== $id
            || empty($old['AllocationId']) || empty($old['AssociationId']) || !empty($old['ServiceManaged'])
            || !filter_var($old['PublicIp'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new AwsPanelException('无法确认当前主 IP 的绑定状态，请刷新后重试');
        }
        return [
            'AllocationId' => $old['AllocationId'], 'AssociationId' => $old['AssociationId'], 'PublicIp' => $old['PublicIp'],
        ];
    }

    private static function read(object $ec2, string $allocation, string $public): array
    {
        try {
            $rows = $ec2->describeAddresses(['AllocationIds' => [$allocation]])['Addresses'] ?? [];
            if (!is_array($rows) || count($rows) !== 1) {
                return [];
            }
            $address = $rows[0] ?? [];
            if (($address['AllocationId'] ?? null) === $allocation && ($address['PublicIp'] ?? null) === $public) {
                return $address;
            }
        } catch (Throwable $error) {
            // Incomplete or failed reads never authorize a release.
        }
        return [];
    }

    public static function releaseUnusedInRegion(object $ec2): array
    {
        // DescribeAddresses exposes Domain on returned addresses, not as an API filter.
        $addresses = $ec2->describeAddresses([])['Addresses'] ?? null;
        if (!is_array($addresses)) {
            throw new AwsPanelException('无法读取区域内的弹性 IP，未执行释放');
        }
        $released = $failed = [];
        foreach ($addresses as $address) {
            if (!is_array($address) || ($address['Domain'] ?? null) !== 'vpc' || !self::idle($address)) {
                continue;
            }
            if (self::releaseUnused($ec2, $address['AllocationId'], $address['PublicIp'])) {
                $released[] = $address['PublicIp'];
            } else {
                $failed[] = $address['PublicIp'];
            }
        }
        return [$released, $failed];
    }

    private static function idle(array $address): bool
    {
        return !empty($address['AllocationId']) && filter_var($address['PublicIp'] ?? null, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && empty($address['ServiceManaged']) && empty($address['NetworkInterfaceId']) && empty($address['AssociationId'])
            && empty($address['InstanceId']) && empty($address['PrivateIpAddress']);
    }

    private static function releaseUnused(object $ec2, string $allocation, string $public): bool
    {
        if (!self::idle(self::read($ec2, $allocation, $public))) {
            return false;
        }
        try {
            $ec2->releaseAddress(['AllocationId' => $allocation, '@retries' => 0]);
            return true;
        } catch (Throwable $error) {
            return false;
        }
    }
}

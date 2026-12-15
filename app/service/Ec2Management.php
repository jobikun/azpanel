<?php
declare(strict_types=1);

namespace app\service;

use app\controller\AwsApi;
use app\controller\AwsList;
use RuntimeException;

/** Build EC2 requests here so the SDK and the offline tests exercise the same operations. */
final class Ec2Management
{
    public static function inventory(object $ec2): array
    {
        $reservations = [];
        $params = ['MaxResults' => 500];
        for ($i = 0; $i < 100; $i++) {
            $page = $ec2->describeInstances($params)->toArray();
            if (!is_array($page['Reservations'] ?? null)) {
                throw new RuntimeException('EC2 实例列表响应无效');
            }
            array_push($reservations, ...$page['Reservations']);
            if (empty($page['NextToken'])) {
                return ['Reservations' => $reservations];
            }
            $params['NextToken'] = $page['NextToken'];
        }
        throw new RuntimeException('EC2 实例列表超出分页限制');
    }

    public static function primaryInterface(array $instance): array
    {
        $primary = [];
        foreach ($instance['NetworkInterfaces'] ?? [] as $interface) {
            $attachment = $interface['Attachment'] ?? [];
            if (($attachment['DeviceIndex'] ?? null) === 0 && ($attachment['NetworkCardIndex'] ?? 0) === 0) {
                if ($primary) {
                    return [];
                }
                $primary = $interface;
            }
        }
        return $primary;
    }

    public static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^i-(?:[0-9a-f]{8}|[0-9a-f]{17})$/D', $value)) {
            throw new AwsPanelException('EC2 实例 ID 不正确');
        }
        return $value;
    }

    public static function power(object $ec2, string $action, array $instances, string $confirmation): array
    {
        if (!$instances || count($instances) > 100) {
            throw new AwsPanelException('请选择 1 至 100 台实例');
        }
        $ids = array_values(array_unique(array_map([self::class, 'id'], $instances)));
        $action = AwsApi::normalizeInstanceAction($action);
        if ($action === 'terminateInstances' && $confirmation !== (count($ids) === 1 ? $ids[0] : 'TERMINATE ' . count($ids))) {
            throw new AwsPanelException('请核对终止实例的确认内容');
        }
        return AwsApi::manageInstances($ec2, $action, $ids);
    }

    public static function configure(object $ec2, array $input): void
    {
        $id = self::id($input['instance_id'] ?? null);
        $value = $input['value'] ?? null;
        $action = $input['action'] ?? null;
        switch ($action) {
            case 'rename':
                if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 256 || preg_match('/[\x00-\x1F]/', $value)) {
                    throw new AwsPanelException('实例名称应为 1 至 256 字');
                }
                $ec2->createTags(['Resources' => [$id], 'Tags' => [['Key' => 'Name', 'Value' => trim($value)]]]);
                break;
            case 'resize':
                if (!is_string($value) || !preg_match('/^[a-z0-9-]{1,40}\.[a-z0-9-]{1,24}$/D', $value)) {
                    throw new AwsPanelException('请检查 EC2 规格名称');
                }
                $current = $ec2->describeInstances(['InstanceIds' => [$id]])['Reservations'][0]['Instances'][0] ?? [];
                if (($current['InstanceId'] ?? '') !== $id || ($current['State']['Name'] ?? '') !== 'stopped') {
                    throw new AwsPanelException('请先停止实例，待状态变为已停止再调整规格');
                }
                $target = AwsList::isArmInstanceType($value) ? 'arm64' : 'x86_64';
                if (($current['Architecture'] ?? '') !== $target) {
                    throw new AwsPanelException('目标规格与当前实例架构不匹配或无法确认架构，请刷新实例');
                }
                $ec2->modifyInstanceAttribute(['InstanceId' => $id, 'InstanceType' => ['Value' => $value]]);
                break;
            case 'protection':
            case 'monitoring':
                if (!is_bool($value)) {
                    throw new AwsPanelException('请选择开启或关闭');
                }
                if ($action === 'protection') {
                    $ec2->modifyInstanceAttribute(['InstanceId' => $id, 'DisableApiTermination' => ['Value' => $value]]);
                } elseif ($value) {
                    $ec2->monitorInstances(['InstanceIds' => [$id]]);
                } else {
                    $ec2->unmonitorInstances(['InstanceIds' => [$id]]);
                }
                break;
            default:
                throw new AwsPanelException('不支持的 EC2 设置');
        }
    }
}

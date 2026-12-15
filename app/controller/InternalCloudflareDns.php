<?php
declare(strict_types=1);

namespace app\controller;

use app\BaseController;
use app\model\Aws;
use app\model\AwsServer;
use app\model\Azure;
use app\model\AzureServer;
use app\model\AlibabaAccount;
use app\model\Config;
use app\service\AlibabaHttpDnsZone;
use app\service\AwsPanelException;
use app\service\Ec2Address;
use app\service\Ec2Ipv6;
use app\service\Ec2Management;
use think\helper\Str;

class InternalCloudflareDns extends BaseController
{
    public function alibabaHttpDns()
    {
        $payload = $this->payload();
        $auth_error = $this->authError($payload);
        if ($auth_error !== null) {
            return json(['status' => 'failed', 'message' => $auth_error['message']], $auth_error['code']);
        }

        try {
            $method = strtoupper((string) request()->method());
            $account_id = (int) ($payload['account_id'] ?? 0);
            if ($account_id <= 0) {
                $accounts = [];
                foreach (AlibabaAccount::order('id', 'desc')->select() as $account) {
                    $accounts[] = [
                        'id' => (int) $account->id,
                        'name' => (string) $account->name,
                        'access_key_hint' => substr((string) $account->access_key_id, 0, 8) . '…' . substr((string) $account->access_key_id, -4),
                        'proxy' => ProxyController::getProxyLabelForAccountZh($account),
                    ];
                }
                return json(['status' => 'success', 'data' => ['accounts' => $accounts]]);
            }

            $account = AlibabaAccount::find($account_id);
            if ($account === null) { throw new \InvalidArgumentException('Alibaba Cloud account not found'); }
            $api = new AlibabaHttpDnsZone($account);
            $zone_id = trim((string) ($payload['zone_id'] ?? ''));
            if ($zone_id === '') {
                if ($method !== 'GET') { throw new \InvalidArgumentException('zone_id is required'); }
                return json(['status' => 'success', 'data' => ['zones' => $api->zones()]]);
            }

            $record_id = trim((string) ($payload['record_id'] ?? ''));
            if ($record_id === '') {
                if ($method !== 'GET') { throw new \InvalidArgumentException('record_id is required'); }
                return json(['status' => 'success', 'data' => ['records' => $api->records($zone_id)]]);
            }
            if ($method === 'GET') {
                foreach ($api->records($zone_id) as $record) {
                    if ((string) ($record['RecordId'] ?? '') === $record_id) {
                        return json(['status' => 'success', 'data' => ['record' => $record]]);
                    }
                }
                throw new \InvalidArgumentException('HTTPDNS record not found');
            }

            if ($method !== 'PUT' && $method !== 'PATCH') { throw new \InvalidArgumentException('Unsupported HTTP method'); }
            $record = [
                'rr' => trim((string) ($payload['rr'] ?? '')),
                'type' => strtoupper(trim((string) ($payload['type'] ?? ''))),
                'value' => trim((string) ($payload['value'] ?? '')),
                'ttl' => (int) ($payload['ttl'] ?? 60),
                'line' => trim((string) ($payload['line'] ?? 'default')) ?: 'default',
                'weight' => (int) ($payload['weight'] ?? 1),
                'weight_status' => 'keep',
                'priority' => (int) ($payload['priority'] ?? 1),
                'remark' => trim((string) ($payload['remark'] ?? '')),
            ];
            if ($record['rr'] === '' || $record['type'] === '' || $record['value'] === '') {
                throw new \InvalidArgumentException('rr, type and value are required');
            }
            $result = $api->updateRecord($record_id, $zone_id, $record);
            return json(['status' => 'success', 'data' => ['record' => $record + ['record_id' => $record_id], 'result' => $result]]);
        } catch (\Throwable $e) {
            $code = $e instanceof \InvalidArgumentException ? 400 : 500;
            return json(['status' => 'failed', 'message' => $e->getMessage()], $code);
        }
    }

    public function changeIp()
    {
        $payload = $this->payload();
        $auth_error = $this->authError($payload);
        if ($auth_error !== null) {
            return json([
                'status' => 'failed',
                'message' => $auth_error['message'],
            ], $auth_error['code']);
        }

        try {
            $provider = strtolower(trim((string) ($payload['provider'] ?? '')));
            $ip_version = $this->normalizeIpVersion((string) ($payload['ip_version'] ?? 'ipv4'));

            if ($provider === 'azure') {
                $data = $this->changeAzure($payload, $ip_version);
            } elseif ($provider === 'aws') {
                $data = $this->changeAws($payload, $ip_version);
            } else {
                throw new \InvalidArgumentException('Unsupported provider: ' . ($provider === '' ? 'empty' : $provider));
            }

            return json([
                'status' => 'success',
                'data' => $data,
            ]);
        } catch (\Throwable $e) {
            $code = $e instanceof \InvalidArgumentException ? 400 : 500;
            return json([
                'status' => 'failed',
                'message' => ($provider ?? '') === 'aws'
                    ? AwsPanelException::message($e, 'AWS request failed. Verify the instance and addresses before retrying.')
                    : $e->getMessage(),
            ], $code);
        }
    }

    public function resources()
    {
        $payload = $this->payload();
        $auth_error = $this->authError($payload);
        if ($auth_error !== null) {
            return json([
                'status' => 'failed',
                'message' => $auth_error['message'],
            ], $auth_error['code']);
        }

        try {
            $provider = strtolower(trim((string) ($payload['provider'] ?? 'all')));
            $refresh = $this->isTruthy($payload['refresh'] ?? null);
            if (!in_array($provider, ['all', '', 'azure', 'aws'], true)) {
                throw new \InvalidArgumentException('Unsupported provider: ' . $provider);
            }

            $resources = [];
            if ($provider === 'all' || $provider === '' || $provider === 'azure') {
                $resources = array_merge($resources, $this->listAzureResources());
            }
            if ($provider === 'all' || $provider === '' || $provider === 'aws') {
                // 默认只读缓存表，秒回；仅当 refresh=1 时才实时拉取 AWS（慢，会走代理）
                if ($refresh) {
                    $this->syncAwsResourceCache($payload);
                }
                $requested_account = (int) ($payload['account_id'] ?? 0);
                $requested_region = trim((string) ($payload['region'] ?? $payload['location'] ?? ''));
                $resources = array_merge($resources, $this->listCachedAwsResources($requested_account, $requested_region));
            }

            return json([
                'status' => 'success',
                'data' => [
                    'resources' => $resources,
                ],
            ]);
        } catch (\Throwable $e) {
            $code = $e instanceof \InvalidArgumentException ? 400 : 500;
            return json([
                'status' => 'failed',
                'message' => $e->getMessage(),
            ], $code);
        }
    }

    /**
     * @return int[]|null 现存账号 id 列表；查询失败时返回 null（不过滤，宁可多显示也不误漏）
     */
    private function existingAccountIds(string $model_class): ?array
    {
        try {
            $ids = $model_class::column('id');
            return is_array($ids) ? array_map('intval', $ids) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function listAzureResources(): array
    {
        $items = [];
        // 账号删掉后残留的机器行不再对外返回，保持和面板里看到的列表一致
        $account_ids = $this->existingAccountIds(Azure::class);
        $servers = AzureServer::order('id', 'desc')->select();
        foreach ($servers as $server) {
            if ($account_ids !== null && !in_array((int) ($server->account_id ?? 0), $account_ids, true)) {
                continue;
            }
            $ip = trim((string) ($server->ip_address ?? ''));
            $items[] = [
                'key' => 'azure|' . (string) ($server->account_id ?? '') . '|' . (string) ($server->location ?? '') . '|' . (string) ($server->vm_id ?? '') . '|ipv4',
                'provider' => 'azure',
                'name' => (string) ($server->name ?? $server->vm_id ?? 'Azure VM'),
                'resource_id' => (string) ($server->vm_id ?? ''),
                'account_id' => (string) ($server->account_id ?? ''),
                'region' => (string) ($server->location ?? ''),
                'ip_version' => 'ipv4',
                'current_ip' => $ip === 'null' ? '' : $ip,
                'status' => (string) ($server->status ?? ''),
                'remark' => (string) ($server->resource_group ?? ''),
                'port' => 22,
            ];
        }
        return $items;
    }

    /**
     * 实时拉取 AWS 实例并写入 aws_server 缓存表。
     * 慢操作（遍历账户×区域，可能走代理），由 refresh 参数或定时命令触发，不在普通列表请求里执行。
     *
     * @return int 本次同步到的实例条目数
     */
    public static function syncAwsResourceCache(array $payload = []): int
    {
        $requested_account = (int) ($payload['account_id'] ?? 0);
        $requested_region = trim((string) ($payload['region'] ?? $payload['location'] ?? ''));
        $accounts = Aws::where('disable', 0)->order('id', 'desc')->select();
        if ($requested_region !== '' && !isset(AwsList::instanceRegion()[$requested_region])) {
            return 0;
        }
        $regions = $requested_region !== '' ? [$requested_region => $requested_region] : AwsList::instanceRegion();
        $synced = 0;

        foreach ($accounts as $account) {
            if ($requested_account > 0 && (int) $account->id !== $requested_account) {
                continue;
            }
            // 每个账号都走它自己绑定的代理
            try {
                $proxy_url = ProxyController::getProxyUrlForAccount($account);
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($regions as $region => $_label) {
                try {
                    $client = AwsApi::createAWSClient($region, $account->ak, $account->sk, $proxy_url !== null && $proxy_url !== '', 'ec2', $proxy_url);
                    $result = Ec2Management::inventory($client);
                } catch (\Throwable $e) {
                    continue;
                }

                $synced += self::cacheAwsInstances((int) $account->id, $region, $result);
            }
        }

        self::pruneAwsResourcesOfDeletedAccounts();

        return $synced;
    }

    /**
     * 删除已不存在账号残留的缓存行。账号删掉后不会再被同步，
     * 不清理的话这些机器会永远留在缓存表里。
     */
    private static function pruneAwsResourcesOfDeletedAccounts(): void
    {
        try {
            $known_ids = Aws::column('id');
            if (!is_array($known_ids)) {
                return;
            }
            $known_ids = array_map('intval', $known_ids);
            if ($known_ids === []) {
                AwsServer::where('id', '>', 0)->delete();
                return;
            }
            AwsServer::where('account_id', 'not in', $known_ids)->delete();
        } catch (\Throwable $e) {
        }
    }

    /**
     * 把一次 describeInstances 的结果写入 aws_server 缓存表。
     * 供定时同步和面板正常浏览（UserAwsServer::read）共用——加载到的实例顺手存下来。
     *
     * @return int 写入的实例条目数
     */
    public static function cacheAwsInstances(int $account_id, string $region, array $describe_result): int
    {
        $region = trim($region);
        if ($account_id <= 0 || $region === '') {
            return 0;
        }
        $cached = 0;
        $active_keys = [];
        foreach (($describe_result['Reservations'] ?? []) as $reservation) {
            foreach (($reservation['Instances'] ?? []) as $instance) {
                $state = (string) ($instance['State']['Name'] ?? 'unknown');
                if ($state === 'terminated' || $state === 'shutting-down') {
                    continue;
                }
                $instance_id = (string) ($instance['InstanceId'] ?? '');
                if ($instance_id === '') {
                    continue;
                }
                $name = self::awsInstanceName($instance, $instance_id);
                $public_ipv4 = self::awsInstancePublicIpv4($instance);
                if ($public_ipv4 !== '') {
                    $key = 'aws|' . $account_id . '|' . $region . '|' . $instance_id . '|ipv4';
                    $active_keys[$key] = true;
                    self::persistAwsResource([
                        'key' => $key,
                        'name' => $name,
                        'resource_id' => $instance_id,
                        'account_id' => (string) $account_id,
                        'region' => $region,
                        'ip_version' => 'ipv4',
                        'current_ip' => $public_ipv4,
                        'status' => $state,
                        'instance_type' => (string) ($instance['InstanceType'] ?? ''),
                    ]);
                    $cached++;
                }
                foreach (self::awsInstanceIpv6Addresses($instance) as $ipv6) {
                    $key = 'aws|' . $account_id . '|' . $region . '|' . $instance_id . '|ipv6|' . $ipv6;
                    $active_keys[$key] = true;
                    self::persistAwsResource([
                        'key' => $key,
                        'name' => $name . ' IPv6',
                        'resource_id' => $instance_id,
                        'account_id' => (string) $account_id,
                        'region' => $region,
                        'ip_version' => 'ipv6',
                        'current_ip' => $ipv6,
                        'status' => $state,
                        'instance_type' => (string) ($instance['InstanceType'] ?? ''),
                    ]);
                    $cached++;
                }
            }
        }
        self::pruneStaleAwsResources($account_id, $region, array_keys($active_keys));
        return $cached;
    }

    private static function pruneStaleAwsResources(int $account_id, string $region, array $active_keys): void
    {
        try {
            $query = AwsServer::where('account_id', $account_id)->where('region', $region);
            if ($active_keys === []) {
                $query->delete();
                return;
            }

            $query->where('resource_key', 'not in', $active_keys)->delete();
        } catch (\Throwable $e) {
        }
    }

    public static function cacheCreatedAwsInstance(int $account_id, string $region, array $instance): int
    {
        $region = trim($region);
        $instance_id = trim((string) ($instance['instance_id'] ?? ''));
        if ($account_id <= 0 || $region === '' || $instance_id === '') {
            return 0;
        }

        $name = trim((string) ($instance['name'] ?? ''));
        if ($name === '') {
            $name = $instance_id;
        }
        $status = trim((string) ($instance['status'] ?? 'running'));
        $instance_type = (string) ($instance['instance_type'] ?? '');
        $remark = (string) ($instance['remark'] ?? '');
        $cached = 0;

        $public_ipv4 = trim((string) ($instance['public_ip'] ?? ''));
        if ($public_ipv4 !== '') {
            self::persistAwsResource([
                'key' => 'aws|' . $account_id . '|' . $region . '|' . $instance_id . '|ipv4',
                'name' => $name,
                'resource_id' => $instance_id,
                'account_id' => (string) $account_id,
                'region' => $region,
                'ip_version' => 'ipv4',
                'current_ip' => $public_ipv4,
                'status' => $status,
                'instance_type' => $instance_type,
                'remark' => $remark,
            ]);
            $cached++;
        }

        $ipv6_addresses = [];
        $ipv6_addr = trim((string) ($instance['ipv6_addr'] ?? ''));
        if ($ipv6_addr !== '') {
            $ipv6_addresses[$ipv6_addr] = true;
        }
        $extra_ipv6_addresses = $instance['ipv6_addresses'] ?? [];
        if (!is_array($extra_ipv6_addresses)) {
            $extra_ipv6_addresses = [$extra_ipv6_addresses];
        }
        foreach ($extra_ipv6_addresses as $ipv6) {
            $ipv6 = trim((string) $ipv6);
            if ($ipv6 !== '') {
                $ipv6_addresses[$ipv6] = true;
            }
        }

        foreach (array_keys($ipv6_addresses) as $ipv6) {
            self::persistAwsResource([
                'key' => 'aws|' . $account_id . '|' . $region . '|' . $instance_id . '|ipv6|' . $ipv6,
                'name' => $name . ' IPv6',
                'resource_id' => $instance_id,
                'account_id' => (string) $account_id,
                'region' => $region,
                'ip_version' => 'ipv6',
                'current_ip' => $ipv6,
                'status' => $status,
                'instance_type' => $instance_type,
                'remark' => $remark,
            ]);
            $cached++;
        }

        return $cached;
    }

    private static function ownsAwsAccount(int $userId, int $accountId, string $region): bool
    {
        try {
            return $userId > 0 && $accountId > 0 && isset(AwsList::instanceRegion()[$region])
                && Aws::where('user_id', $userId)->where('disable', 0)->find($accountId) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function cacheChangedAwsIpv4(int $userId, int $account_id, string $region, array $instance, string $new_ip): bool
    {
        $id = (string) ($instance['InstanceId'] ?? '');
        if ($id === '' || !filter_var($new_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !self::ownsAwsAccount($userId, $account_id, $region)) {
            return false;
        }
        return self::persistAwsResource([
            'key' => 'aws|' . $account_id . '|' . $region . '|' . $id . '|ipv4',
            'name' => self::awsInstanceName($instance, $id),
            'resource_id' => $id,
            'account_id' => $account_id,
            'region' => $region,
            'ip_version' => 'ipv4',
            'current_ip' => $new_ip,
            'status' => (string) ($instance['State']['Name'] ?? 'running'),
            'instance_type' => (string) ($instance['InstanceType'] ?? ''),
        ]);
    }

    /** A single-instance refresh must never prune another instance, region, account or IP family. */
    public static function cacheVerifiedAwsIpv6(int $userId, int $accountId, string $region, array $instance): bool
    {
        try {
            $id = Ec2Management::id($instance['InstanceId'] ?? null);
            $ips = self::awsInstanceIpv6Addresses($instance);
            if (!$ips || !self::ownsAwsAccount($userId, $accountId, $region)) {
                return false;
            }
            $remark = self::cachedAwsRemark($accountId, $region, $id, 'ipv6');
            if ($remark === '') {
                $remark = self::cachedAwsRemark($accountId, $region, $id, 'ipv4');
            }
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) || !self::persistAwsResource([
                    'key' => 'aws|' . $accountId . '|' . $region . '|' . $id . '|ipv6|' . $ip,
                    'resource_id' => $id,
                    'account_id' => $accountId,
                    'region' => $region,
                    'ip_version' => 'ipv6',
                    'name' => self::awsInstanceName($instance, $id) . ' IPv6',
                    'current_ip' => $ip,
                    'status' => (string) ($instance['State']['Name'] ?? 'running'),
                    'instance_type' => (string) ($instance['InstanceType'] ?? ''),
                    'remark' => $remark,
                ])) {
                    return false;
                }
            }
            AwsServer::where('account_id', $accountId)->where('region', $region)
                ->where('instance_id', $id)->where('ip_version', 'ipv6')
                ->whereNotIn('current_ip', $ips)->delete();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function cachedAwsRemark(int $account_id, string $region, string $instance_id, string $ip_version): string
    {
        try {
            $server = AwsServer::where('account_id', $account_id)
                ->where('region', $region)
                ->where('instance_id', $instance_id)
                ->where('ip_version', $ip_version)
                ->order('updated_at', 'desc')
                ->find();
            return $server === null ? '' : (string) ($server->remark ?? '');
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function persistAwsResource(array $item): bool
    {
        try {
            $resource_key = (string) ($item['key'] ?? '');
            if ($resource_key === '') {
                return false;
            }
            $now = time();
            $server = AwsServer::where('account_id', (int) $item['account_id'])->where('resource_key', $resource_key)->find();
            if ($server === null) {
                $server = new AwsServer();
                $server->resource_key = $resource_key;
                $server->created_at = $now;
            }
            $has_remark = array_key_exists('remark', $item);
            $server->account_id = (int) ($item['account_id'] ?? 0);
            $server->region = (string) ($item['region'] ?? '');
            $server->instance_id = (string) ($item['resource_id'] ?? '');
            $server->name = (string) ($item['name'] ?? $server->instance_id);
            $server->ip_version = (string) ($item['ip_version'] ?? 'ipv4');
            $server->current_ip = (string) ($item['current_ip'] ?? '');
            $server->status = (string) ($item['status'] ?? '');
            $server->instance_type = (string) ($item['instance_type'] ?? $server->instance_type ?? '');
            if ($has_remark) {
                $server->remark = (string) ($item['remark'] ?? '');
            }
            $server->last_seen_at = $now;
            $server->updated_at = $now;
            return $server->save();
        } catch (\Throwable $e) {
            // The endpoint must still work before the aws_server migration is applied.
            return false;
        }
    }

    private function listCachedAwsResources(int $requested_account = 0, string $requested_region = ''): array
    {
        try {
            $query = AwsServer::order('last_seen_at', 'desc');
            if ($requested_account > 0) {
                $query = $query->where('account_id', $requested_account);
            }
            if ($requested_region !== '') {
                $query = $query->where('region', $requested_region);
            }
            $servers = $query->select();
        } catch (\Throwable $e) {
            return [];
        }

        // 账号删掉后它的缓存行不会再被同步/清理，这里过滤掉，避免一直显示已删除的机器
        $account_ids = $this->existingAccountIds(Aws::class);
        $items = [];
        foreach ($servers as $server) {
            if ($account_ids !== null && !in_array((int) ($server->account_id ?? 0), $account_ids, true)) {
                continue;
            }
            $key = (string) ($server->resource_key ?? '');
            if ($key === '') {
                continue;
            }
            $last_seen_at = (int) ($server->last_seen_at ?? 0);
            $items[] = [
                'key' => $key,
                'provider' => 'aws',
                'name' => (string) ($server->name ?? $server->instance_id ?? 'AWS Instance'),
                'resource_id' => (string) ($server->instance_id ?? ''),
                'account_id' => (string) ($server->account_id ?? ''),
                'region' => (string) ($server->region ?? ''),
                'ip_version' => (string) ($server->ip_version ?? 'ipv4'),
                'current_ip' => (string) ($server->current_ip ?? ''),
                'status' => (string) ($server->status ?? ''),
                'remark' => (string) ($server->remark ?? ''),
                'port' => 22,
                'cached' => true,
                'last_seen_at' => $last_seen_at,
                'cache_age_seconds' => $last_seen_at > 0 ? max(0, time() - $last_seen_at) : null,
            ];
        }
        return $items;
    }

    private static function awsInstanceName($instance, string $fallback): string
    {
        foreach (($instance['Tags'] ?? []) as $tag) {
            if (($tag['Key'] ?? '') === 'Name' && trim((string) ($tag['Value'] ?? '')) !== '') {
                return trim((string) $tag['Value']);
            }
        }
        return $fallback;
    }

    private static function awsInstancePublicIpv4($instance): string
    {
        $ip = trim((string) ($instance['PublicIpAddress'] ?? ''));
        if ($ip !== '') {
            return $ip;
        }
        foreach (($instance['NetworkInterfaces'] ?? []) as $interface) {
            $ip = trim((string) ($interface['Association']['PublicIp'] ?? ''));
            if ($ip !== '') {
                return $ip;
            }
        }
        return '';
    }

    private static function awsInstanceIpv6Addresses($instance): array
    {
        $items = [];
        foreach (($instance['NetworkInterfaces'] ?? []) as $interface) {
            foreach (($interface['Ipv6Addresses'] ?? []) as $address) {
                $ip = trim((string) ($address['Ipv6Address'] ?? ''));
                if ($ip !== '') {
                    $items[$ip] = true;
                }
            }
        }
        return array_keys($items);
    }
    private function payload(): array
    {
        $params = request()->param();
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $params = array_merge($params, $decoded);
            }
        }

        return is_array($params) ? $params : [];
    }

    private function authError(array $payload): ?array
    {
        $expected = $this->expectedToken();
        if ($expected === '') {
            return [
                'code' => 500,
                'message' => 'CLOUDFLARE_DNS_INTERNAL_TOKEN is not configured in azpanel.',
            ];
        }

        $authorization = (string) request()->header('authorization', request()->header('Authorization', ''));
        $candidates = [];
        if (preg_match('/Bearer\s+(.+)/i', $authorization, $match)) {
            $candidates[] = trim($match[1]);
        }
        $candidates[] = trim((string) request()->header('x-cloudflare-dns-token', request()->header('X-Cloudflare-Dns-Token', '')));
        $candidates[] = trim((string) ($payload['token'] ?? ''));

        foreach ($candidates as $candidate) {
            if ($this->tokenMatches($expected, $candidate)) {
                return null;
            }
        }

        return [
            'code' => 401,
            'message' => 'Unauthorized internal API token.',
        ];
    }

    private function expectedToken(): string
    {
        foreach (['CLOUDFLARE_DNS_INTERNAL_TOKEN', 'CLOUDFLARE_DNS_TOKEN'] as $key) {
            $value = getenv($key);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        try {
            foreach (['cloudflare_dns.internal_token', 'cloudflare_dns_internal_token', 'cloudflare_dns.token'] as $key) {
                $value = env($key, '');
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $row = Config::where('item', 'cloudflare_dns_internal_token')->find();
            if ($row !== null && trim((string) $row->value) !== '') {
                return trim((string) $row->value);
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

    private function tokenMatches(string $expected, string $candidate): bool
    {
        $expected = trim($expected);
        $candidate = trim($candidate);
        if ($expected === '' || $candidate === '') {
            return false;
        }

        if (hash_equals($expected, $candidate)) {
            return true;
        }

        if (preg_match('/^[a-f0-9]{128}$/i', $expected)) {
            return hash_equals($expected, Tools::encryption($candidate));
        }

        return false;
    }

    private function normalizeIpVersion(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '' || $value === '4' || $value === 'v4' || $value === 'ipv4') {
            return 'ipv4';
        }
        if ($value === '6' || $value === 'v6' || $value === 'ipv6') {
            return 'ipv6';
        }

        throw new \InvalidArgumentException('Unsupported ip_version: ' . $value);
    }

    private function changeAzure(array $payload, string $ip_version): array
    {
        if ($ip_version !== 'ipv4') {
            throw new \InvalidArgumentException('Azure change-ip currently supports IPv4 only.');
        }

        $resource_id = trim((string) ($payload['resource_id'] ?? $payload['vm_id'] ?? ''));
        if ($resource_id === '') {
            throw new \InvalidArgumentException('Azure resource_id(vm_id) is required.');
        }

        $server = AzureServer::where('vm_id', $resource_id)->find();
        if ($server === null && ctype_digit($resource_id)) {
            $server = AzureServer::find((int) $resource_id);
        }
        if ($server === null) {
            throw new \RuntimeException('Azure server not found: ' . $resource_id);
        }

        $old_ip = (string) ($server->ip_address ?? '');

        $account = Azure::find($server->account_id);
        if ($account === null) {
            throw new \RuntimeException('Azure account not found: ' . $server->account_id);
        }

        $proxy_url = ProxyController::getProxyUrlForAccount($account);
        $client = ProxyController::createGuzzleClient($proxy_url, [], false);

        $sub_info = AzureApi::getAzureSubscription($server->account_id, $client);
        if (($sub_info['value'][0]['state'] ?? '') !== 'Enabled') {
            throw new \RuntimeException('Azure subscription is not Enabled.');
        }

        $resource_group = $server->resource_group;
        $network_details = AzureApi::getAzureNetworkInterfacesDetails(
            $server->account_id,
            $server->network_interfaces,
            $resource_group,
            $server->at_subscription_id,
            $client
        );

        $security_group_id = $network_details['properties']['networkSecurityGroup']['id'] ?? '';

        $new_ip_id = AzureApi::createAzurePublicNetworkIpv4(
            $client,
            $account,
            Str::substr($server->name, 0, 54) . '_ip4c_' . date('ymdHis'),
            $resource_group,
            $server->location,
            true
        );

        sleep(5);
        $old_ip_id = AzureApi::replacePrimaryNetworkInterfaceIpv4(
            $client,
            $account,
            $resource_group,
            $server->network_interfaces,
            $new_ip_id,
            $server->location,
            $security_group_id
        );

        sleep(3);
        AzureApi::deleteAzureResourceById($client, $account, $old_ip_id);

        $network_details = AzureApi::getAzureNetworkInterfacesDetails(
            $server->account_id,
            $server->network_interfaces,
            $resource_group,
            $server->at_subscription_id,
            $client
        );
        $new_ip = $network_details['properties']['ipConfigurations'][0]['properties']['publicIPAddress']['properties']['ipAddress'] ?? '';
        if ($new_ip === '') {
            throw new \RuntimeException('Azure returned empty new IPv4 address.');
        }

        $server->network_details = json_encode($network_details);
        $server->ip_address = $new_ip;
        $server->save();

        return [
            'provider' => 'azure',
            'resource_id' => (string) $server->vm_id,
            'account_id' => (string) $server->account_id,
            'region' => (string) $server->location,
            'ip_version' => 'ipv4',
            'old_ip' => $old_ip,
            'new_ip' => $new_ip,
        ];
    }

    private function changeAws(array $payload, string $ip_version): array
    {
        $account_id = (int) ($payload['account_id'] ?? 0);
        $region = trim((string) ($payload['region'] ?? $payload['location'] ?? ''));
        $instance_id = trim((string) ($payload['resource_id'] ?? $payload['instance_id'] ?? ''));

        if ($account_id <= 0) {
            throw new \InvalidArgumentException('AWS account_id is required.');
        }
        if (!isset(AwsList::instanceRegion()[$region])) {
            throw new \InvalidArgumentException('AWS region is required.');
        }
        if ($instance_id === '') {
            throw new \InvalidArgumentException('AWS resource_id(instance_id) is required.');
        }

        Ec2Management::id($instance_id);
        $account = Aws::where('disable', 0)->find($account_id);
        if ($account === null) {
            throw new \RuntimeException('AWS account not found: ' . $account_id);
        }

        $proxy_url = ProxyController::getProxyUrlForAccount($account);
        $client = AwsApi::createAWSClient($region, $account->ak, $account->sk, $proxy_url !== null && $proxy_url !== '', 'ec2', $proxy_url);

        $method = $this->normalizeChangeMethod((string) ($payload['method'] ?? $payload['ip_change_method'] ?? 'eip'));

        if ($method === 'stop_start') {
            if ($ip_version !== 'ipv4') {
                throw new \InvalidArgumentException('stop_start method only changes the auto-assigned IPv4 address.');
            }
            return $this->changeAwsViaStopStart($client, (int) $account->user_id, $account_id, $region, $instance_id);
        }

        if ($ip_version === 'ipv6') {
            $result = Ec2Ipv6::change($client, $instance_id, true, (string) ($payload['expected_ipv6'] ?? ''));
            $cached = self::cacheVerifiedAwsIpv6((int) $account->user_id, $account_id, $region, $result['instance']);
            unset($result['instance']);
            return [
                'provider' => 'aws',
                'resource_id' => $instance_id,
                'account_id' => (string) $account_id,
                'region' => $region,
                'ip_version' => 'ipv6',
                'old_ip' => $result['old_ip'] === '' ? 'null' : $result['old_ip'],
                'cached' => $cached,
            ] + $result;
        }

        return $this->changeAwsIpv4($client, (int) $account->user_id, $account_id, $region, $instance_id);
    }

    private function normalizeChangeMethod(string $value): string
    {
        $value = str_replace('-', '_', strtolower(trim($value)));
        if ($value === '' || $value === 'eip' || $value === 'elastic_ip' || $value === 'allocate') {
            return 'eip';
        }
        if ($value === 'stop_start' || $value === 'stopstart') {
            return 'stop_start';
        }

        throw new \InvalidArgumentException('Unsupported change method: ' . $value);
    }

    /**
     * 通过 stop -> start 让实例重新获取一个新的自动分配公网 IPv4。
     * 不消耗 EIP 配额，但实例会有 1~2 分钟停机；仅适用于使用自动公网 IP 的实例。
     * reboot（软重启）不会换 IP，必须真正 stop 后再 start。
     */
    private function changeAwsViaStopStart(object $client, int $userId, int $account_id, string $region, string $instance_id): array
    {
        @set_time_limit(300);

        $instance = $this->describeAwsInstance($client, $instance_id);
        $old_public_ip = Ec2Address::autoAssignedIpv4($client, $instance_id, $instance);

        $client->stopInstances(['InstanceIds' => [$instance_id], '@retries' => 0]);
        $this->waitForAwsInstanceState($client, $instance_id, 'stopped', 180);

        $client->startInstances(['InstanceIds' => [$instance_id], '@retries' => 0]);
        $this->waitForAwsInstanceState($client, $instance_id, 'running', 180);

        $instance = $this->describeAwsInstance($client, $instance_id);
        $new_public_ip = Ec2Address::autoAssignedIpv4($client, $instance_id, $instance);
        if ($old_public_ip === $new_public_ip) {
            throw new AwsPanelException('实例已重启，未确认公网 IPv4 发生变化，请核对后再操作');
        }
        self::cacheChangedAwsIpv4($userId, $account_id, $region, $instance, $new_public_ip);

        return [
            'provider' => 'aws',
            'resource_id' => $instance_id,
            'account_id' => (string) $account_id,
            'region' => $region,
            'ip_version' => 'ipv4',
            'old_ip' => $old_public_ip === '' ? 'null' : $old_public_ip,
            'new_ip' => $new_public_ip,
            'method' => 'stop_start',
        ];
    }

    private function describeAwsInstance(object $client, string $instance_id): array
    {
        $result = $client->describeInstances([
            'Filters' => [[
                'Name' => 'instance-id',
                'Values' => [$instance_id],
            ]],
        ]);
        $instance = $result['Reservations'][0]['Instances'][0] ?? null;
        if ($instance === null) {
            throw new \RuntimeException('AWS instance not found: ' . $instance_id);
        }

        return $instance;
    }

    private function waitForAwsInstanceState(object $client, string $instance_id, string $target_state, int $timeout_seconds = 180): void
    {
        $deadline = time() + $timeout_seconds;
        while (true) {
            $result = $client->describeInstances([
                'Filters' => [[
                    'Name' => 'instance-id',
                    'Values' => [$instance_id],
                ]],
            ]);
            $state = (string) ($result['Reservations'][0]['Instances'][0]['State']['Name'] ?? '');
            if ($state === $target_state) {
                return;
            }
            if (time() >= $deadline) {
                throw new \RuntimeException('Timed out waiting for AWS instance ' . $instance_id . ' to reach "' . $target_state . '" (current: ' . ($state === '' ? 'unknown' : $state) . ').');
            }
            sleep(3);
        }
    }

    private function changeAwsIpv4(object $client, int $userId, int $account_id, string $region, string $instance_id): array
    {
        $result = Ec2Address::assign($client, $instance_id, false);
        $cached = self::cacheChangedAwsIpv4($userId, $account_id, $region, $result['instance'], $result['new_ip']);
        unset($result['instance']);
        return [
            'provider' => 'aws',
            'resource_id' => $instance_id,
            'account_id' => (string) $account_id,
            'region' => $region,
            'ip_version' => 'ipv4',
            'cached' => $cached,
        ] + $result;
    }

    private function isTruthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}

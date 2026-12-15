<?php
declare(strict_types=1);

namespace app\service;

use InvalidArgumentException;
use RuntimeException;

/** DigitalOcean API v2. Only fixed endpoints and explicitly selected fields are forwarded. */
final class DigitalOceanApi implements CloudProvider
{
    private const SLUG = '/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,254}$/D';
    private const HOST = '/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,253}[a-zA-Z0-9])?$/D';
    private const UUID = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD';
    private const TAG = '/^[a-zA-Z0-9_:-]{1,255}$/D';
    private const METRICS = [
        'cpu', 'bandwidth', 'filesystem_free', 'filesystem_size', 'load_1', 'load_5', 'load_15',
        'memory_cached', 'memory_free', 'memory_total', 'memory_available',
    ];

    public function __construct(private CloudHttp $http)
    {
    }

    public function profile(): array
    {
        $account = $this->query('account');
        if (!is_string($account['email'] ?? null) || trim($account['email']) === '') {
            throw new RuntimeException('无法获取 DigitalOcean 账户邮箱，请检查 account:read 权限');
        }
        // A single email can belong to multiple teams.
        $identity = isset($account['team']) ? ($account['team']['uuid'] ?? null) : ($account['uuid'] ?? null);
        if (!is_string($identity) || trim($identity) === '') {
            throw new RuntimeException('无法获取 DigitalOcean 团队或账户编号');
        }
        return [
            'email' => $account['email'],
            'username' => $identity,
            'status' => $account['status'] ?? '',
        ];
    }

    public function query(string $resource, array $params = []): array
    {
        $id = $params['id'] ?? null;
        return match ($resource) {
            'account' => $this->read('account', 'account'),
            'billing' => $this->http->request('GET', 'customers/my/balance'),
            'billing_history' => $this->items('customers/my/billing_history', 'billing_history'),
            'instances' => $this->items('droplets', 'droplets', isset($params['type'])
                ? ['type' => self::choice($params['type'], ['gpus'], 'type')] : []),
            'instance' => $this->read('droplets/' . self::number($id), 'droplet'),
            'regions' => $this->items('regions', 'regions'),
            'plans' => $this->items('sizes', 'sizes'),
            'images' => $this->items('images', 'images', ($params['type'] ?? '') === 'private'
                ? ['private' => 'true']
                : ['type' => self::choice($params['type'] ?? 'distribution', ['distribution', 'application'], 'type')]),
            'keys' => $this->items('account/keys', 'ssh_keys'),
            'events' => self::rows($this->http->request('GET',
                ($id === null ? '' : 'droplets/' . self::number($id) . '/') . 'actions', [],
                ['per_page' => 100, 'page' => self::number($params['page'] ?? 1, 'page')]), 'actions'),
            'event' => $this->read('actions/' . self::number($id), 'action'),
            'metrics' => $this->metrics($params),
            'backups' => $this->items('droplets/' . self::number($id) . '/backups', 'backups'),
            'backup_policy' => $this->read('droplets/' . self::number($id) . '/backups/policy', 'policy'),
            'snapshots' => $this->items(($id === null ? '' : 'droplets/' . self::number($id) . '/') . 'snapshots', 'snapshots'),
            'volumes' => $this->items('volumes', 'volumes'),
            'volume_snapshots' => $this->items('volumes/' . self::uuid($id) . '/snapshots', 'snapshots'),
            'vpcs' => $this->items('vpcs', 'vpcs'),
            'vpc_members' => $this->items('vpcs/' . self::uuid($id) . '/members', 'members'),
            'firewalls' => $this->items(($id === null ? '' : 'droplets/' . self::number($id) . '/') . 'firewalls', 'firewalls'),
            'firewall' => $this->read('firewalls/' . self::uuid($id), 'firewall'),
            'domains' => $this->items('domains', 'domains'),
            'records' => $this->items('domains/' . self::domain($params['domain_id'] ?? null) . '/records', 'domain_records'),
            'ips' => $this->items('reserved_ips', 'reserved_ips'),
            'projects' => $this->items('projects', 'projects'),
            'project_resources' => $this->items('projects/' . self::uuid($id) . '/resources', 'resources'),
            'tags' => $this->items('tags', 'tags'),
            'databases' => array_map([self::class, 'databaseSummary'], $this->items('databases', 'databases')),
            'clusters' => array_map([self::class, 'clusterSummary'], $this->items('kubernetes/clusters', 'kubernetes_clusters')),
            'balancers' => array_map([self::class, 'balancerSummary'], $this->items('load_balancers', 'load_balancers')),
            default => throw new InvalidArgumentException('不支持的 DigitalOcean 查询'),
        };
    }

    // Managed services can include credentials even on list endpoints. Only project display fields.
    private static function summary(array $row, array $fields): array
    {
        $result = [];
        foreach (array_merge(['id', 'name', 'region', 'status', 'created_at'], $fields) as $field) {
            $result[$field] = is_string($row[$field] ?? null) ? $row[$field] : '';
        }
        return $result;
    }

    private static function databaseSummary(array $row): array
    {
        return self::summary($row, ['engine', 'version', 'size']) + [
            'num_nodes' => is_int($row['num_nodes'] ?? null) ? $row['num_nodes'] : null,
        ];
    }

    private static function clusterSummary(array $row): array
    {
        $row['status'] = $row['status']['state'] ?? '';
        $pools = $row['node_pools'] ?? null;
        $count = is_array($pools) ? 0 : null;
        if (is_array($pools)) {
            foreach ($pools as $pool) {
                if (!is_int($pool['count'] ?? null)) {
                    $count = null;
                    break;
                }
                $count += $pool['count'];
            }
        }
        return self::summary($row, ['version']) + [
            'num_nodes' => $count,
            'num_pools' => is_array($pools) ? count($pools) : null,
        ];
    }

    private static function balancerSummary(array $row): array
    {
        $row['region'] = $row['region']['slug'] ?? (($row['type'] ?? '') === 'GLOBAL' ? 'global' : '');
        return self::summary($row, ['ip', 'type', 'size']) + [
            'size_unit' => is_int($row['size_unit'] ?? null) ? $row['size_unit'] : null,
            'num_droplets' => is_array($row['droplet_ids'] ?? null) ? count($row['droplet_ids']) : null,
        ];
    }

    private function read(string $path, string $key, array $query = []): array
    {
        return self::extract($this->http->request('GET', $path, [], $query), $key);
    }

    private static function extract(array $data, string $key): array
    {
        if (!is_array($data[$key] ?? null)) {
            throw new RuntimeException('DigitalOcean 返回的数据缺少 ' . $key . '，请刷新确认');
        }
        return $data[$key];
    }

    private static function rows(array $data, string $key): array
    {
        // Some empty collections are encoded as null. Missing fields and
        // null single-resource or mutation responses must still fail.
        if (array_key_exists($key, $data) && $data[$key] === null) {
            return [];
        }
        $rows = self::extract($data, $key);
        $index = 0;
        foreach ($rows as $i => $row) {
            if ($i !== $index++ || !is_array($row)) {
                throw new RuntimeException('DigitalOcean 返回的列表格式错误');
            }
        }
        return $rows;
    }

    private function items(string $path, string $key, array $filters = []): array
    {
        $items = [];
        $initialTotal = null;
        $received = 0;
        for ($page = 1; $page <= 100; $page++) {
            $data = $this->http->request('GET', $path, [], $filters + ['page' => $page, 'per_page' => 200]);
            $rows = self::rows($data, $key);
            $total = $data['meta']['total'] ?? $initialTotal ?? 0;
            if (!is_int($total) || $total < 0 || (!$rows && $page > 1)) {
                break;
            }
            // Counts are live. A higher total on a later page alone does not imply a next page.
            $initialTotal ??= $total;
            $received += count($rows);
            foreach ($rows as $row) {
                // Inserts can shift a resource across a page boundary. Keep its latest representation.
                $id = $row['id'] ?? null;
                if (is_int($id) || (is_string($id) && $id !== '')) {
                    $items['id:' . $id] = $row;
                } else {
                    $items[] = $row;
                }
            }
            // Reconstruct the next request here. Never send the token to a links.pages URL.
            if (empty($data['links']['pages']['next']) && $received >= min($initialTotal, $total)) {
                return array_values($items);
            }
            if (!$rows) {
                break;
            }
        }
        throw new RuntimeException('DigitalOcean 分页异常或超过 100 页，无法完整读取资源');
    }

    private function metrics(array $params): array
    {
        $metric = self::choice($params['metric'] ?? 'cpu', self::METRICS, 'metric');
        $end = time();
        $query = [
            'host_id' => self::number($params['id'] ?? null),
            'start' => $end - 3600 * self::number($params['hours'] ?? 24, 'hours', 1, 168),
            'end' => $end,
        ];
        if ($metric === 'bandwidth') {
            $query['direction'] = self::choice($params['direction'] ?? 'inbound', ['inbound', 'outbound'], 'direction');
            $query['interface'] = self::choice($params['interface'] ?? 'public', ['public', 'private'], 'interface');
        }
        return $this->http->request('GET', 'monitoring/metrics/droplet/' . $metric, [], $query);
    }

    public function mutate(string $action, array $params): array
    {
        $id = $params['id'] ?? null;
        $name = $params['name'] ?? null;
        $instance = $params['instance_id'] ?? null;
        $region = $params['region'] ?? null;

        return match ($action) {
            'create' => $this->create($params),
            'boot', 'shutdown', 'reboot', 'power_cycle', 'power_off', 'password_reset', 'enable_ipv6',
            'enable_backups', 'change_backup_policy', 'disable_backups', 'snapshot', 'restore', 'rename', 'resize', 'rebuild'
                => $this->dropletAction($action, $params),
            'delete' => $this->http->request('DELETE', 'droplets/' . self::number($id)),
            'delete_snapshot' => $this->http->request('DELETE', 'snapshots/' . self::snapshotId($id)),
            'create_volume' => $this->write('volumes', 'volume', self::volume($params)),
            'attach_volume', 'detach_volume', 'resize_volume' => $this->write(
                'volumes/' . self::uuid($id) . '/actions', 'action', self::volumeAction($action, $params)),
            'snapshot_volume' => $this->write('volumes/' . self::uuid($id) . '/snapshots', 'snapshot', [
                'name' => self::text($name, 'name'),
            ]),
            'delete_volume' => $this->http->request('DELETE', 'volumes/' . self::uuid($id)),
            'create_key' => $this->write('account/keys', 'ssh_key', [
                'name' => self::text($name, 'name'),
                'public_key' => self::publicKey($params['public_key'] ?? null),
            ]),
            'delete_key' => $this->http->request('DELETE', 'account/keys/' . self::number($id)),
            'create_vpc' => $this->write('vpcs', 'vpc', self::vpc($params)),
            'delete_vpc' => $this->http->request('DELETE', 'vpcs/' . self::uuid($id)),
            'create_ip' => $this->write('reserved_ips', 'reserved_ip', $instance !== null && $instance !== ''
                ? ['droplet_id' => self::number($instance, 'instance_id')]
                : ['region' => self::slug($region, 'region')]),
            'assign_ip', 'unassign_ip' => $this->write('reserved_ips/' . self::ip($id) . '/actions', 'action',
                $action === 'assign_ip' ? ['type' => 'assign', 'droplet_id' => self::number($instance, 'instance_id')]
                    : ['type' => 'unassign']),
            'delete_ip' => $this->http->request('DELETE', 'reserved_ips/' . self::ip($id)),
            'create_domain' => $this->write('domains', 'domain', ['name' => self::domain($name)]
                + (self::has($params, 'ip_address') ? ['ip_address' => self::ip($params['ip_address'])] : [])),
            'delete_domain' => $this->http->request('DELETE', 'domains/' . self::domain($id)),
            'create_record', 'update_record', 'delete_record' => $this->record($action, $params),
            'create_firewall' => $this->write('firewalls', 'firewall', self::firewall($params, false)),
            'update_firewall' => $this->write('firewalls/' . self::uuid($id), 'firewall', self::firewall($params, true), 'PUT'),
            'attach_firewall', 'detach_firewall' => $this->http->request($action === 'attach_firewall' ? 'POST' : 'DELETE',
                'firewalls/' . self::uuid($id) . '/droplets', ['droplet_ids' => [self::number($instance, 'instance_id')]]),
            'delete_firewall' => $this->http->request('DELETE', 'firewalls/' . self::uuid($id)),
            'create_project' => $this->write('projects', 'project', self::project($params)),
            'assign_project' => $this->write('projects/' . self::uuid($id) . '/resources', 'resources', [
                'resources' => ['do:droplet:' . self::number($instance, 'instance_id')],
            ]),
            'delete_project' => $this->http->request('DELETE', 'projects/' . self::uuid($id)),
            'create_tag' => $this->write('tags', 'tag', ['name' => self::tag($name)]),
            'attach_tag', 'detach_tag' => $this->http->request($action === 'attach_tag' ? 'POST' : 'DELETE',
                'tags/' . rawurlencode(self::tag($name)) . '/resources', [
                    'resources' => [['resource_id' => (string) self::number($instance, 'instance_id'), 'resource_type' => 'droplet']],
                ]),
            'delete_tag' => $this->http->request('DELETE', 'tags/' . rawurlencode(self::tag($id))),
            default => throw new InvalidArgumentException('不支持的 DigitalOcean 操作'),
        };
    }

    private function write(string $path, string $key, array $body, string $method = 'POST'): array
    {
        return self::extract($this->http->request($method, $path, $body), $key);
    }

    private function create(array $params): array
    {
        $body = [
            'region' => self::slug($params['region'] ?? null, 'region'),
            'size' => self::slug($params['size'] ?? null, 'size'),
            'image' => self::image($params['image'] ?? null),
        ];
        if (isset($params['names'])) {
            $names = self::values($params['names'], 'names', 10);
            if (!$names || isset($params['name'])) {
                throw new InvalidArgumentException('请提交一个实例名称或最多十个批量名称');
            }
            $body['names'] = array_map(fn ($value) => self::hostname($value), $names);
            if (count(array_unique($body['names'])) !== count($names)) {
                throw new InvalidArgumentException('批量名称不能重复');
            }
        } else {
            $body['name'] = self::hostname($params['name'] ?? null);
        }
        foreach (['ipv6', 'backups', 'monitoring', 'public_networking', 'with_droplet_agent'] as $key) {
            if (isset($params[$key])) {
                $body[$key] = self::flag($params[$key], $key);
            }
        }
        if (!empty($body['ipv6']) && !($body['public_networking'] ?? true)) {
            throw new InvalidArgumentException('仅启用私网时无法分配 IPv6');
        }
        if (isset($params['backup_policy'])) {
            if (empty($body['backups'])) {
                throw new InvalidArgumentException('设置备份策略前请启用备份');
            }
            $body['backup_policy'] = self::backupPolicy($params['backup_policy']);
        }
        if (self::has($params, 'vpc_uuid')) {
            $body['vpc_uuid'] = self::uuid($params['vpc_uuid']);
        }
        if (self::has($params, 'user_data')) {
            $script = $params['user_data'];
            if (!is_string($script) || strlen($script) > 65536 || str_contains($script, "\0")) {
                throw new InvalidArgumentException('初始化脚本须为 64 KiB 以内的纯文本');
            }
            $body['user_data'] = $script;
        }
        foreach (['ssh_keys', 'tags', 'volumes'] as $key) {
            foreach (self::values($params[$key] ?? [], $key) as $value) {
                $body[$key][] = match ($key) {
                    'ssh_keys' => self::keyId($value),
                    'tags' => self::tag($value),
                    'volumes' => self::uuid($value),
                };
            }
        }
        if (isset($body['names'], $body['volumes'])) {
            throw new InvalidArgumentException('同一个云硬盘无法同时挂载到多台实例');
        }
        return $this->write('droplets', isset($body['names']) ? 'droplets' : 'droplet', $body);
    }

    private function dropletAction(string $action, array $params): array
    {
        $id = self::number($params['id'] ?? null);
        $body = ['type' => $action === 'boot' ? 'power_on' : $action];
        $body += match ($action) {
            'rename' => ['name' => self::hostname($params['name'] ?? null)],
            'resize' => ['size' => self::slug($params['size'] ?? null, 'size'), 'disk' => self::flag($params['disk'] ?? false, 'disk')],
            'snapshot' => ['name' => self::text($params['name'] ?? null, 'name')],
            'restore' => ['image' => self::number($params['image'] ?? null, 'image')],
            'rebuild' => ['image' => self::image($params['image'] ?? null)],
            'change_backup_policy' => ['backup_policy' => self::backupPolicy($params['backup_policy'] ?? null)],
            'enable_backups' => isset($params['backup_policy']) ? ['backup_policy' => self::backupPolicy($params['backup_policy'])] : [],
            default => [],
        };
        return $this->write("droplets/{$id}/actions", 'action', $body);
    }

    private static function backupPolicy(mixed $value): array
    {
        $plan = self::choice($value['plan'] ?? null, ['daily', 'weekly'], 'plan');
        $hour = self::number($value['hour'] ?? null, 'hour', 0, 20);
        if ($hour % 4 !== 0) {
            throw new InvalidArgumentException('备份窗口须从 UTC 0、4、8、12、16 或 20 时开始');
        }
        $policy = ['plan' => $plan, 'hour' => $hour];
        if ($plan === 'weekly') {
            $policy['weekday'] = self::choice($value['weekday'] ?? null, ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'], 'weekday');
        }
        return $policy;
    }

    private static function volume(array $params): array
    {
        $body = [
            'name' => self::text($params['name'] ?? null, 'name', 64, '/^[a-z][a-z0-9-]*$/D'),
            'region' => self::slug($params['region'] ?? null, 'region'),
            'size_gigabytes' => self::number($params['size_gigabytes'] ?? null, 'size_gigabytes', 1, 16384),
        ];
        if (self::has($params, 'filesystem_type')) {
            $body['filesystem_type'] = self::choice($params['filesystem_type'], ['ext4', 'xfs'], 'filesystem_type');
        }
        return $body + self::description($params);
    }

    private static function volumeAction(string $action, array $params): array
    {
        if ($action === 'resize_volume') {
            return [
                'type' => 'resize',
                'size_gigabytes' => self::number($params['size_gigabytes'] ?? null, 'size_gigabytes', 1, 16384),
                'region' => self::slug($params['region'] ?? null, 'region'),
            ];
        }
        $body = [
            'type' => $action === 'attach_volume' ? 'attach' : 'detach',
            'droplet_id' => self::number($params['instance_id'] ?? null, 'instance_id'),
        ];
        if (self::has($params, 'region')) {
            $body['region'] = self::slug($params['region'], 'region');
        }
        return $body;
    }

    private static function project(array $params): array
    {
        $body = [
            'name' => self::text($params['name'] ?? null, 'name', 175),
            'purpose' => self::text($params['purpose'] ?? null, 'purpose'),
        ];
        if (self::has($params, 'environment')) {
            $body['environment'] = self::choice($params['environment'], ['Development', 'Staging', 'Production'], 'environment');
        }
        return $body + self::description($params);
    }

    private static function description(array $params): array
    {
        return self::has($params, 'description') ? ['description' => self::text($params['description'], 'description')] : [];
    }

    private static function vpc(array $params): array
    {
        $body = [
            'name' => self::text($params['name'] ?? null, 'name', 255, '/^[a-zA-Z0-9.-]+$/D'),
            'region' => self::slug($params['region'] ?? null, 'region'),
        ];
        if (self::has($params, 'ip_range')) {
            $range = self::text($params['ip_range'], 'ip_range', 18);
            [$ip, $bits] = array_pad(explode('/', $range, 2), 2, null);
            $mask = self::number($bits, 'ip_range', 16, 28);
            if (!preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', self::ip($ip))
                || (ip2long($ip) & ((1 << (32 - $mask)) - 1))) {
                throw new InvalidArgumentException('VPC 须使用私有 IPv4 网段（/16 至 /28）');
            }
            $body['ip_range'] = $range;
        }
        return $body + self::description($params);
    }

    private function record(string $action, array $params): array
    {
        $path = 'domains/' . self::domain($params['domain_id'] ?? null) . '/records';
        if ($action !== 'create_record') {
            $path .= '/' . self::number($params['id'] ?? null);
        }
        if ($action === 'delete_record') {
            return $this->http->request('DELETE', $path);
        }
        $type = self::choice($params['type'] ?? null, ['A', 'AAAA', 'CNAME', 'NS', 'MX', 'SRV', 'TXT', 'CAA'], 'type');
        $data = $params['data'] ?? null;
        $body = [
            'type' => $type,
            'name' => self::text($params['name'] ?? null, 'name', 255, '/^[a-zA-Z0-9_@*.-]+$/D'),
            'data' => match ($type) {
                'A' => self::ip($data),
                'AAAA' => self::ip($data, true),
                default => self::text($data, 'data', 65535),
            },
        ];
        if (self::has($params, 'ttl')) {
            $body['ttl'] = self::number($params['ttl'], 'TTL（至少 30 秒）', 30, 2147483647);
        }
        if ($type === 'MX' || $type === 'SRV') {
            $body['priority'] = self::number($params['priority'] ?? null, 'priority', 0, 65535);
        }
        if ($type === 'SRV') {
            $body['port'] = self::number($params['port'] ?? null, 'port', 0, 65535);
            $body['weight'] = self::number($params['weight'] ?? null, 'weight', 0, 65535);
        }
        if ($type === 'CAA') {
            $body['flags'] = self::number($params['flags'] ?? null, 'flags', 0, 255);
            $body['tag'] = self::choice($params['tag'] ?? null, ['issue', 'issuewild', 'iodef'], 'tag');
        }
        return $this->write($path, 'domain_record', $body, $action === 'create_record' ? 'POST' : 'PUT');
    }

    private static function firewall(array $params, bool $replace): array
    {
        // PUT replaces the entire firewall. Require explicit assignments even when clearing them.
        if ($replace) {
            foreach (['inbound_rules', 'outbound_rules', 'droplet_ids', 'tags'] as $key) {
                if (!isset($params[$key])) {
                    throw new InvalidArgumentException('更新防火墙时需要完整的规则、实例与标签列表');
                }
            }
        }
        $body = [
            'name' => self::text($params['name'] ?? null, '防火墙名称（至少 2 个字符）', 255, '/^[a-zA-Z0-9][a-zA-Z0-9.-]+$/D'),
            'droplet_ids' => array_map(fn ($v) => self::number($v), self::values($params['droplet_ids'] ?? [], 'droplet_ids', 10)),
            'tags' => array_map(fn ($v) => self::tag($v), self::values($params['tags'] ?? [], 'tags', 5)),
        ];
        foreach (['inbound_rules' => 'sources', 'outbound_rules' => 'destinations'] as $field => $direction) {
            $body[$field] = [];
            foreach (self::values($params[$field] ?? [], $field) as $rule) {
                $protocol = self::choice($rule['protocol'] ?? null, ['tcp', 'udp', 'icmp'], 'protocol');
                $ports = $rule['ports'] ?? ($protocol === 'icmp' ? '0' : null);
                if ($ports === 'all') {
                    $ports = '0';
                }
                if (is_int($ports)) {
                    $ports = (string) $ports;
                }
                if (!is_string($ports) || !preg_match('/^(0|[1-9]\d{0,4})(?:-([1-9]\d{0,4}))?$/D', $ports, $parts)
                    || ($protocol === 'icmp' && $ports !== '0') || (int) $parts[1] > 65535
                    || (isset($parts[2]) && (!$parts[1] || $parts[1] > $parts[2] || (int) $parts[2] > 65535))) {
                    throw new InvalidArgumentException('端口须为 1 至 65535、连续范围或 0（全部）');
                }
                $entry = ['protocol' => $protocol, 'ports' => $ports, $direction => self::targets($rule[$direction] ?? null)];
                if (isset($rule['action'])) {
                    $entry['action'] = self::choice($rule['action'], ['allow', 'deny'], 'action');
                }
                $body[$field][] = $entry;
            }
        }
        $count = count($body['inbound_rules']) + count($body['outbound_rules']);
        if ($count < 1 || $count > 50) {
            throw new InvalidArgumentException('防火墙入站与出站合计需要 1 至 50 条规则');
        }
        return $body;
    }

    private static function targets(mixed $targets): array
    {
        $result = [];
        foreach (['addresses', 'droplet_ids', 'tags', 'load_balancer_uids', 'kubernetes_ids'] as $key) {
            foreach (self::values($targets[$key] ?? [], $key) as $value) {
                $result[$key][] = match ($key) {
                    'addresses' => self::address($value),
                    'droplet_ids' => self::number($value),
                    'tags' => self::tag($value),
                    default => self::uuid($value),
                };
            }
        }
        if (!$result) {
            throw new InvalidArgumentException('防火墙规则缺少来源或目标');
        }
        return $result;
    }

    private static function address(mixed $value): string
    {
        $address = self::text($value, 'address', 64);
        [$ip, $mask] = array_pad(explode('/', $address, 2), 2, null);
        $v6 = str_contains($ip, ':');
        self::ip($ip, $v6);
        if ($mask !== null) {
            self::number($mask, 'CIDR', 0, $v6 ? 128 : 32);
        }
        return $address;
    }

    private static function ip(mixed $value, bool $v6 = false): string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_IP, $v6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4)) {
            throw new InvalidArgumentException($v6 ? '请输入有效 IPv6 地址' : '请输入有效 IPv4 地址');
        }
        return $value;
    }

    private static function domain(mixed $value): string
    {
        if (!is_string($value) || !str_contains($value, '.') || str_ends_with($value, '.')
            || !filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new InvalidArgumentException('请输入有效域名，国际化域名请使用 Punycode');
        }
        return strtolower($value);
    }

    private static function publicKey(mixed $value): string
    {
        $key = self::text($value, 'public_key', 16384);
        if (!preg_match('/^(ssh-rsa|ssh-ed25519|ecdsa-sha2-nistp(?:256|384|521)) +([a-zA-Z0-9+\/]+={0,2})(?: +[^\r\n]*)?$/D', $key, $match)
            || !str_starts_with((string) base64_decode($match[2], true), pack('N', strlen($match[1])) . $match[1])) {
            throw new InvalidArgumentException('请输入单行 OpenSSH 公钥');
        }
        return $key;
    }

    private static function keyId(mixed $value): int|string
    {
        if (is_string($value) && preg_match('/^(?:[a-f0-9]{2}:){15}[a-f0-9]{2}$/iD', $value)) {
            return $value;
        }
        return self::number($value, 'SSH key ID');
    }

    private static function image(mixed $image): int|string
    {
        if (is_int($image) || (is_string($image) && ctype_digit($image))) {
            return self::number($image, 'image');
        }
        return self::slug($image, 'image');
    }

    private static function snapshotId(mixed $value): int|string
    {
        return is_string($value) && !ctype_digit($value) ? self::uuid($value) : self::number($value);
    }

    private static function uuid(mixed $value): string
    {
        return self::text($value, 'UUID', 36, self::UUID);
    }

    private static function tag(mixed $value): string
    {
        return self::text($value, 'tag', 255, self::TAG);
    }

    private static function hostname(mixed $value): string
    {
        return self::text($value, '实例名称', 255, self::HOST);
    }

    private static function slug(mixed $value, string $key): string
    {
        return self::text($value, $key, 255, self::SLUG);
    }

    private static function has(array $params, string $key): bool
    {
        return isset($params[$key]) && $params[$key] !== '';
    }

    private static function text(mixed $value, string $key, int $max = 255, ?string $pattern = null): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value) > $max || preg_match('/[\x00-\x1f]/', $value)
            || ($pattern !== null && !preg_match($pattern, $value))) {
            throw new InvalidArgumentException("请检查 {$key} 格式与长度");
        }
        return $value;
    }

    private static function values(mixed $value, string $key, int $limit = 100): array
    {
        if (!is_array($value) || count($value) > $limit || array_values($value) !== $value) {
            throw new InvalidArgumentException("{$key} 需要最多 {$limit} 个值的列表");
        }
        return $value;
    }

    private static function number(mixed $value, string $key = 'ID', int $min = 1, int $max = PHP_INT_MAX): int
    {
        if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException("请检查 {$key} 是否为范围内的整数");
        }
        return (int) $value;
    }

    private static function choice(mixed $value, array $allowed, string $key): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("不支持的 {$key} 选项");
        }
        return $value;
    }

    private static function flag(mixed $value, string $key): bool
    {
        return match ($value) {
            true, 'true', 1, '1' => true,
            false, 'false', 0, '0' => false,
            default => throw new InvalidArgumentException("请检查 {$key} 开关值"),
        };
    }
}

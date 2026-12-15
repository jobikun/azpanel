<?php
declare(strict_types=1);

namespace app\service;

use InvalidArgumentException;
use RuntimeException;

/** Akamai Cloud / Linode API v4. No URL, HTTP verb or raw request body comes from a form. */
final class LinodeApi implements CloudProvider
{
    private const LISTS = [
        'instances' => 'linode/instances',
        'regions' => 'regions',
        'availability' => 'regions/availability',
        'plans' => 'linode/types',
        'images' => 'images',
        'keys' => 'profile/sshkeys',
        'billing' => 'account/invoices',
        'volumes' => 'volumes',
        'vpcs' => 'vpcs',
        'firewalls' => 'networking/firewalls',
        'domains' => 'domains',
        'ips' => 'networking/ips',
    ];

    public function __construct(private CloudHttp $http)
    {
    }

    public function profile(): array
    {
        $profile = $this->http->request('GET', 'profile');
        if (!is_string($profile['username'] ?? null) || trim($profile['username']) === '' ||
            !is_string($profile['email'] ?? null) || trim($profile['email']) === '') {
            throw new RuntimeException('Linode 未返回有效的账户资料');
        }
        return ['username' => $profile['username'], 'email' => $profile['email']];
    }

    public function query(string $resource, array $params = []): array
    {
        if (isset(self::LISTS[$resource])) {
            return $this->pages(self::LISTS[$resource]);
        }

        return match ($resource) {
            'databases' => $this->inventory('databases/instances', ['engine', 'version', 'type'], 'cluster_size'),
            'clusters' => $this->inventory('lke/clusters', ['k8s_version', 'tier']),
            'balancers' => $this->inventory('nodebalancers', ['type', 'backend_connectivity'], 'client_conn_throttle'),
            'account' => array_intersect_key($this->http->request('GET', 'account'), array_flip([
                'balance', 'balance_uninvoiced', 'active_since', 'billing_source', 'email', 'capabilities',
            ])),
            'events' => $this->pages('account/events', true),
            'interface_settings' => $this->interfaceSettings(),
            'transfer' => $this->http->request('GET', 'account/transfer'),
            'invoice_items' => $this->pages('account/invoices/' . self::id($params) . '/items'),
            'snapshots' => array_values(array_filter($this->pages('images'), static fn ($image) => ($image['is_public'] ?? null) === false)),
            'instance' => $this->http->request('GET', self::instance($params)),
            'metrics' => $this->http->request('GET', self::instance($params) . '/stats'),
            'instance_ips' => $this->http->request('GET', self::instance($params) . '/ips'),
            'instance_transfer' => $this->http->request('GET', self::instance($params) . '/transfer'),
            'interfaces' => $this->interfaces($params),
            'backups' => $this->http->request('GET', self::instance($params) . '/backups'),
            'disks', 'configs' => $this->pages(self::instance($params) . '/' . $resource),
            'subnets' => $this->pages('vpcs/' . self::id($params) . '/subnets'),
            'records' => $this->pages(self::records($params)),
            'firewall_devices' => $this->pages('networking/firewalls/' . self::id($params) . '/devices'),
            'firewall_rules' => $this->http->request('GET', 'networking/firewalls/' . self::id($params) . '/rules'),
            default => throw new InvalidArgumentException('不支持的 Linode 查询'),
        };
    }

    private function interfaces(array $params): array
    {
        $instance = self::instance($params);
        // Configuration profile interfaces belong to individual configs, not to
        // /interfaces. Identical NICs can appear in several different profiles.
        if (($params['interface_generation'] ?? null) === 'legacy_config') {
            $rows = [];
            foreach ($this->pages($instance . '/configs') as $config) {
                $rows[] = [
                    'id' => $config['id'] ?? null,
                    'label' => $config['label'] ?? '',
                    'interfaces' => $config['interfaces'] ?? [],
                ];
            }
            return $rows;
        }
        return $this->http->request('GET', $instance . '/interfaces')['interfaces']
            ?? throw new RuntimeException('Linode 未返回网卡列表');
    }

    /** Only expose explicitly selected scalars. Raw records may contain connection details. */
    private function inventory(string $path, array $strings, ?string $number = null): array
    {
        $fields = array_merge(['region', 'status', 'created'], $strings);
        $rows = [];
        foreach ($this->pages($path) as $item) {
            if (!is_int($item['id'] ?? null) || $item['id'] <= 0) {
                throw new RuntimeException('Linode 托管资源缺少有效的 ID');
            }
            $row = ['id' => $item['id'], 'name' => is_string($item['label'] ?? null) ? $item['label'] : ''];
            foreach ($fields as $field) {
                $row[$field] = is_string($item[$field] ?? null) ? $item[$field] : '';
            }
            if ($number !== null) {
                $row[$number] = is_int($item[$number] ?? null) ? $item[$number] : null;
            }
            if ($path === 'lke/clusters') {
                $ha = $item['control_plane']['high_availability'] ?? null;
                $row['high_availability'] = is_bool($ha) ? $ha : null;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Only fetch the first 100 events. Never return an apparently complete partial inventory. */
    private function pages(string $path, bool $recent = false): array
    {
        $items = [];
        $initialTotal = null;
        $received = 0;
        $headers = $recent ? ['X-Filter' => '{"+order_by":"created","+order":"desc"}'] : [];
        for ($page = 1; $page <= 100; ++$page) {
            $data = $this->http->request('GET', $path, [], [
                'page' => $page, 'page_size' => $recent ? 100 : 500,
            ], $headers);
            $pages = $data['pages'] ?? 1;
            $total = $data['results'] ?? $initialTotal ?? 0;
            if (!is_array($data['data'] ?? null) || ($data['page'] ?? $page) !== $page || !is_int($pages) || $pages < 0
                || !is_int($total) || $total < 0) {
                throw new RuntimeException('Linode 返回的分页数据无效，请刷新重试');
            }
            // New instances created while paging can change results without changing pages.
            $initialTotal ??= $total;
            $received += count($data['data']);
            $index = 0;
            foreach ($data['data'] as $i => $item) {
                if ($i !== $index++ || !is_array($item)) {
                    throw new RuntimeException('Linode 返回的列表格式错误');
                }
                $id = $item['id'] ?? null;
                if (is_int($id) || (is_string($id) && $id !== '')) {
                    $items['id:' . $id] = $item;
                } else {
                    $items[] = $item;
                }
            }
            if (!$recent && $page >= $pages && min($initialTotal, $total) > $received) {
                throw new RuntimeException('Linode 返回的资源列表不完整，请刷新重试');
            }
            if ($recent || $page >= $pages) {
                return array_values($items);
            }
        }
        throw new RuntimeException('Linode 资源超过 100 页，请缩小查询范围');
    }

    public function mutate(string $action, array $params): array
    {
        // Keep the two sets of allowed operations independent. A query cannot invoke an action.
        [$method, $path, $body] = match ($action) {
            'create' => ['POST', 'linode/instances', $this->createInstance($params)],
            'boot', 'reboot', 'shutdown' => ['POST', self::instance($params) . '/' . $action, []],
            'rename' => ['PUT', self::instance($params), ['label' => self::label($params)]],
            'update_tags' => ['PUT', self::instance($params), ['tags' => self::tags($params)]],
            'resize' => ['POST', self::instance($params) . '/resize', [
                'type' => self::slug($params, 'type'),
                'allow_auto_disk_resize' => self::flag($params, 'allow_auto_disk_resize', false),
            ]],
            'rebuild' => ['POST', self::instance($params) . '/rebuild', self::deployment($params)],
            'clone' => ['POST', self::instance($params) . '/clone', self::plan($params)],
            'delete' => ['DELETE', self::instance($params), []],
            'reset_password' => self::passwordRequest($params),
            'allocate_ip' => ['POST', self::instance($params) . '/ips', [
                'type' => 'ipv4', 'public' => self::flag($params, 'public'),
            ]],
            'update_rdns' => self::rdnsRequest($params),
            'enable_backups' => ['POST', self::instance($params) . '/backups/enable', []],
            'disable_backups' => ['POST', self::instance($params) . '/backups/cancel', []],
            'change_backup_policy' => ['PUT', self::instance($params), ['backups' => ['schedule' => self::schedule($params)]]],
            'snapshot' => ['POST', self::instance($params) . '/backups', ['label' => self::text($params, 'label', 255)]],
            'restore' => self::restoreRequest($params),
            'create_image' => ['POST', 'images', [
                'disk_id' => self::id($params, 'disk_id'), 'label' => self::text($params, 'label', 255),
            ]],
            'delete_image' => ['DELETE', 'images/' . self::privateImage($params), []],
            'create_volume' => ['POST', 'volumes', [
                'label' => self::volumeLabel($params), 'size' => self::number($params, 'size', 10, 10240),
                'region' => self::slug($params, 'region'),
            ]],
            'attach_volume' => ['POST', 'volumes/' . self::id($params) . '/attach', ['linode_id' => self::id($params, 'instance_id')]],
            'detach_volume' => ['POST', 'volumes/' . self::id($params) . '/detach', []],
            'resize_volume' => ['POST', 'volumes/' . self::id($params) . '/resize', ['size' => self::number($params, 'size', 10, 10240)]],
            'clone_volume' => ['POST', 'volumes/' . self::id($params) . '/clone', ['label' => self::volumeLabel($params)]],
            'delete_volume' => ['DELETE', 'volumes/' . self::id($params), []],
            'create_key' => ['POST', 'profile/sshkeys', [
                'label' => self::text($params, 'label', 64), 'ssh_key' => self::sshKey($params['ssh_key'] ?? null),
            ]],
            'delete_key' => ['DELETE', 'profile/sshkeys/' . self::id($params), []],
            'create_domain' => ['POST', 'domains', self::domain($params)],
            'delete_domain' => ['DELETE', 'domains/' . self::id($params), []],
            'create_record' => ['POST', self::records($params), self::record($params, true)],
            'update_record' => ['PUT', self::records($params) . '/' . self::id($params), self::record($params, false)],
            'delete_record' => ['DELETE', self::records($params) . '/' . self::id($params), []],
            'create_vpc' => ['POST', 'vpcs', [
                'label' => self::vpcLabel($params), 'region' => self::slug($params, 'region'),
                'description' => self::text($params, 'description', 255, true),
            ]],
            'delete_vpc' => ['DELETE', 'vpcs/' . self::id($params), []],
            'create_subnet' => ['POST', 'vpcs/' . self::id($params) . '/subnets', [
                'label' => self::vpcLabel($params), 'ipv4' => self::subnet($params),
            ]],
            'delete_subnet' => ['DELETE', 'vpcs/' . self::id($params) . '/subnets/' . self::id($params, 'subnet_id'), []],
            'create_firewall' => ['POST', 'networking/firewalls', self::firewall($params)],
            'update_firewall_rules' => ['PUT', 'networking/firewalls/' . self::id($params) . '/rules', self::rules($params)],
            'enable_firewall', 'disable_firewall' => ['PUT', 'networking/firewalls/' . self::id($params), [
                'status' => $action === 'enable_firewall' ? 'enabled' : 'disabled',
            ]],
            'attach_firewall' => ['POST', 'networking/firewalls/' . self::id($params) . '/devices', self::device($params)],
            'detach_firewall' => ['DELETE', 'networking/firewalls/' . self::id($params) . '/devices/' . self::id($params, 'device_id'), []],
            'delete_firewall' => ['DELETE', 'networking/firewalls/' . self::id($params), []],
            default => throw new InvalidArgumentException('不支持的 Linode 操作'),
        };
        return $this->http->request($method, $path, $body);
    }

    private static function id(array $params, string $key = 'id'): int
    {
        return self::number($params, $key, 1, PHP_INT_MAX);
    }

    private static function number(array $params, string $key, int $minimum, int $maximum): int
    {
        $value = $params[$key] ?? null;
        if ((!is_int($value) && !is_string($value)) ||
            filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => $maximum]]) === false) {
            throw new InvalidArgumentException("Linode 参数 {$key} 必须为范围内的整数");
        }
        return (int) $value;
    }

    private static function flag(array $params, string $key, ?bool $default = null): bool
    {
        return match ($params[$key] ?? $default) {
            true, 'true', 1, '1' => true,
            false, 'false', 0, '0' => false,
            default => throw new InvalidArgumentException("Linode 参数 {$key} 需要明确选择是或否"),
        };
    }

    private static function text(array $params, string $key, int $max, bool $optional = false): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || (!$optional && trim($value) === '') || mb_strlen($value) > $max || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new InvalidArgumentException("请检查 Linode 参数 {$key} 的格式或长度");
        }
        return trim($value);
    }

    private static function slug(array $params, string $key): string
    {
        $value = self::text($params, $key, 100);
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $value)) {
            throw new InvalidArgumentException('请检查数据中心和实例规格');
        }
        return $value;
    }

    private static function instance(array $params): string
    {
        return 'linode/instances/' . self::id($params);
    }

    private static function label(array $params, int $limit = 64, bool $allowNumericStart = false): string
    {
        $label = self::text($params, 'label', $limit);
        if ((!$allowNumericStart && ctype_digit($label[0])) ||
            !preg_match('/^[a-zA-Z0-9]((?!--|__|\.\.)[a-zA-Z0-9_.-])+[a-zA-Z0-9]$/D', $label)) {
            $start = $allowNumericStart ? '字母或数字' : '字母';
            throw new InvalidArgumentException("名称须至少 3 个字符，以{$start}开头、字母或数字结尾，可含不重复相邻的 - _ .");
        }
        return $label;
    }

    private static function plan(array $params): array
    {
        return [
            'label' => self::label($params),
            'type' => self::slug($params, 'type'),
            'region' => self::slug($params, 'region'),
        ];
    }

    private static function tags(array $params): array
    {
        $tags = $params['tags'] ?? null;
        if (!is_array($tags)) {
            throw new InvalidArgumentException('请提供标签列表');
        }
        return array_values(array_unique(array_map(static fn ($tag) => self::text(['tag' => $tag], 'tag', 50), $tags)));
    }

    private static function password(array $params): string
    {
        $password = $params['root_pass'] ?? '';
        if (!is_string($password) || mb_strlen($password) < 7 || mb_strlen($password) > 128 || preg_match('/[\x00\r\n]/', $password)) {
            throw new InvalidArgumentException('Root 密码需为 7 至 128 个字符且不含换行');
        }
        return $password;
    }

    private static function sshKey(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/^(ssh-(?:ed25519|rsa|dss)|ecdsa-sha2-nistp(?:256|384|521)|sk-(?:ssh-ed25519|ecdsa-sha2-nistp256)(?:@openssh\.com)?) +([a-zA-Z0-9+\/=]+)(?: +[^\r\n\x00]*)?$/D', $key, $parts)
            || !str_starts_with((string) base64_decode($parts[2], true), pack('N', strlen($parts[1])) . $parts[1])) {
            throw new InvalidArgumentException('SSH 公钥格式不正确，请粘贴单行 OpenSSH 公钥');
        }
        return $key;
    }

    private static function deployment(array $params): array
    {
        $image = self::text($params, 'image', 160);
        if (!preg_match('~^(linode|private)/[a-zA-Z0-9][a-zA-Z0-9._-]*$~D', $image)) {
            throw new InvalidArgumentException('请从镜像列表选择系统镜像');
        }

        $body = ['image' => $image, 'booted' => self::flag($params, 'booted', true)];
        if (($params['root_pass'] ?? '') !== '') {
            $body['root_pass'] = self::password($params);
        }
        $keys = $params['authorized_keys'] ?? [];
        if (!is_array($keys)) {
            throw new InvalidArgumentException('请提供 SSH 公钥列表');
        }
        if ($keys !== []) {
            $body['authorized_keys'] = array_map([self::class, 'sshKey'], array_values($keys));
        } elseif (!isset($body['root_pass'])) {
            throw new InvalidArgumentException('请填写 Root 密码或选择 SSH 公钥');
        }

        $userData = $params['user_data'] ?? '';
        if ($userData !== '') {
            if (!is_string($userData) || strlen(base64_encode($userData)) > 65535) {
                throw new InvalidArgumentException('cloud-init 内容编码后不能超过 65535 字节');
            }
            $body['metadata'] = ['user_data' => base64_encode($userData)];
        }
        return $body;
    }

    private function interfaceSettings(): array
    {
        $settings = $this->http->request('GET', 'account/settings');
        $policy = $settings['interfaces_for_new_linodes'] ?? null;
        $default = match ($policy) {
            'legacy_config_only', 'legacy_config_default_but_linode_allowed' => 'legacy_config',
            'linode_only', 'linode_default_but_legacy_config_allowed' => 'linode',
            default => throw new RuntimeException('无法确定 Linode 账户的网卡类型，请手动选择防火墙关联方式'),
        };
        return ['default' => $default, 'legacy_config' => $policy !== 'linode_only', 'linode' => $policy !== 'legacy_config_only'];
    }

    private function createInstance(array $params): array
    {
        $body = self::plan($params) + self::deployment($params);
        $body['backups_enabled'] = self::flag($params, 'backups_enabled', false);
        if (($params['tags'] ?? []) !== []) {
            $body['tags'] = self::tags($params);
        }
        $privateIp = self::flag($params, 'private_ip', false);
        $hasSubnet = ($params['subnet_id'] ?? '') !== '';
        $firewall = ($params['firewall_id'] ?? '') !== '' ? ['firewall_id' => self::id($params, 'firewall_id')] : [];
        // A top-level firewall_id only applies to legacy configurations. The
        // account default can instead be Linode interfaces, even without VPC.
        $mode = $params['interface_generation'] ?? '';
        if ($mode === '') {
            if ($privateIp) {
                $mode = 'legacy_config';
            } elseif ($hasSubnet) {
                $mode = 'linode';
            } elseif ($firewall) {
                // Resolve the policy before the sole create request. Never retry an ambiguous POST.
                $mode = $this->interfaceSettings()['default'];
            }
        }
        if ($mode === 'linode') {
            if ($privateIp) {
                throw new InvalidArgumentException('新版 Linode 网卡请使用 VPC 子网，不能同时选择传统私有 IP');
            }
            $body['interface_generation'] = 'linode';
            $body['interfaces'] = [['public' => new \stdClass()] + $firewall];
            if ($hasSubnet) {
                $body['interfaces'][] = ['vpc' => ['subnet_id' => self::id($params, 'subnet_id')]];
            }
        } else {
            if (!in_array($mode, ['', 'legacy_config'], true) || $hasSubnet) {
                throw new InvalidArgumentException('请检查网卡类型与 VPC 子网选择');
            }
            if ($mode !== '') {
                $body['interface_generation'] = $mode;
            }
            if ($privateIp) {
                $body['private_ip'] = true;
            }
            $body += $firewall;
        }
        return $body;
    }

    private static function passwordRequest(array $params): array
    {
        $path = self::instance($params);
        $password = self::password($params);
        if (($params['disk_id'] ?? '') !== '') {
            return ['POST', $path . '/disks/' . self::id($params, 'disk_id') . '/password', ['password' => $password]];
        }
        return ['POST', $path . '/password', ['root_pass' => $password]];
    }

    private static function schedule(array $params): array
    {
        $day = $params['day'] ?? null;
        $hour = self::number($params, 'hour', 0, 22);
        if ($hour % 2 || !in_array($day, ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], true)) {
            throw new InvalidArgumentException('请选择每周保留日以及两小时的 UTC 备份窗口');
        }
        return ['day' => $day, 'window' => 'W' . $hour];
    }

    private static function restoreRequest(array $params): array
    {
        if (!self::flag($params, 'overwrite', false)) {
            throw new InvalidArgumentException('恢复操作将覆盖本机磁盘和配置，请先确认');
        }
        $path = self::instance($params) . '/backups/' . self::id($params, 'backup_id') . '/restore';
        return ['POST', $path, ['linode_id' => self::id($params), 'overwrite' => true]];
    }

    private static function privateImage(array $params): string
    {
        $image = self::text($params, 'id', 100);
        if (!preg_match('~^private/[1-9][0-9]*$~D', $image)) {
            throw new InvalidArgumentException('仅支持删除本账户的私有镜像');
        }
        return $image;
    }

    private static function volumeLabel(array $params): string
    {
        $label = self::text($params, 'label', 32);
        if (!preg_match('/^[a-zA-Z]((?!--|__)[a-zA-Z0-9_-])+$/D', $label)) {
            throw new InvalidArgumentException('请检查数据卷名称，需以字母开头，可含字母、数字、短横线和下划线');
        }
        return $label;
    }

    private static function rdnsRequest(array $params): array
    {
        $ip = self::text($params, 'id', 45);
        if (!filter_var($ip, FILTER_VALIDATE_IP) || !array_key_exists('rdns', $params)) {
            throw new InvalidArgumentException('请检查 IP 地址和反向解析记录');
        }
        $rdns = self::text($params, 'rdns', 253, true);
        if ($rdns !== '' && !filter_var($rdns, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new InvalidArgumentException('请检查反向解析主机名');
        }
        return ['PUT', 'networking/ips/' . rawurlencode($ip), ['rdns' => $rdns === '' ? null : $rdns]];
    }

    private static function domain(array $params): array
    {
        $domain = self::text($params, 'domain', 253);
        $email = self::text($params, 'soa_email', 254);
        if (!str_contains($domain, '.') || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('请检查域名和 SOA 管理员邮箱');
        }
        return ['domain' => $domain, 'type' => 'master', 'soa_email' => $email];
    }

    private static function records(array $params): string
    {
        return 'domains/' . self::id($params, 'domain_id') . '/records';
    }

    private static function record(array $params, bool $create): array
    {
        $type = strtoupper(self::text($params, 'type', 5));
        if (!in_array($type, ['A', 'AAAA', 'NS', 'MX', 'CNAME', 'TXT', 'SRV', 'PTR', 'CAA'], true)) {
            throw new InvalidArgumentException('不支持的 Linode DNS 记录类型');
        }
        $target = self::text($params, 'target', 65535);
        $name = self::text($params, 'name', 100, true);
        $name = $name === '@' ? '' : $name;
        if (($type === 'A' && !filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) ||
            ($type === 'AAAA' && !filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) ||
            ($type === 'CNAME' && $name === '')) {
            throw new InvalidArgumentException('DNS 记录类型与主机名或记录值不匹配');
        }
        $record = [
            'name' => $name,
            'target' => $type === 'TXT' ? $params['target'] : $target,
        ];
        if (($params['ttl_sec'] ?? '') !== '') {
            $record['ttl_sec'] = self::number($params, 'ttl_sec', 0, 2419200);
        } elseif ($create) {
            $record['ttl_sec'] = 300;
        }
        // Linode does not allow changing a record's type in place.
        if ($create) {
            $record['type'] = $type;
        }
        if (in_array($type, ['MX', 'SRV'], true) && ($params['priority'] ?? '') !== '') {
            $record['priority'] = self::number($params, 'priority', 0, 255);
        }
        if ($type === 'SRV') {
            unset($record['name']);
            $record['service'] = self::text($params, 'service', 100);
            $record['protocol'] = self::text($params, 'protocol', 32);
            $record['port'] = self::number($params, 'port', 0, 65535);
            $record['weight'] = self::number($params, 'weight', 0, 65535);
        } elseif ($type === 'CAA') {
            if (!in_array($params['tag'] ?? null, ['issue', 'issuewild', 'iodef'], true)) {
                throw new InvalidArgumentException('请选择有效的 CAA 标签');
            }
            $record['tag'] = $params['tag'];
        }
        return $record;
    }

    private static function vpcLabel(array $params): string
    {
        $label = self::text($params, 'label', 64);
        if (!preg_match('/^((?!--)[a-zA-Z0-9-])+$/D', $label)) {
            throw new InvalidArgumentException('VPC 或子网名称只允许字母、数字和不连续的短横线');
        }
        return $label;
    }

    private static function subnet(array $params): string
    {
        $cidr = self::text($params, 'ipv4', 18);
        [$ip, $bits] = array_pad(explode('/', $cidr, 2), 2, '');
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !ctype_digit($bits)) {
            throw new InvalidArgumentException('请填写完整的 IPv4 子网地址和前缀长度');
        }
        $prefix = self::number(['prefix' => $bits], 'prefix', 1, 29);
        $address = ip2long($ip);
        // Only canonical RFC1918 blocks, excluding Linode's reserved 192.168.128.0/17.
        $private = (str_starts_with($ip, '10.') && $prefix >= 8)
            || (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip) && $prefix >= 12)
            || (str_starts_with($ip, '192.168.') && $prefix >= 17 && $address < ip2long('192.168.128.0'));
        if ($address === false || !$private || ($address & ((1 << (32 - $prefix)) - 1)) !== 0) {
            throw new InvalidArgumentException('请填写有效的私有 IPv4 子网地址，例如 10.0.1.0/24');
        }
        return $cidr;
    }

    private static function device(array $params): array
    {
        if (($params['interface_id'] ?? '') !== '') {
            if (($params['instance_id'] ?? '') !== '') {
                throw new InvalidArgumentException('实例与网卡只能选择一个');
            }
            return ['type' => 'linode_interface', 'id' => self::id($params, 'interface_id')];
        }
        return ['type' => 'linode', 'id' => self::id($params, 'instance_id')];
    }

    private static function firewall(array $params): array
    {
        $body = ['label' => self::label($params, 32, true), 'rules' => self::rules($params)];
        if (($params['instance_id'] ?? '') !== '' || ($params['interface_id'] ?? '') !== '') {
            $device = self::device($params);
            $body['devices'] = [$device['type'] . 's' => [$device['id']]];
        }
        return $body;
    }

    private static function rules(array $params): array
    {
        $rules = $params['rules'] ?? null;
        if (!is_array($rules)) {
            throw new InvalidArgumentException('需要完整的 Linode 防火墙规则');
        }
        // PUT replaces both directions. An omitted list must never implicitly clear the old rules.
        $result = [];
        $count = 0;
        foreach (['inbound', 'outbound'] as $direction) {
            $policy = $direction . '_policy';
            $list = $rules[$direction] ?? null;
            if (!in_array($rules[$policy] ?? null, ['ACCEPT', 'DROP'], true) ||
                !is_array($list) || array_values($list) !== $list) {
                throw new InvalidArgumentException('请明确指定入站和出站策略及各自的规则列表');
            }
            $count += count($list);
            if ($count > 25) {
                throw new InvalidArgumentException('防火墙入站与出站合计最多 25 条规则');
            }
            $result[$policy] = $rules[$policy];
            $result[$direction] = [];
            foreach ($list as $rule) {
                if (!is_array($rule)) {
                    throw new InvalidArgumentException('防火墙规则格式不正确');
                }
                $result[$direction][] = self::rule($rule);
            }
        }
        return $result;
    }

    private static function rule(array $rule): array
    {
        if (isset($rule['ruleset']) && count($rule) === 1) {
            return ['ruleset' => self::id($rule, 'ruleset')];
        }
        $protocol = self::text($rule, 'protocol', 10);
        if (array_diff(array_keys($rule), ['action', 'protocol', 'label', 'description', 'ports', 'addresses'])
            || !in_array($rule['action'] ?? null, ['ACCEPT', 'DROP'], true)
            || (!in_array($protocol, ['TCP', 'UDP', 'ICMP', 'IPENCAP', 'ALL'], true)
                && (!ctype_digit($protocol) || (int) $protocol > 255))) {
            throw new InvalidArgumentException('请检查防火墙规则字段、动作和协议');
        }
        $ports = $rule['ports'] ?? '';
        if ($ports !== '') {
            if (!is_string($ports) || !in_array($protocol, ['TCP', 'UDP', '6', '17', '132'], true)) {
                throw new InvalidArgumentException('此协议不支持指定端口或端口格式无效');
            }
            foreach (explode(',', $ports) as $range) {
                if (!preg_match('/^([1-9]\d{0,4})(?:-([1-9]\d{0,4}))?$/D', trim($range), $match) ||
                    (int) $match[1] > 65535 || (isset($match[2]) && ($match[2] <= $match[1] || $match[2] > 65535))) {
                    throw new InvalidArgumentException('请检查端口及端口范围，例如 22,80,8000-8080');
                }
            }
        } else {
            unset($rule['ports']);
        }
        $addresses = $rule['addresses'] ?? null;
        if (!is_array($addresses) || !$addresses || array_diff(array_keys($addresses), ['ipv4', 'ipv6'])) {
            throw new InvalidArgumentException('请指定规则的 IPv4 或 IPv6 地址范围');
        }
        $count = 0;
        foreach ($addresses as $family => $blocks) {
            if (!is_array($blocks) || !$blocks || array_values($blocks) !== $blocks) {
                throw new InvalidArgumentException('地址列表格式错误');
            }
            $count += count($blocks);
            if ($count > 255) {
                throw new InvalidArgumentException('每条规则的 IPv4 和 IPv6 地址合计最多 255 个');
            }
            foreach ($blocks as $block) {
                if (!is_string($block)) {
                    throw new InvalidArgumentException('规则中的地址无效');
                }
                if (preg_match('/^pl::[\w:<>-]+$/D', $block)) {
                    continue;
                }
                [$ip, $mask] = array_pad(explode('/', $block, 2), 2, '');
                if (!filter_var($ip, FILTER_VALIDATE_IP, $family === 'ipv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6)
                    || !ctype_digit($mask) || (int) $mask > ($family === 'ipv4' ? 32 : 128)) {
                    throw new InvalidArgumentException('规则中的 CIDR 地址无效');
                }
            }
        }
        foreach (['label' => 32, 'description' => 100] as $field => $max) {
            if (isset($rule[$field])) {
                $rule[$field] = self::text($rule, $field, $max, true);
                if ($rule[$field] === '') {
                    unset($rule[$field]);
                } elseif ($field === 'label' && mb_strlen($rule[$field]) < 3) {
                    throw new InvalidArgumentException('规则名称须为 3 至 32 个字符');
                }
            }
        }
        return $rule;
    }
}

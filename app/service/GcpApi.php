<?php

namespace app\service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use RuntimeException;

class GcpApi
{
    private const BASE_URL = 'https://compute.googleapis.com/compute/v1/projects/';
    private ClientInterface $http;
    private array $credentials;
    private ?object $cache;
    private string $cacheKey;
    private string $token = '';

    public function __construct(array $credentials, ?string $proxy = null, ?ClientInterface $http = null, ?object $cache = null)
    {
        $this->credentials = $credentials;
        $this->cache = $cache;
        $this->cacheKey = 'gcp_token_' . hash('sha256', json_encode($credentials) . ($proxy ?? ''));
        $this->http = $http ?? new Client([
            'timeout' => 30,
            'connect_timeout' => 10,
            'proxy' => $proxy ?? '',
        ]);
    }

    private function send(string $method, string $url, array $options, bool $oauth = false): array
    {
        $options['http_errors'] = false;
        $options['allow_redirects'] = false;
        try {
            $response = $this->http->request($method, $url, $options);
        } catch (\Throwable $e) {
            // Guzzle exceptions can include request bodies or proxy credentials.
            throw new RuntimeException('GCP 请求连接失败或超时，请检查账户代理和网络；若已提交变更，请先刷新实例确认结果');
        }
        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true, 512, JSON_BIGINT_AS_STRING);
        if ($status < 200 || $status >= 300) {
            if ($oauth) {
                throw new RuntimeException('GCP 认证失败（HTTP ' . $status . '），请检查服务账号密钥是否有效及服务器时间', $status);
            }
            $message = is_array($data) && is_string($data['error']['message'] ?? null)
                ? $data['error']['message'] : '请求失败';
            throw new RuntimeException('GCP API（HTTP ' . $status . '）：' . $message, $status);
        }
        if (!is_array($data)) {
            throw new RuntimeException('GCP 返回了无效的 JSON 响应');
        }
        return $data;
    }

    private function accessToken(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        $cached = $this->cache === null ? null : $this->cache->get($this->cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $this->token = $cached;
        }
        $data = $this->send('POST', GcpCredentials::TOKEN_URL, [
            'form_params' => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => GcpCredentials::assertion($this->credentials, time()),
            ],
        ], true);
        if (!is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            throw new RuntimeException('GCP 认证响应缺少 access_token');
        }
        $ttl = min(3600, (int) ($data['expires_in'] ?? 0)) - 60;
        if ($this->cache !== null && $ttl > 0) {
            $this->cache->set($this->cacheKey, $data['access_token'], $ttl);
        }
        return $this->token = $data['access_token'];
    }

    private function request(string $method, string $path = '', ?array $body = null, array $query = []): array
    {
        $url = self::BASE_URL . rawurlencode($this->credentials['project_id']) . ($path === '' ? '' : '/' . $path);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $options = ['headers' => ['Authorization' => 'Bearer ' . $this->accessToken(), 'Accept' => 'application/json'], 'query' => $query];
            if ($body !== null) {
                $options['json'] = $body === [] ? new \stdClass() : $body;
            }
            try {
                return $this->send($method, $url, $options);
            } catch (RuntimeException $e) {
                if ($e->getCode() !== 401 || $attempt > 0) {
                    throw $e;
                }
                $this->token = '';
                if ($this->cache !== null) {
                    $this->cache->delete($this->cacheKey);
                }
            }
        }
        throw new RuntimeException('GCP 认证失败');
    }

    private function pages(string $path, array $query = []): \Generator
    {
        $seen = [];
        do {
            $data = $this->request('GET', $path, null, $query + ['maxResults' => 500]);
            yield $data;
            $next = (string) ($data['nextPageToken'] ?? '');
            if ($next !== '' && isset($seen[$next])) {
                throw new RuntimeException('GCP 分页标记重复，请重新查询');
            }
            $seen[$next] = true;
            $query['pageToken'] = $next;
        } while ($next !== '');
    }

    private function listItems(string $path): array
    {
        $items = [];
        foreach ($this->pages($path) as $page) {
            $items = array_merge($items, $page['items'] ?? []);
        }
        return $items;
    }

    public function project(): array
    {
        $data = $this->request('GET');
        return ['name' => $data['name'] ?? $this->credentials['project_id'], 'quotas' => $data['quotas'] ?? []];
    }

    public function zones(): array
    {
        return array_values(array_filter($this->listItems('zones'), fn ($zone) => ($zone['status'] ?? '') === 'UP'));
    }

    public function zoneOptions(string $zone): array
    {
        $zone = GcpInstanceConfig::zone($zone);
        $region = GcpInstanceConfig::region($zone);
        $machines = $this->listItems('zones/' . $zone . '/machineTypes');
        // These x86 families support the persistent disks offered by this form.
        $machines = array_values(array_filter($machines, fn ($machine) => preg_match('/^(e2|n1|n2|n2d|t2d|c2|c2d)-/', $machine['name'] ?? '') && empty($machine['deprecated'])));
        usort($machines, fn ($a, $b) => strnatcmp($a['name'], $b['name']));
        $subnets = array_values(array_filter($this->listItems('regions/' . $region . '/subnetworks'), fn ($subnet) => ($subnet['purpose'] ?? 'PRIVATE') === 'PRIVATE'));
        return ['machines' => $machines, 'subnetworks' => $subnets];
    }

    public function regionQuota(string $zone): array
    {
        $data = $this->request('GET', 'regions/' . GcpInstanceConfig::region($zone));
        return ['name' => $data['name'], 'quotas' => $data['quotas'] ?? []];
    }

    public function instances(): array
    {
        $instances = [];
        $warnings = [];
        foreach ($this->pages('aggregated/instances', ['returnPartialSuccess' => 'true']) as $page) {
            foreach ($page['items'] ?? [] as $scope => $group) {
                if (isset($group['warning']) && ($group['warning']['code'] ?? '') !== 'NO_RESULTS_ON_PAGE') {
                    $warnings[] = $scope . ': ' . ($group['warning']['message'] ?? $group['warning']['code']);
                }
                foreach ($group['instances'] ?? [] as $instance) {
                    $instances[] = self::summarizeInstance($instance);
                }
            }
            if (isset($page['warning']) && ($page['warning']['code'] ?? '') !== 'NO_RESULTS_ON_PAGE') {
                $warnings[] = $page['warning']['message'] ?? $page['warning']['code'];
            }
            foreach ($page['unreachables'] ?? [] as $scope) {
                $warnings[] = '区域无法读取：' . $scope;
            }
        }
        return ['instances' => $instances, 'warnings' => array_values(array_unique($warnings))];
    }

    public static function summarizeInstance(array $instance): array
    {
        $interfaces = [];
        foreach ($instance['networkInterfaces'] ?? [] as $nic) {
            $interfaces[] = [
                'name' => $nic['name'],
                'internal_ip' => $nic['networkIP'] ?? '',
                'external_ip' => $nic['accessConfigs'][0]['natIP'] ?? '',
                'ipv6' => $nic['ipv6AccessConfigs'][0]['externalIpv6'] ?? $nic['ipv6Address'] ?? '',
            ];
        }
        return [
            'id' => (string) ($instance['id'] ?? ''),
            'name' => $instance['name'],
            'zone' => basename($instance['zone']),
            'machine_type' => basename($instance['machineType']),
            'status' => $instance['status'] ?? '',
            'description' => $instance['description'] ?? '',
            'interfaces' => $interfaces,
            'deletion_protection' => $instance['deletionProtection'] ?? false,
        ];
    }

    private function instancePath(string $zone, string $name): string
    {
        return 'zones/' . GcpInstanceConfig::zone($zone) . '/instances/' . GcpInstanceConfig::name($name, '实例名称');
    }

    public function createInstance(array $input): array
    {
        $body = GcpInstanceConfig::build($this->credentials['project_id'], $input);
        return $this->request('POST', 'zones/' . GcpInstanceConfig::zone($input['zone']) . '/instances', $body, ['requestId' => self::requestId()]);
    }

    public function createQuickInstance(array $personalise): array
    {
        $body = GcpInstanceConfig::buildQuick($this->credentials['project_id'], $personalise);
        $zone = GcpInstanceConfig::quickPreset()['zone'];
        $operation = $this->request('POST', 'zones/' . $zone . '/instances', $body, ['requestId' => self::requestId()]);
        return ['operation' => $operation, 'instance' => ['name' => $body['name'], 'zone' => $zone, 'username' => 'root']];
    }

    public function action(string $zone, string $name, string $action): array
    {
        if (!in_array($action, ['start', 'stop', 'reset', 'delete'], true)) {
            throw new \InvalidArgumentException('不支持的实例操作');
        }
        $path = $this->instancePath($zone, $name);
        return $action === 'delete'
            ? $this->request('DELETE', $path, null, ['requestId' => self::requestId()])
            : $this->request('POST', $path . '/' . $action, [], ['requestId' => self::requestId()]);
    }

    public function operation(string $zone, string $name): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,256}$/D', $name)) {
            throw new \InvalidArgumentException('任务名称格式不正确');
        }
        $data = $this->request('GET', 'zones/' . GcpInstanceConfig::zone($zone) . '/operations/' . $name);
        self::checkOperation($data);
        return ['name' => $data['name'], 'status' => $data['status']];
    }

    public static function checkOperation(array $operation): void
    {
        if (!empty($operation['error']) || !empty($operation['httpErrorStatusCode'])) {
            $messages = array_map(fn ($error) => ($error['code'] ?? 'ERROR') . ': ' . ($error['message'] ?? ''), $operation['error']['errors'] ?? []);
            throw new RuntimeException('GCP 操作失败：' . ($messages ? implode('; ', $messages) : ($operation['httpErrorMessage'] ?? '未知错误')));
        }
    }

    public function addIpv4(string $zone, string $name, string $nicName, string $tier = 'PREMIUM'): array
    {
        $path = $this->instancePath($zone, $name);
        $nic = $this->networkInterface($this->request('GET', $path), $nicName);
        if (!empty($nic['accessConfigs'])) {
            throw new RuntimeException('该网卡已有公网 IPv4，请刷新列表；更换地址请使用更换 IPv4');
        }
        if (!in_array($tier, ['PREMIUM', 'STANDARD'], true)) {
            throw new \InvalidArgumentException('网络层级不正确');
        }
        return $this->request('POST', $path . '/addAccessConfig', ['name' => 'External NAT', 'type' => 'ONE_TO_ONE_NAT', 'networkTier' => $tier], ['networkInterface' => $nicName, 'requestId' => self::requestId()]);
    }

    public function changeIpv4(string $zone, string $name, string $nicName): array
    {
        $path = $this->instancePath($zone, $name);
        $nic = $this->networkInterface($this->request('GET', $path), $nicName);
        $config = $nic['accessConfigs'][0] ?? null;
        if ($config === null) {
            return $this->addIpv4($zone, $name, $nicName);
        }
        // Never attach the new address until removal has actually completed.
        try {
            $operation = $this->request('POST', $path . '/deleteAccessConfig', [], [
                'accessConfig' => $config['name'], 'networkInterface' => $nicName, 'requestId' => self::requestId(),
            ]);
            $deadline = microtime(true) + 8;
            do {
                self::checkOperation($operation);
                if (($operation['status'] ?? '') === 'DONE') {
                    return $this->addIpv4($zone, $name, $nicName, $config['networkTier'] ?? 'PREMIUM');
                }
                usleep(500000);
                $operation = $this->operation($zone, $operation['name']);
            } while (microtime(true) < $deadline);
        } catch (\Throwable $e) {
            throw new RuntimeException('更换 IPv4 未完成，原地址可能已解绑。请刷新列表；若无公网地址，使用「分配 IPv4」恢复。' . $e->getMessage());
        }
        throw new RuntimeException('公网 IPv4 解绑仍在处理中，请稍后刷新列表并使用「分配 IPv4」完成。任务：' . $operation['name']);
    }

    private function networkInterface(array $instance, string $name): array
    {
        foreach ($instance['networkInterfaces'] ?? [] as $nic) {
            if ($nic['name'] === $name) {
                return $nic;
            }
        }
        throw new \InvalidArgumentException('实例网卡不存在');
    }

    private static function requestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}

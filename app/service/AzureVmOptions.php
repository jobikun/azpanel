<?php
declare(strict_types=1);

namespace app\service;

use InvalidArgumentException;

/** Parse creation options before provisioning chargeable resources. */
final class AzureVmOptions
{
    private array $disk = [];
    private array $tags = [];
    private bool $diagnostics;
    private array $rules = [];

    public function __construct(array $input, bool $windows)
    {
        $tier = self::choice($input, 'vm_disk_type', ['auto', 'Standard_LRS', 'StandardSSD_LRS', 'Premium_LRS']);
        if ($tier !== 'auto') {
            $this->disk['managedDisk'] = ['storageAccountType' => $tier];
        }
        $cache = self::choice($input, 'vm_cache', ['auto', 'None', 'ReadOnly', 'ReadWrite']);
        if ($cache !== 'auto') {
            $this->disk['caching'] = $cache;
        }
        $this->diagnostics = self::choice($input, 'vm_diagnostics', ['0', '1']) === '1';
        $this->tags = self::tags($input['vm_tags'] ?? '');
        $mode = self::choice($input, 'vm_inbound', ['admin', 'web', 'closed', 'https', 'custom']);
        if ($mode === 'closed') {
            return;
        }

        $source = $input['vm_source'] ?? '';
        if (!is_string($source)) {
            throw new InvalidArgumentException('管理来源应为单个 IPv4 或 CIDR');
        }
        $source = trim($source);
        if ($source === '') {
            throw new InvalidArgumentException('请填写管理来源 IPv4 或网段，或者选择不允许公网入站');
        }
        if ($source !== '*') {
            [$ip, $prefix] = array_pad(explode('/', $source, 2), 2, '32');
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || !preg_match('/^(?:[1-9]|[12][0-9]|3[0-2])$/D', $prefix)
                || (ip2long($ip) & (0xffffffff >> (int) $prefix)) !== 0) {
                throw new InvalidArgumentException('请填写 IPv4 地址或对齐的 CIDR，例如 192.0.2.0/24');
            }
            $source = "$ip/$prefix";
        }
        $admin = $windows ? '3389' : '22';
        $this->rules[] = self::allow('management', $admin, $source, 100);
        $ports = match ($mode) {
            'web' => ['80', '443'],
            'https' => ['443'],
            'custom' => self::ports($input['vm_ports'] ?? '', $admin),
            default => [],
        };
        foreach ($ports as $index => $port) {
            $this->rules[] = self::allow('tcp-' . $port, $port, '*', 110 + $index);
        }
    }

    private static function choice(array $input, string $field, array $values): string
    {
        $value = array_key_exists($field, $input) ? $input[$field] : $values[0];
        if (!in_array($value, $values, true)) {
            throw new InvalidArgumentException('配置项无效，请重新选择 ' . $field);
        }
        return $value;
    }

    private static function tags($raw): array
    {
        if (!is_string($raw)) {
            throw new InvalidArgumentException('标签格式无效');
        }
        $tags = [];
        $seen = [];
        foreach (preg_split('/\R/u', trim($raw)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$name, $value] = array_pad(array_map('trim', explode('=', $line, 2)), 2, null);
            $key = mb_strtolower($name);
            if ($name === '' || $value === null || preg_match('~[<>%&\\\\?/\x00-\x1f]~u', $name)
                || mb_strlen($name) > 512 || mb_strlen($value) > 256) {
                throw new InvalidArgumentException('请每行填写一个 名称=值，标签名称最多 512 个字符，值最多 256 个字符');
            }
            if (isset($seen[$key]) || count($tags) >= 50) {
                throw new InvalidArgumentException('标签名不能重复，最多添加 50 个标签');
            }
            $seen[$key] = true;
            $tags[$name] = $value;
        }
        return $tags;
    }

    private static function ports($raw, string $admin): array
    {
        if (!is_string($raw)) {
            throw new InvalidArgumentException('端口格式错误');
        }
        $ports = array_map('trim', explode(',', $raw));
        foreach ($ports as $port) {
            if (!preg_match('/^[1-9]\d{0,4}$/D', $port) || (int) $port > 65535 || $port === $admin) {
                throw new InvalidArgumentException("请填写 1–65535 的 TCP 端口，不要重复开放管理端口 $admin");
            }
        }
        if (count($ports) > 20 || count(array_unique($ports)) !== count($ports)) {
            throw new InvalidArgumentException('最多填写 20 个不同的 TCP 端口');
        }
        return $ports;
    }

    private static function allow(string $name, string $port, string $source, int $priority): array
    {
        return ['name' => $name, 'properties' => [
            'protocol' => 'Tcp', 'access' => 'Allow', 'direction' => 'Inbound',
            'priority' => $priority, 'sourceAddressPrefix' => $source,
            'destinationAddressPrefix' => '*', 'sourcePortRange' => '*', 'destinationPortRange' => $port,
        ]];
    }

    public function rules(): array
    {
        return $this->rules;
    }

    public function matchesSecurityGroup(array $existing): bool
    {
        $rules = $existing['properties']['securityRules'] ?? null;
        if (!is_array($rules) || count($rules) !== count($this->rules)) {
            return false;
        }
        $indexed = array_column($rules, 'properties', 'name');
        foreach ($this->rules as $rule) {
            $actual = $indexed[$rule['name']] ?? [];
            foreach ($rule['properties'] as $key => $value) {
                if (($actual[$key] ?? null) !== $value) {
                    return false;
                }
            }
        }
        return true;
    }

    public function checkSku(array $sku): void
    {
        $capabilities = array_column($sku['capabilities'] ?? [], 'value', 'name');
        if (strcasecmp($capabilities['CpuArchitectureType'] ?? '', 'Arm64') === 0) {
            throw new InvalidArgumentException('当前镜像需要 x64 规格');
        }
        if (($this->disk['managedDisk']['storageAccountType'] ?? '') === 'Premium_LRS'
            && strcasecmp($capabilities['PremiumIO'] ?? '', 'true') !== 0) {
            throw new InvalidArgumentException('当前规格不支持高级 SSD，请更换磁盘类型或实例规格');
        }
    }

    public function apply(array $vm): array
    {
        if ($this->tags) {
            $vm['tags'] = (object) $this->tags;
        }
        $vm['properties']['storageProfile']['osDisk'] += $this->disk;
        if ($this->diagnostics) {
            $vm['properties']['diagnosticsProfile'] = ['bootDiagnostics' => ['enabled' => true]];
        }
        return $vm;
    }
}

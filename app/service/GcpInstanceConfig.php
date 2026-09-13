<?php

namespace app\service;

use InvalidArgumentException;

class GcpInstanceConfig
{
    public static function images(): array
    {
        return [
            'debian-12' => ['label' => 'Debian 12 (x86_64)', 'project' => 'debian-cloud', 'family' => 'debian-12'],
            'ubuntu-2404' => ['label' => 'Ubuntu 24.04 LTS (x86_64)', 'project' => 'ubuntu-os-cloud', 'family' => 'ubuntu-2404-lts-amd64'],
            'ubuntu-2204' => ['label' => 'Ubuntu 22.04 LTS (x86_64)', 'project' => 'ubuntu-os-cloud', 'family' => 'ubuntu-2204-lts'],
        ];
    }

    public static function name(string $value, string $label = '资源名称'): string
    {
        if (!preg_match('/^[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $value)) {
            throw new InvalidArgumentException($label . '须为 1–63 位小写字母、数字或连字符，以字母开头且不能以连字符结尾');
        }
        return $value;
    }

    public static function zone(string $zone): string
    {
        if (!preg_match('/^[a-z]+-[a-z]+[0-9]+-[a-z]$/D', $zone)) {
            throw new InvalidArgumentException('可用区格式不正确');
        }
        return $zone;
    }

    public static function region(string $zone): string
    {
        return substr(self::zone($zone), 0, -2);
    }

    public static function build(string $project, array $input): array
    {
        return self::buildWithMetadata($project, $input, self::sshMetadata($input));
    }

    public static function quickPreset(): array
    {
        return [
            'zone' => 'asia-east1-b',
            'machine_type' => 'e2-micro',
            'image' => 'debian-12',
            'disk_size' => '20',
            'disk_type' => 'pd-balanced',
            'subnetwork' => 'default',
            'public_ipv4' => '1',
            'username' => 'root',
        ];
    }

    public static function buildQuick(string $project, array $personalise): array
    {
        $password = $personalise['vm_default_credentials'] ?? '';
        if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72
            || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password)
            || !preg_match('/[0-9]/', $password) || preg_match('/[\x00-\x1f\x7f]/', $password)) {
            throw new InvalidArgumentException('请先在「个人资料 → 个性化设置」设置默认登录密码：12–72 位，包含大小写字母及数字，不能包含换行或控制字符');
        }
        // Only a salted Linux-compatible hash enters instance metadata, never the plaintext password.
        $hash = crypt($password, '$6$rounds=100000$' . substr(bin2hex(random_bytes(12)), 0, 16) . '$');
        if (!str_starts_with($hash, '$6$rounds=100000$') || strlen($hash) < 80) {
            throw new \RuntimeException('服务器 PHP 不支持 SHA-512 crypt 密码散列，无法一键创建');
        }
        $input = self::quickPreset() + [
            'name' => 'gcp-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)),
            'description' => 'azpanel 一键创建 · root 密码登录',
            'startup_script' => self::passwordStartupScript($hash),
        ];
        return self::buildWithMetadata($project, $input, [
            ['key' => 'block-project-ssh-keys', 'value' => 'true'],
            ['key' => 'enable-oslogin', 'value' => 'FALSE'],
        ]);
    }

    private static function passwordStartupScript(string $hash): string
    {
        $script = <<<'BASH'
#!/bin/bash
set -euo pipefail
umask 077
install -d -m 700 /var/lib/azpanel
exec 9>/var/lib/azpanel/password-init.lock
flock 9
# A later reboot must not reset a password changed by the owner.
if [ -f /var/lib/azpanel/password-initialized ]; then
    exit 0
fi
printf '%s\n' 'root:__PASSWORD_HASH__' | chpasswd -e
install -d -m 755 /etc/ssh/sshd_config.d /run/sshd
cat > /etc/ssh/sshd_config.d/00-azpanel-password.conf <<'SSHCONF'
PermitRootLogin yes
PasswordAuthentication yes
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AuthenticationMethods any
UsePAM yes
SSHCONF
# OpenSSH uses the first value it reads. Preserve the image config and include ours first.
config_tmp=$(mktemp /etc/ssh/sshd_config.azpanel.XXXXXX)
trap 'rm -f "$config_tmp"' EXIT
printf '%s\n' 'Include /etc/ssh/sshd_config.d/00-azpanel-password.conf' > "$config_tmp"
sed '\|^Include /etc/ssh/sshd_config.d/00-azpanel-password.conf$|d' /etc/ssh/sshd_config >> "$config_tmp"
install -m 600 "$config_tmp" /etc/ssh/sshd_config
/usr/sbin/sshd -t
systemctl restart ssh.service
touch /var/lib/azpanel/password-initialized
echo 'azpanel: password login initialization completed'
BASH;
        return str_replace('__PASSWORD_HASH__', $hash, $script) . "\n";
    }

    private static function sshMetadata(array $input): array
    {
        $username = trim((string) ($input['username'] ?? ''));
        if (!preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $username) || $username === 'root') {
            throw new InvalidArgumentException('SSH 用户名须为 Linux 普通用户名，不能使用 root');
        }
        $sshKey = trim((string) ($input['ssh_key'] ?? ''));
        if (strlen($sshKey) > 16384 || !preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) ([A-Za-z0-9+\/=]+)(?: [^\r\n]*)?$/D', $sshKey, $parts)) {
            throw new InvalidArgumentException('请粘贴一行 OpenSSH 公钥（不是私钥）');
        }
        $keyData = base64_decode($parts[2], true);
        if ($keyData === false || strlen($keyData) < 4) {
            throw new InvalidArgumentException('SSH 公钥内容无效');
        }
        $keyLength = unpack('Nlength', substr($keyData, 0, 4))['length'];
        if (substr($keyData, 4, $keyLength) !== $parts[1] || strlen($keyData) <= 4 + $keyLength) {
            throw new InvalidArgumentException('SSH 公钥内容与类型不符');
        }
        return [
            ['key' => 'ssh-keys', 'value' => $username . ':' . $sshKey],
            ['key' => 'block-project-ssh-keys', 'value' => 'true'],
            ['key' => 'enable-oslogin', 'value' => 'FALSE'],
        ];
    }

    private static function buildWithMetadata(string $project, array $input, array $metadata): array
    {
        $zone = self::zone((string) ($input['zone'] ?? ''));
        $name = self::name(trim((string) ($input['name'] ?? '')), '实例名称');
        $machine = self::name((string) ($input['machine_type'] ?? ''), '机型');
        $subnet = self::name((string) ($input['subnetwork'] ?? ''), '子网名称');
        $images = self::images();
        $image = $images[$input['image'] ?? ''] ?? null;
        if ($image === null) {
            throw new InvalidArgumentException('请选择支持的系统镜像');
        }
        $size = filter_var($input['disk_size'] ?? '', FILTER_VALIDATE_INT);
        if ($size === false || $size < 10 || $size > 65536) {
            throw new InvalidArgumentException('系统盘大小须为 10–65536 GB 的整数');
        }
        $diskType = $input['disk_type'] ?? '';
        if (!in_array($diskType, ['pd-standard', 'pd-balanced', 'pd-ssd'], true)) {
            throw new InvalidArgumentException('不支持的磁盘类型');
        }
        $description = trim((string) ($input['description'] ?? ''));
        $script = (string) ($input['startup_script'] ?? '');
        if (strlen($description) > 2048 || strlen($script) > 65536) {
            throw new InvalidArgumentException('备注不能超过 2048 字节，启动脚本不能超过 64 KB');
        }
        $tags = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($input['tags'] ?? ''))))));
        if (count($tags) > 64) {
            throw new InvalidArgumentException('网络标记不能超过 64 个');
        }
        foreach ($tags as $tag) {
            self::name($tag, '网络标记');
        }
        if ($script !== '') {
            $metadata[] = ['key' => 'startup-script', 'value' => $script];
        }
        $network = ['subnetwork' => 'projects/' . $project . '/regions/' . self::region($zone) . '/subnetworks/' . $subnet];
        if (filter_var($input['public_ipv4'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $network['accessConfigs'] = [['name' => 'External NAT', 'type' => 'ONE_TO_ONE_NAT', 'networkTier' => 'PREMIUM']];
        }
        return [
            'name' => $name,
            'description' => $description,
            'machineType' => 'zones/' . $zone . '/machineTypes/' . $machine,
            'disks' => [[
                'boot' => true,
                'autoDelete' => true,
                'type' => 'PERSISTENT',
                'initializeParams' => [
                    'diskSizeGb' => (string) $size,
                    'diskType' => 'zones/' . $zone . '/diskTypes/' . $diskType,
                    'sourceImage' => 'projects/' . $image['project'] . '/global/images/family/' . $image['family'],
                ],
            ]],
            'networkInterfaces' => [$network],
            'metadata' => ['items' => $metadata],
            'tags' => ['items' => $tags],
            'serviceAccounts' => [],
            'labels' => ['managed-by' => 'azpanel'],
        ];
    }
}

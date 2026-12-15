<?php
declare(strict_types=1);

namespace app\service;

use app\controller\AwsList;

/** Validate the entire batch before touching a VPC or launching the first instance. */
final class AwsLaunchOptions
{
    public static function build(array $input, string $defaultPassword = ''): array
    {
        $region = self::field($input, 'vm_location');
        $image = self::field($input, 'vm_image');
        $size = self::field($input, 'specified_size') ?: self::field($input, 'vm_size');
        if (!isset(AwsList::instanceRegion()[$region], AwsList::instanceImage()[$image])) {
            throw new AwsPanelException('请重新选择区域和镜像');
        }
        if (!preg_match('/^[a-z][a-z0-9-]{1,31}\.[a-z0-9-]{1,32}$/D', $size)) {
            throw new AwsPanelException('请填写有效的 EC2 规格，例如 t3.micro');
        }
        $ami = AwsList::instanceImage()[$image];
        $pattern = $ami[AwsList::isArmInstanceType($size) ? 'imageNameArm' : 'imageName'] ?? null;
        if (!$pattern) {
            throw new AwsPanelException('该镜像不支持 ARM 实例，请更换规格或镜像');
        }
        $windows = str_starts_with($image, 'Windows_');
        $names = array_map('trim', explode(',', self::field($input, 'vm_name')));
        $notes = self::field($input, 'vm_remark');
        $remarks = $notes === '' ? $names : array_map('trim', explode(',', $notes));
        if (count($names) > 10 || count($names) !== count(array_unique($names)) || count($names) !== count($remarks)) {
            throw new AwsPanelException('每次最多创建 10 台，名称不可重复，备注需留空或与名称一一对应');
        }
        $auth = self::field($input, 'auth_mode', 'key');
        $options = [
            'DisableApiTermination' => self::flag($input, 'termination_protection'),
            'Monitoring' => ['Enabled' => self::flag($input, 'detailed_monitoring')],
        ];
        if (self::flag($input, 'imdsv2')) {
            $options['MetadataOptions'] = ['HttpTokens' => 'required'];
        }
        $password = '';
        if ($auth === 'key') {
            $key = self::field($input, 'key_name');
            if (!preg_match('/^[\x20-\x7e]{1,255}$/D', $key)) {
                throw new AwsPanelException('请填写当前区域中已存在的 EC2 密钥对名称');
            }
            $options['KeyName'] = $key;
        } elseif (!$windows && in_array($auth, ['profile', 'password'], true)) {
            $password = $auth === 'profile' ? $defaultPassword : ($input['vm_passwd'] ?? '');
            if (!is_string($password) || strlen($password) < 12 || strlen($password) > 128 || preg_match('/[\x00\r\n]/', $password)) {
                throw new AwsPanelException('请使用长度为 12 至 128 字节且不含换行的密码');
            }
        } else {
            throw new AwsPanelException('登录方式无效，Windows 必须使用 RSA 密钥对');
        }
        $script = str_replace("\r\n", "\n", self::field($input, 'vm_script'));
        if ($windows && $script !== '') {
            throw new AwsPanelException('Windows 不支持 Bash 初始化脚本');
        }
        $instances = [];
        foreach ($names as $i => $name) {
            if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/D', $name)) {
                throw new AwsPanelException('名称需为 1 至 63 位字母、数字或短横线，首尾需为字母或数字');
            }
            if ($remarks[$i] === '' || mb_strlen($remarks[$i]) > 255) {
                throw new AwsPanelException('请检查备注，每项需为 1 至 255 字');
            }
            $instances[] = [
                'name' => $name, 'remark' => $remarks[$i],
                'userDataRaw' => $windows ? '' : self::script($name, $password, $script),
            ];
        }
        $ipv6 = self::flag($input, 'ipv6_network');
        return [
            'region' => $region, 'size' => $size, 'image' => $image,
            'imageName' => $pattern, 'imageOwner' => $ami['imageOwner'],
            'windows' => $windows, 'ipv6' => $ipv6, 'instances' => $instances,
            'options' => $options, 'ebs' => self::disk($input),
            'tags' => self::tags(self::field($input, 'tags')),
            'IpPermissions' => self::ingress($input, $windows, $ipv6),
        ];
    }

    private static function field(array $input, string $key, string $default = ''): string
    {
        $value = $input[$key] ?? $default;
        if (!is_string($value)) {
            throw new AwsPanelException('输入字段应为文本');
        }
        return trim($value);
    }

    private static function flag(array $input, string $key): bool
    {
        return match ($input[$key] ?? false) {
            true, 1, '1', 'true', 'on' => true,
            false, 0, '0', 'false' => false,
            default => throw new AwsPanelException('开关参数无效'),
        };
    }

    private static function number(mixed $value, int $min, int $max, string $label): int
    {
        if (!is_string($value) && !is_int($value) || !preg_match('/^[1-9]\d*$/D', (string) $value)
            || (int) $value < $min || (int) $value > $max) {
            throw new AwsPanelException("{$label}应为 {$min} 至 {$max} 的整数");
        }
        return (int) $value;
    }

    private static function disk(array $input): array
    {
        $size = self::number($input['vm_disk_size'] ?? null, 8, 65536, '系统盘容量（GiB）');
        $iops = self::number($input['iops'] ?? 3000, 3000, min(80000, 500 * $size), 'IOPS');
        $throughput = self::number($input['throughput'] ?? 125, 125, min(2000, intdiv($iops, 4)), '吞吐量（MiB/s）');
        $disk = [
            'VolumeType' => 'gp3', 'VolumeSize' => $size, 'Iops' => $iops,
            'Throughput' => $throughput, 'DeleteOnTermination' => !self::flag($input, 'keep_disk'),
        ];
        if (self::flag($input, 'encrypted')) {
            $disk['Encrypted'] = true;
        }
        return $disk;
    }

    private static function tags(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $tags = [];
        foreach (explode("\n", $text) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $entry = array_map('trim', explode('=', $line, 2));
            $key = $entry[0];
            if (count($entry) !== 2 || !preg_match('~^[\p{L}\p{N} _.:/+=@-]{1,128}$~uD', $key)
                || !preg_match('~^[\p{L}\p{N} _.:/+=@-]{0,256}$~uD', $entry[1])
                || $key === 'Name' || str_starts_with(strtolower($key), 'aws:')
                || isset($tags[$key]) || count($tags) >= 49) {
                throw new AwsPanelException('请每行填写一组 键=值，最多 49 组，键不可重复、使用 Name 或 aws: 前缀');
            }
            $tags[$key] = ['Key' => $key, 'Value' => $entry[1]];
        }
        return array_values($tags);
    }

    private static function ingress(array $input, bool $windows, bool $ipv6): array
    {
        $rules = [];
        $cidr = self::field($input, 'management_cidr');
        $parts = explode('/', $cidr);
        if (!filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || count($parts) > 2) {
            throw new AwsPanelException('请填写登录来源的 IPv4 地址或 IPv4 CIDR');
        }
        $mask = self::number($parts[1] ?? 32, 1, 32, '管理网段的前缀长度');
        // AWS normalizes host bits automatically. Require an explicit network address instead.
        if ((ip2long($parts[0]) & ((1 << (32 - $mask)) - 1)) !== 0) {
            throw new AwsPanelException('请填写网段起始地址，若只允许单个 IP 登录，请使用 /32');
        }
        $port = $windows ? 3389 : 22;
        $rules[] = [
            'IpProtocol' => 'tcp', 'FromPort' => $port, 'ToPort' => $port,
            'IpRanges' => [['CidrIp' => $parts[0] . '/' . $mask]],
        ];
        foreach (['allow_http' => 80, 'allow_https' => 443] as $flag => $port) {
            if (self::flag($input, $flag)) {
                $rule = [
                    'IpProtocol' => 'tcp', 'FromPort' => $port, 'ToPort' => $port,
                    'IpRanges' => [['CidrIp' => '0.0.0.0/0']],
                ];
                if ($ipv6) {
                    $rule['Ipv6Ranges'] = [['CidrIpv6' => '::/0']];
                }
                $rules[] = $rule;
            }
        }
        return $rules;
    }

    private static function script(string $name, string $password, string $custom): string
    {
        $script = "#!/bin/bash\nhostnamectl set-hostname " . $name . "\n";
        if ($password !== '') {
            // Never pass the cleartext password to EC2, a shell, or a task log.
            $hash = crypt($password, '$6$rounds=100000$' . bin2hex(random_bytes(8)) . '$');
            if (!str_starts_with($hash, '$6$')) {
                throw new AwsPanelException('服务器无法生成密码摘要，请改用密钥对');
            }
            $script .= "printf '%s\\n' 'root:{$hash}' | chpasswd -e\n";
            $script .= <<<'BASH'
install -d -m 755 /etc/ssh/sshd_config.d /run/sshd
printf '%s\n' 'PermitRootLogin yes' 'PasswordAuthentication yes' > /etc/ssh/sshd_config.d/00-azpanel.conf
if sshd -t; then
    if systemctl is-active --quiet ssh.socket; then
        systemctl daemon-reload && systemctl restart ssh.socket
        if systemctl is-active --quiet ssh.service; then
            systemctl reload ssh.service
        fi
    else
        systemctl reload sshd || systemctl reload ssh
    fi
fi

BASH;
        }
        $script .= $custom;
        if (strlen($script) > 16384) {
            throw new AwsPanelException('初始化脚本与登录配置合计不能超过 16 KiB');
        }
        return $script;
    }
}

<?php
declare(strict_types=1);

namespace app\service;

use InvalidArgumentException;
use RuntimeException;

/** Public proxy endpoints and HTTPS downloads supplied by panel users. */
final class PublicEndpoint
{
    private const MAX_BYTES = 2097152;

    private static function address(string $ip): string
    {
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE
            : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($ip, FILTER_VALIDATE_IP, $flags)) {
            throw new InvalidArgumentException('仅允许公网地址');
        }
        $binary = inet_pton($ip);
        $ip = inet_ntop($binary);
        // Also exclude platform-specific service addresses and transition ranges.
        if (strlen($binary) === 4) {
            if ($ip === '168.63.129.16' || preg_match(
                '/^(?:0\.|100\.(?:6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.|192\.0\.(?:0|2)\.|192\.88\.99\.|198\.(?:18|19)\.|198\.51\.100\.|203\.0\.113\.|22[4-9]\.|2[3-5]\d\.)/', $ip
            )) {
                throw new InvalidArgumentException('不支持该网络地址');
            }
        } elseif ((ord($binary[0]) & 0xe0) !== 0x20
            || preg_match('/^(?:2001:(?:[0-9a-f]{1,2}|1[0-9a-f]{2}|db8):|2002:|3fff:)/i', $ip)) {
            throw new InvalidArgumentException('不支持该 IPv6 地址');
        }
        return $ip;
    }

    /** Return a validated numeric destination so the transport never resolves the name again. */
    public static function resolve(string $host, ?callable $lookup = null): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']') && str_contains($host, ':')) {
            $host = substr($host, 1, -1);
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::address($host);
        }
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('/\.[a-z][a-z0-9-]*$/iD', $host)) {
            throw new InvalidArgumentException('需要完整的公网域名或 IP');
        }
        $records = $lookup ? $lookup($host) : @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $addresses[] = self::address($ip);
            }
        }
        if (!$addresses) {
            throw new InvalidArgumentException('域名没有可用的公网地址');
        }
        foreach ($addresses as $ip) {
            if (!str_contains($ip, ':')) {
                return $ip;
            }
        }
        return $addresses[0];
    }

    /** Without a configured origin only return a relative link. Never trust Host or forwarded headers. */
    public static function shareLink(string $token): string
    {
        $origin = rtrim(trim((string) env('app.share_origin', '')), '/');
        $path = '/share?token=' . $token;
        if ($origin !== '') {
            self::validateUrl($origin . $path, 'share');
        }
        return $origin . $path;
    }

    private static function permittedPort(array $parts, string $purpose): bool
    {
        if (($parts['port'] ?? 443) === 443) {
            return true;
        }
        if ($purpose !== 'share' || $parts['port'] <= 0) {
            return false;
        }
        $origin = strtolower('https://' . $parts['host'] . ':' . $parts['port']);
        $trusted = explode(',', env('app.trusted_share_origins', '') . ',' . env('app.share_origin', ''));
        foreach ($trusted as $entry) {
            if ($origin === strtolower(rtrim(trim($entry), '/'))) {
                return true;
            }
        }
        return false;
    }

    public static function validateUrl(string $url, string $purpose): array
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('地址格式无效');
        }
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || !self::permittedPort($parts, $purpose) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment'])) {
            throw new InvalidArgumentException('需要无登录信息的公网 HTTPS 地址，非标准分享端口须由管理员配置');
        }
        if ($purpose === 'share' && (($parts['path'] ?? '') !== '/share'
            || !preg_match('/^token=(?:[a-f0-9]{24}|[a-f0-9]{64})$/D', $parts['query'] ?? ''))) {
            throw new InvalidArgumentException('需要有效的 AZPanel 分享链接');
        }
        if ($purpose === 'webshare' && ($parts['host'] !== 'proxy.webshare.io'
            || ($parts['path'] ?? '') !== '/api/v2/proxy/list/')) {
            throw new InvalidArgumentException('Webshare 分页地址无效');
        }
        return $parts;
    }

    public static function get(string $url, string $purpose, string $apiKey = ''): string
    {
        $parts = self::validateUrl($url, $purpose);
        $host = $parts['host'];
        $ip = self::resolve($host);
        if (!extension_loaded('curl') || preg_match('/[\x00-\x1f\x7f]/', $apiKey)) {
            throw new RuntimeException('请检查 cURL 扩展及 API Key');
        }
        $body = '';
        $ch = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $apiKey === '' ? [] : ['Authorization: Token ' . $apiKey],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $port = $parts['port'] ?? 443;
            $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$address}"];
        }
        if (!$ch || !curl_setopt_array($ch, $options) || !curl_exec($ch)) {
            throw new RuntimeException('远端请求失败，请检查域名、TLS 证书和响应大小');
        }
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('远端请求失败，HTTP ' . $status);
        }
        return $body;
    }
}

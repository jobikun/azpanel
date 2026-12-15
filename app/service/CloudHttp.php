<?php
declare(strict_types=1);

namespace app\service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use RuntimeException;

/** The only outbound transport used by the two cloud consoles. */
class CloudHttp
{
    private const HOSTS = [
        'linode' => 'https://api.linode.com/v4/',
        'digitalocean' => 'https://api.digitalocean.com/v2/',
    ];

    private ClientInterface $client;

    public function __construct(
        private string $provider,
        private string $token,
        private ?string $proxy = null,
        ?ClientInterface $client = null
    ) {
        if (!isset(self::HOSTS[$provider]) || !preg_match('/^[!-~]{1,2048}$/D', $token)) {
            throw new InvalidArgumentException('请检查服务商及访问令牌格式');
        }
        $this->client = $client ?? new Client();
    }

    public function request(string $method, string $path, array $body = [], array $query = [], array $headers = []): array
    {
        $path = ltrim($path, '/');
        if ($path === '' || strpbrk($path, "?#\\") !== false || preg_match('~(^|/)\.{1,2}(/|$)~', rawurldecode($path))) {
            throw new InvalidArgumentException('无效的云资源路径');
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ] + $headers,
            'timeout' => 35,
            'connect_timeout' => 8,
            'http_errors' => false,
            'allow_redirects' => false,
            'proxy' => $this->proxy ?? '',
            'query' => $query,
        ];
        if ($body !== []) {
            $options['json'] = $body;
        }
        try {
            $response = $this->client->request($method, self::HOSTS[$this->provider] . $path, $options);
        } catch (GuzzleException $e) {
            // Request exceptions include headers, proxy credentials or server-provided content.
            throw new RuntimeException('无法连接云服务，请检查网络及代理。写操作请先刷新资源确认结果，避免重复提交。');
        }
        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();
        $data = $raw === '' ? [] : json_decode($raw, true);
        if ($status >= 200 && $status < 300) {
            if (!is_array($data)) {
                throw new RuntimeException('云服务响应格式异常，请刷新确认资源状态');
            }
            return $data;
        }

        $message = match ($status) {
            401 => '令牌无效或已过期，请重新验证账户',
            403 => '权限不足，请检查令牌授权范围和账户状态',
            404 => '未找到云资源，请刷新列表',
            429 => '请求过于频繁，请稍后重试',
            default => '云服务请求失败，请刷新确认状态',
        };
        if (in_array($status, [400, 409, 422], true)) {
            $reason = $data['errors'][0]['reason'] ?? $data['message'] ?? '';
            if (is_string($reason) && trim($reason) !== '') {
                $field = $data['errors'][0]['field'] ?? '';
                if (is_string($field) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_.\[\]-]{0,99}$/D', $field)) {
                    $reason = $field . ' · ' . $reason;
                }
                $message = str_replace($this->token, '***', $reason);
                foreach (['root_pass', 'password', 'user_data'] as $field) {
                    if (!empty($body[$field]) && is_string($body[$field])) {
                        $message = str_replace($body[$field], '***', $message);
                    }
                }
                if (!empty($body['metadata']['user_data'])) {
                    $encoded = $body['metadata']['user_data'];
                    $message = str_replace([$encoded, base64_decode($encoded)], '***', $message);
                }
                $message = mb_substr(strip_tags($message), 0, 300);
            }
        }
        throw new RuntimeException("HTTP {$status} · {$message}");
    }
}

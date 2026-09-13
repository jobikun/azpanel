<?php

namespace app\service;

use InvalidArgumentException;

class GcpCredentials
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public static function parse(string $json): array
    {
        if (strlen($json) > 65536) {
            throw new InvalidArgumentException('服务账号 JSON 不能超过 64 KB');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['type'] ?? '') !== 'service_account') {
            throw new InvalidArgumentException('请提供 type 为 service_account 的 GCP JSON 密钥');
        }
        foreach (['project_id', 'client_email', 'private_key', 'private_key_id'] as $field) {
            if (!isset($data[$field]) || !is_string($data[$field]) || trim($data[$field]) === '') {
                throw new InvalidArgumentException('服务账号 JSON 缺少有效字段：' . $field);
            }
        }
        if (!preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $data['project_id'])) {
            throw new InvalidArgumentException('project_id 格式不正确，请使用项目 ID');
        }
        if (!filter_var($data['client_email'], FILTER_VALIDATE_EMAIL)
            || !str_ends_with($data['client_email'], '.iam.gserviceaccount.com')) {
            throw new InvalidArgumentException('client_email 不是有效的 GCP 服务账号邮箱');
        }
        if (!function_exists('openssl_pkey_get_private')) {
            throw new InvalidArgumentException('服务器需要启用 PHP OpenSSL 扩展');
        }
        $key = @openssl_pkey_get_private($data['private_key']);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA || $details['bits'] < 2048) {
            throw new InvalidArgumentException('private_key 必须是有效的 RSA 私钥（至少 2048 位）');
        }
        // Ignore all URLs from uploaded JSON: credentials must only reach Google's token endpoint.
        return array_intersect_key($data, array_flip(['type', 'project_id', 'client_email', 'private_key', 'private_key_id']));
    }

    public static function assertion(array $credentials, int $now): string
    {
        $header = self::encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $credentials['private_key_id']]));
        $claims = self::encode(json_encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/compute',
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $input = $header . '.' . $claims;
        if (!openssl_sign($input, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new InvalidArgumentException('服务账号私钥签名失败');
        }
        return $input . '.' . self::encode($signature);
    }

    private static function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

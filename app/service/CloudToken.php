<?php
declare(strict_types=1);

namespace app\service;

use RuntimeException;

/** A per-installation secret, separate from the database and the public document root. */
final class CloudToken
{
    private const PREFIX = 'enc:v1:';

    private static function key(bool $create): string
    {
        $path = root_path() . 'storage/cloud-token.key';
        if ($create && !file_exists($path)) {
            self::initializeKey($path);
        }
        $key = is_file($path) ? @file_get_contents($path, false, null, 0, 33) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('云账户密钥不可读或长度异常，请检查 storage/cloud-token.key 权限并核对原密钥备份');
        }
        return $key;
    }

    private static function initializeKey(string $path): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建密钥目录，请检查 storage 路径与权限');
        }
        // Keep the lock file. Removing it could let a new writer lock a different inode.
        $lock = @fopen($path . '.lock', 'cb');
        if (!$lock) {
            throw new RuntimeException('无法创建云账户密钥锁，请检查 storage 权限');
        }
        $temp = false;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('无法锁定云账户密钥，请检查 storage 配置');
            }
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {
                return; // A competing writer won, or an existing key needs manual recovery.
            }
            // Publish a complete key in one rename, never an empty or partly written file.
            $temp = @tempnam($directory, 'cloud-token.key.');
            if (!$temp || dirname($temp) !== realpath($directory) || !@chmod($temp, 0600)
                || !($file = @fopen($temp, 'wb'))) {
                throw new RuntimeException('无法创建云账户密钥，请检查 storage 权限');
            }
            try {
                if (@fwrite($file, random_bytes(32)) !== 32 || !@fflush($file)
                    || (function_exists('fsync') && !@fsync($file))) {
                    throw new RuntimeException('无法写入云账户密钥，请检查 storage 权限和磁盘空间');
                }
            } finally {
                fclose($file);
            }
            if (!@rename($temp, $path)) {
                throw new RuntimeException('无法保存云账户密钥，请检查 storage 权限');
            }
            $temp = false;
        } finally {
            if ($temp !== false) {
                @unlink($temp);
            }
            fclose($lock);
        }
    }

    public static function seal(string $token, string $owner): string
    {
        $nonce = random_bytes(12);
        $encrypted = openssl_encrypt($token, 'aes-256-gcm', self::key(true), OPENSSL_RAW_DATA, $nonce, $tag, $owner);
        if ($encrypted === false) {
            throw new RuntimeException('访问令牌加密失败');
        }
        return self::PREFIX . base64_encode($nonce . $tag . $encrypted);
    }

    public static function open(string $value, string $owner): string
    {
        if (!str_starts_with($value, self::PREFIX)) {
            return $value; // Existing Linode records are upgraded when verified.
        }
        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw && strlen($raw) > 28) {
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(false), OPENSSL_RAW_DATA,
                substr($raw, 0, 12), substr($raw, 12, 16), $owner);
            if ($plain !== false) {
                return $plain;
            }
        }
        throw new RuntimeException('访问令牌无法解密，请检查密钥或重新填写令牌');
    }
}

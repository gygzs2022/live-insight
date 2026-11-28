<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 敏感配置加密（平台凭据、AI Key）。
 *
 * v2（默认）：AES-256-GCM，密文 `v2:<base64(iv)>:<base64(tag)>:<base64(ct)>`，带认证，防篡改。
 * v1（历史）：AES-256-CBC，仅用于读取旧数据，解密后由调用方按需重写为 v2。
 *
 * 密钥来自 config.security.secret_key；缺失或仍是占位串时**直接抛异常**，
 * 不再静默回退到固定密钥（否则所有部署共用同一把钥匙）。
 */
final class Crypto
{
    private const PLACEHOLDER = 'CHANGE-ME-RANDOM-32-BYTES';

    private static function key(): string
    {
        $secret = trim((string) config('security.secret_key', ''));
        if ($secret === '' || $secret === self::PLACEHOLDER) {
            throw new \RuntimeException('未配置 security.secret_key：请运行 php bin/install.php 生成，或手工改为随机串');
        }
        return hash('sha256', $secret, true);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false || $tag === '') {
            throw new \RuntimeException('加密失败：请确认 PHP 已启用 openssl 扩展');
        }
        return 'v2:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ct);
    }

    /**
     * 解密。密文损坏、密钥不匹配、格式非法都会抛异常（不再静默返回空串）。
     */
    public static function decrypt(?string $payload): string
    {
        if ($payload === null || $payload === '') {
            return '';
        }
        if (strpos($payload, 'v2:') === 0) {
            $parts = explode(':', $payload, 4);
            if (count($parts) !== 4) {
                throw new \RuntimeException('密文格式错误（v2 需要 4 段）');
            }
            $iv = base64_decode($parts[1], true);
            $tag = base64_decode($parts[2], true);
            $ct = base64_decode($parts[3], true);
            if ($iv === false || $tag === false || $ct === false) {
                throw new \RuntimeException('密文 base64 解码失败');
            }
            $plain = openssl_decrypt($ct, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
            if ($plain === false) {
                throw new \RuntimeException('密文校验失败：密钥已变更或数据被篡改');
            }
            return $plain;
        }
        if (strpos($payload, 'v1:') === 0) {
            return self::decryptV1($payload);
        }
        // 兼容极早期明文存储：原样返回，由调用方决定是否重写为密文
        return $payload;
    }

    private static function decryptV1(string $payload): string
    {
        $parts = explode(':', $payload, 3);
        if (count($parts) !== 3) {
            throw new \RuntimeException('旧版密文格式错误');
        }
        $iv = base64_decode($parts[1], true);
        $ct = base64_decode($parts[2], true);
        if ($iv === false || $ct === false || strlen($iv) !== 16) {
            throw new \RuntimeException('旧版密文解码失败');
        }
        $plain = openssl_decrypt($ct, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            throw new \RuntimeException('旧版密文解密失败：密钥已变更');
        }
        return $plain;
    }

    /** 判断是否需要就地重写（v2 以外都算） */
    public static function needsReencrypt(?string $payload): bool
    {
        return $payload !== null && $payload !== '' && strpos($payload, 'v2:') !== 0;
    }

    /** 是否已经配置了可用的密钥 */
    public static function isConfigured(): bool
    {
        $secret = trim((string) config('security.secret_key', ''));
        return $secret !== '' && $secret !== self::PLACEHOLDER;
    }

    /** 掩码显示：abcd****wxyz */
    public static function mask(string $secret): string
    {
        $len = mb_strlen($secret);
        if ($len <= 8) {
            return str_repeat('*', max(0, $len));
        }
        return mb_substr($secret, 0, 4) . str_repeat('*', 8) . mb_substr($secret, -4);
    }
}

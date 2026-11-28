<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 请求封装：参数读取、JSON 解析、当前路径。
 */
final class Request
{
    private static ?array $jsonCache = null;

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $uri = rawurldecode($uri);
        if ($uri !== '/' ) {
            $uri = rtrim($uri, '/');
        }
        return $uri === '' ? '/' : $uri;
    }

    public static function isPost(): bool
    {
        return self::method() === 'POST';
    }

    public static function query(string $key, $default = null)
    {
        return $_GET[$key] ?? $default;
    }

    public static function input(string $key, $default = null)
    {
        $json = self::json();
        if (is_array($json) && array_key_exists($key, $json)) {
            return $json[$key];
        }
        return $_POST[$key] ?? $_GET[$key] ?? $default;
    }

    public static function all(): array
    {
        $json = self::json();
        $data = is_array($json) ? $json : [];
        return array_merge($_GET, $_POST, $data);
    }

    public static function json(): ?array
    {
        if (self::$jsonCache !== null) {
            return self::$jsonCache ?: null;
        }
        $ctype = $_SERVER['CONTENT_TYPE'] ?? '';
        if (stripos($ctype, 'application/json') === false) {
            self::$jsonCache = [];
            return null;
        }
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        self::$jsonCache = is_array($data) ? $data : [];
        return is_array($data) ? $data : null;
    }

    public static function rawBody(): string
    {
        static $raw = null;
        if ($raw === null) {
            $raw = (string) file_get_contents('php://input');
        }
        return $raw;
    }

    public static function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return (string) ($_SERVER[$key] ?? '');
    }

    /**
     * 客户端 IP。只有在请求确实来自配置的可信代理时，才采信 X-Forwarded-For，
     * 并且取**最右侧**的非可信地址，避免客户端自带 XFF 伪造审计与限流。
     */
    public static function ip(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!Security::isTrustedProxy() || $remote === '') {
            return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '0.0.0.0';
        }
        $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($xff === '') {
            return $remote;
        }
        $hops = array_map('trim', explode(',', $xff));
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            $ip = $hops[$i];
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                continue;
            }
            if (self::isPrivateIp($ip)) {
                continue;
            }
            return $ip;
        }
        return $remote;
    }

    private static function isPrivateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    public static function isAjax(): bool
    {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    }

    public static function isApi(): bool
    {
        return strpos(self::path(), '/api/') === 0;
    }

    public static function int(string $key, int $default = 0): int
    {
        return (int) self::input($key, $default);
    }

    public static function float(string $key, float $default = 0.0): float
    {
        return (float) self::input($key, $default);
    }

    public static function string(string $key, string $default = ''): string
    {
        $v = self::input($key, $default);
        return is_scalar($v) ? trim((string) $v) : $default;
    }
}

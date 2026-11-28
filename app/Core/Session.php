<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 会话封装（原生 session + 安全参数 + 空闲超时）。
 */
final class Session
{
    public static function start(string $name = 'live_insight_sid'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => Security::isHttps(),
        ]);
        session_start();
        self::enforceIdleTimeout();
    }

    /** 空闲超时：默认 2 小时，可由 security.idle_timeout 配置（秒） */
    private static function enforceIdleTimeout(): void
    {
        $timeout = (int) config('security.idle_timeout', 7200);
        if ($timeout <= 0) {
            return;
        }
        $last = (int) ($_SESSION['_last_seen'] ?? 0);
        if ($last > 0 && (time() - $last) > $timeout) {
            self::destroy();
            return;
        }
        $_SESSION['_last_seen'] = time();
    }

    public static function get(string $key, $default = null)
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public static function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            // 让浏览器同步删除 Cookie
            if (!headers_sent()) {
                setcookie(session_name(), '', [
                    'expires'  => time() - 42000,
                    'path'     => '/',
                    'httponly' => true,
                    'samesite' => 'Strict',
                    'secure'   => Security::isHttps(),
                ]);
            }
            session_destroy();
        }
    }

    /** 一次性提示消息 */
    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
    }

    public static function takeFlashes(): array
    {
        $items = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $items;
    }
}

<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 安全基线：响应头、口令策略、HTTPS 判定、限流存取。
 *
 * 设计约束：无外部依赖；MySQL 5.7 可用；只做「默认安全」，不做花哨能力。
 */
final class Security
{
    /** 最小口令长度 */
    public const PASSWORD_MIN = 8;

    /**
     * 统一安全响应头。HTML 页面与 JSON 都调用。
     */
    public static function headers(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        // CSP：站内自托管资源；样式允许内联（图表与卡片大量使用 style 属性）。
        header(
            "Content-Security-Policy: default-src 'self'; "
            . "script-src 'self'; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data:; "
            . "font-src 'self' data:; "
            . "connect-src 'self'; "
            . "frame-ancestors 'none'; base-uri 'none'; form-action 'self'"
        );
        if (self::isHttps()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }

    /** 是否为 HTTPS（含反向代理场景，仅信任配置的代理） */
    public static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        if (self::isTrustedProxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
            return true;
        }
        return !empty(config('security.force_https'));
    }

    /** 当前请求是否来自受信任的反向代理 */
    public static function isTrustedProxy(): bool
    {
        $list = (array) config('security.trusted_proxies', []);
        if ($list === []) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        foreach ($list as $proxy) {
            $proxy = trim((string) $proxy);
            if ($proxy !== '' && $proxy === $remote) {
                return true;
            }
        }
        return false;
    }

    /**
     * 口令强度校验。返回 null 表示通过，否则返回给用户看的原因。
     */
    public static function checkPassword(string $password, string $username = ''): ?string
    {
        $len = mb_strlen($password);
        if ($len < self::PASSWORD_MIN) {
            return '口令至少 ' . self::PASSWORD_MIN . ' 位';
        }
        if ($len > 200) {
            return '口令过长（最多 200 位）';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return '口令需同时包含字母与数字';
        }
        if (preg_match('/^(.)\1+$/', $password)) {
            return '口令不能是单一字符重复';
        }
        $lower = mb_strtolower($password);
        foreach (['123456', 'password', 'admin', 'qwerty', '111111', 'abc123', 'iloveyou'] as $bad) {
            if (strpos($lower, $bad) !== false) {
                return '口令包含常见弱口令片段：' . $bad;
            }
        }
        if ($username !== '' && mb_strlen($username) >= 3 && strpos($lower, mb_strtolower($username)) !== false) {
            return '口令不能包含用户名';
        }
        return null;
    }

    /** 生成可读的高强度随机口令（避免易混字符） */
    public static function randomPassword(int $length = 12): string
    {
        $letters = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $symbols = '!@#$%^&*-_=+';
        $all = $letters . $digits . $symbols;
        $pwd = [$letters[random_int(0, strlen($letters) - 1)], $digits[random_int(0, strlen($digits) - 1)], $symbols[random_int(0, strlen($symbols) - 1)]];
        $length = max(8, $length);
        for ($i = count($pwd); $i < $length; $i++) {
            $pwd[] = $all[random_int(0, strlen($all) - 1)];
        }
        shuffle($pwd);
        return implode('', $pwd);
    }

    /** 请求 ID，用于把用户看到的错误码与日志关联 */
    public static function traceId(): string
    {
        static $id = null;
        if ($id === null) {
            $id = bin2hex(random_bytes(6));
        }
        return $id;
    }

    /**
     * 登录失败节流：按用户名与 IP 双维度计数。
     * 返回 null 表示放行，否则返回「还需等待多少秒」。
     */
    public static function loginThrottle(string $username, string $ip): ?int
    {
        $maxPerUser = (int) config('security.login_max_per_user', 10);
        $maxPerIp = (int) config('security.login_max_per_ip', 20);
        $window = (int) config('security.login_window_min', 15) * 60;

        $since = date('Y-m-d H:i:s', time() - $window);
        $u = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempt WHERE ok = 0 AND username = ? AND created_at >= ?',
            [$username, $since]
        );
        if ($u >= $maxPerUser) {
            return self::waitSeconds($window, $username, null);
        }
        $i = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempt WHERE ok = 0 AND ip = ? AND created_at >= ?',
            [$ip, $since]
        );
        if ($i >= $maxPerIp) {
            return self::waitSeconds($window, null, $ip);
        }
        return null;
    }

    private static function waitSeconds(int $window, ?string $username, ?string $ip): int
    {
        $sql = 'SELECT MAX(created_at) FROM login_attempt WHERE ok = 0';
        $args = [];
        if ($username !== null) {
            $sql .= ' AND username = ?';
            $args[] = $username;
        }
        if ($ip !== null) {
            $sql .= ' AND ip = ?';
            $args[] = $ip;
        }
        $last = (string) Db::value($sql, $args);
        $ts = $last !== '' ? (int) strtotime($last) : 0;
        return max(30, $ts + $window - time());
    }

    /** 记录一次登录尝试（成功/失败都记，用于节流与审计） */
    public static function recordLoginAttempt(string $username, string $ip, bool $ok): void
    {
        try {
            Db::insert('login_attempt', [
                'username' => mb_substr($username, 0, 60),
                'ip' => mb_substr($ip, 0, 45),
                'ok' => $ok ? 1 : 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warn('记录登录尝试失败：' . $e->getMessage());
        }
    }

    /** 清理过期的登录尝试记录（由 install/alerts 等 CLI 定期调用） */
    public static function pruneLoginAttempts(int $days = 30): int
    {
        return Db::exec(
            'DELETE FROM login_attempt WHERE created_at < ?',
            [date('Y-m-d H:i:s', time() - $days * 86400)]
        );
    }
}

<?php
declare(strict_types=1);

namespace App\Core;

final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token) || strlen($token) < 32) {
            $token = self::rotate();
        }
        return $token;
    }

    /** 登录成功、提权等敏感时刻轮换令牌 */
    public static function rotate(): string
    {
        $token = bin2hex(random_bytes(20));
        Session::set('_csrf', $token);
        return $token;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    public static function validate(?string $token = null): bool
    {
        $expected = Session::get('_csrf');
        $token = $token ?? (string) ($_POST['_csrf'] ?? Request::header('X-CSRF-Token'));
        return is_string($expected) && $expected !== '' && is_string($token) && hash_equals($expected, $token);
    }

    public static function verifyOrFail(): void
    {
        if (!self::validate()) {
            if (Request::isApi() || ErrorHandler::wantsJson()) {
                Response::json(['ok' => false, 'error' => '会话已过期，请刷新页面后重试', 'code' => 419], 419);
                return;
            }
            abort(419, '页面已过期，请刷新后重试');
        }
    }
}

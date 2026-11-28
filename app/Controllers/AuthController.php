<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/**
 * 登录 / 登出。
 *
 * 安全要点：
 * 1) 错误文案统一，不区分「账号不存在」与「口令错误」，避免账号枚举；
 * 2) 失败重定向回登录页并保留 next，避免刷新重复提交表单；
 * 3) next 只接受站内绝对路径（/ 开头且非 // 或 /\），杜绝开放重定向；
 * 4) 登录页不再展示任何演示账号明文口令。
 */
final class AuthController
{
    public function loginForm(array $params): void
    {
        if (Auth::check()) {
            Response::redirect('/');
            return;
        }

        // 只在库中确实存在「待改密」账号时提示，页面本身不出现任何口令
        $mustChange = false;
        try {
            $mustChange = (int) Db::value('SELECT COUNT(*) FROM app_user WHERE must_change_password = 1') > 0;
        } catch (\Throwable $e) {
            $mustChange = false;
        }

        View::render('login', [
            'title'      => '登录',
            'mustChange' => $mustChange,
            'demoNotice' => $mustChange,
            'next'       => $this->safeNext((string) Request::query('next', '')),
            'username'   => '',
            'error'      => '',
            'flashes'    => flashes(),
        ], null);
    }

    public function login(array $params): void
    {
        if (Auth::check()) {
            Response::redirect('/');
            return;
        }

        // 全局 POST 已统一校验 CSRF，这里再兜一层（表单直接提交到本方法时也安全）
        if (!Csrf::validate()) {
            Session::flash('error', '会话已过期，请刷新页面后重新登录');
            Response::redirect('/login');
        }

        $username = trim((string) Request::input('username', ''));
        $password = (string) Request::input('password', '');
        $next     = $this->safeNext((string) Request::input('next', ''));

        if ($username === '' || $password === '') {
            Session::flash('error', '请输入账号与口令');
            Response::redirect($this->loginUrl($next));
        }

        $res = Auth::attempt($username, $password);
        if (empty($res['ok'])) {
            Session::flash('error', (string) ($res['error'] ?? '账号或口令不正确'));
            Response::redirect($this->loginUrl($next));
        }

        // 首次登录 / 被重置口令：直接进入改密页，其余页面此时会被 requireLogin 拦回
        if (Auth::mustChangePassword()) {
            Session::flash('warn', '首次登录需要先设置新口令');
            Response::redirect('/account/password');
        }

        Response::redirect($next !== '' ? $next : '/');
    }

    public function logout(array $params): void
    {
        Auth::logout();
        Response::redirect('/login');
    }

    /** 登录页 URL，带上已校验的 next */
    private function loginUrl(string $next): string
    {
        return $next !== '' ? '/login?next=' . rawurlencode($next) : '/login';
    }

    /**
     * 站内跳转白名单：只允许以 / 开头的站内路径；
     * 拒绝 //host、/\host、含协议或控制字符的输入（防开放重定向）。
     */
    private function safeNext(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 300) {
            return '';
        }
        if ($raw[0] !== '/' || strpos($raw, '//') === 0 || strpos($raw, '/\\') === 0) {
            return '';
        }
        if (preg_match('#[\x00-\x1f\x7f\\\\]#', $raw)) {
            return '';
        }
        if (strpos($raw, '://') !== false) {
            return '';
        }
        if ($raw === '/login' || strpos($raw, '/login?') === 0) {
            return '';
        }
        return $raw;
    }
}

<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/**
 * 账号自助：查看/修改自己的口令。
 *
 * 首次登录（或管理员重置口令后）must_change_password=1，Auth::requireLogin()
 * 会把所有非豁免页面重定向到 /account/password，因此本页在「未通过修改口令」时
 * 是唯一可用的功能页。
 */
final class AccountController
{
    public function passwordForm(array $params): void
    {
        Auth::requireLogin();

        View::render('account/password', [
            'title'      => '修改口令',
            'crumb'      => '账号 / 修改口令',
            'user'       => Auth::user(),
            'mustChange' => Auth::mustChangePassword(),
            'narrow'     => true,
        ]);
    }

    public function changePassword(array $params): void
    {
        Auth::requireLogin();

        $old     = (string) Request::input('old_password', '');
        $new     = (string) Request::input('new_password', '');
        $confirm = (string) Request::input('confirm_password', '');

        if ($old === '' || $new === '' || $confirm === '') {
            Session::flash('error', '请填写原口令、新口令与确认口令');
            Response::redirect('/account/password');
        }
        if ($new !== $confirm) {
            Session::flash('error', '两次输入的新口令不一致');
            Response::redirect('/account/password');
        }

        // 口令强度（长度/字符类型/弱口令片段/是否含用户名）统一由 Auth::changePassword 校验
        $res = Auth::changePassword(Auth::id(), $old, $new);
        if (empty($res['ok'])) {
            Session::flash('error', (string) ($res['error'] ?? '口令修改失败'));
            Response::redirect('/account/password');
        }

        Session::flash('success', '口令已更新');
        Response::redirect('/');
    }
}

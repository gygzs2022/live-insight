<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/**
 * 用户管理（仅管理员）。
 *
 * 权限判定用 users.manage：Auth::PERMS 中 admin 为 ['*']，因此恒真；
 * 其它角色到这里会得到 403，而不是静默降级。
 */
final class UserController
{
    public function index(array $params): void
    {
        Auth::requirePerm('users.manage');

        $users = Auth::users();
        $stat = ['total' => 0, 'active' => 0, 'must_change' => 0, 'admin' => 0];
        foreach ($users as $u) {
            $stat['total']++;
            if ((int) $u['status'] === 1) {
                $stat['active']++;
            }
            if ((int) $u['must_change_password'] === 1) {
                $stat['must_change']++;
            }
            if ((string) $u['role'] === 'admin' && (int) $u['status'] === 1) {
                $stat['admin']++;
            }
        }

        View::render('users/index', [
            'title'      => '用户管理',
            'crumb'      => '系统 / 用户与权限',
            'users'      => $users,
            'roles'      => Auth::ROLE_LABELS,
            'me'         => Auth::id(),
            'stat'       => $stat,
            'passwordMin' => \App\Core\Security::PASSWORD_MIN,
        ]);
    }

    public function store(array $params): void
    {
        Auth::requirePerm('users.manage');

        $username    = (string) Request::input('username', '');
        $password    = (string) Request::input('password', '');
        $displayName = (string) Request::input('display_name', '');
        $role        = (string) Request::input('role', 'viewer');

        $res = Auth::createUser($username, $password, $displayName, $role);
        if (empty($res['ok'])) {
            Session::flash('error', (string) ($res['error'] ?? '创建失败'));
            Response::redirect('/users');
        }

        // 只回显用户名，不回显管理员刚设置的口令（口令本身不再存明文）
        Session::flash(
            'success',
            '已创建账号 ' . trim($username) . '（首次登录需改密）'
        );
        Response::redirect('/users');
    }

    public function update(array $params): void
    {
        Auth::requirePerm('users.manage');

        $id          = (int) Request::input('id', 0);
        $displayName = (string) Request::input('display_name', '');
        $role        = (string) Request::input('role', '');
        $statusRaw   = (string) Request::input('status', '1');
        $status      = $statusRaw === '0' ? 0 : 1;

        if ($id <= 0) {
            Session::flash('error', '账号参数不正确');
            Response::redirect('/users');
        }

        $res = Auth::updateUser($id, $displayName, $role, $status);
        if (empty($res['ok'])) {
            Session::flash('error', (string) ($res['error'] ?? '保存失败'));
            Response::redirect('/users');
        }

        Session::flash('success', '账号信息已保存');
        Response::redirect('/users');
    }

    public function resetPassword(array $params): void
    {
        Auth::requirePerm('users.manage');

        $id = (int) Request::input('id', 0);
        if ($id <= 0) {
            Session::flash('error', '账号参数不正确');
            Response::redirect('/users');
        }
        if ($id === Auth::id()) {
            // 重置自己会把当前会话钉在「必须改密」状态，改用账号自助页更清晰
            Session::flash('warn', '请通过「修改口令」页面修改自己的口令');
            Response::redirect('/account/password');
        }

        $res = Auth::resetPassword($id);
        if (empty($res['ok'])) {
            Session::flash('error', (string) ($res['error'] ?? '重置失败'));
            Response::redirect('/users');
        }

        // 临时口令仅显示这一次：写入 flash，页面渲染后即销毁
        Session::flash(
            'success',
            '临时口令：' . (string) ($res['password'] ?? '') . '（仅显示一次，请立即转交并提醒对方登录后改密）'
        );
        Response::redirect('/users');
    }
}

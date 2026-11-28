<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 登录、RBAC、口令生命周期、API 令牌。
 *
 * 角色：admin / supervisor / operator / analyst / viewer（见 PERMS）。
 * 权限拆分要点：配置类（AI Key、令牌、运维）只给 admin，运营不再能改平台凭据。
 */
final class Auth
{
    private const PERMS = [
        'admin'      => ['*'],
        'supervisor' => [
            'view', 'session.write', 'ingest', 'analytics', 'ai', 'export',
            'alert.manage', 'alert.ack', 'settings.view', 'source.manage',
        ],
        'operator'   => ['view', 'session.write', 'ingest', 'analytics', 'ai', 'export', 'alert.ack'],
        'analyst'    => ['view', 'ingest', 'analytics', 'ai', 'export'],
        'viewer'     => ['view'],
    ];

    public const ROLE_LABELS = [
        'admin'      => '系统管理员',
        'supervisor' => '操盘手主管',
        'operator'   => '直播运营',
        'analyst'    => '数据分析师',
        'viewer'     => '只读观察者',
    ];

    /** 首次登录必须改密时仍可访问的路径 */
    private const PASSWORD_EXEMPT = ['/account/password', '/logout', '/login'];

    private static ?array $user = null;

    /**
     * 尝试登录。返回 ['ok'=>bool, 'error'=>?string]，错误文案不泄露账号是否存在。
     */
    public static function attempt(string $username, string $password): array
    {
        $ip = Request::ip();
        $wait = Security::loginThrottle($username, $ip);
        if ($wait !== null) {
            Audit::log('auth.login_blocked', 'user', null, ['username' => $username, 'ip' => $ip]);
            Security::recordLoginAttempt($username, $ip, false);
            return ['ok' => false, 'error' => '尝试次数过多，请 ' . (int) ceil($wait / 60) . ' 分钟后再试'];
        }

        $row = Db::one('SELECT * FROM app_user WHERE username = ? AND status = 1', [$username]);
        if (!$row || !password_verify($password, (string) $row['password_hash'])) {
            Security::recordLoginAttempt($username, $ip, false);
            Audit::log('auth.login_failed', 'user', null, ['username' => $username, 'ip' => $ip]);
            return ['ok' => false, 'error' => '账号或密码不正确'];
        }
        if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
            Db::update('app_user', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$row['id']]);
        }

        Security::recordLoginAttempt($username, $ip, true);
        Session::regenerate();
        Csrf::rotate();
        Session::set('uid', (int) $row['id']);
        $_SESSION['_last_seen'] = time();
        self::$user = $row;
        Db::update('app_user', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$row['id']]);
        Audit::log('auth.login', 'user', (string) $row['id']);
        return ['ok' => true, 'error' => null];
    }

    public static function logout(): void
    {
        $u = self::user();
        if ($u) {
            Audit::log('auth.logout', 'user', (string) $u['id']);
        }
        Session::destroy();
        self::$user = null;
    }

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $uid = (int) Session::get('uid', 0);
        if ($uid <= 0) {
            return null;
        }
        $row = Db::one('SELECT * FROM app_user WHERE id = ? AND status = 1', [$uid]);
        self::$user = $row ?: null;
        return self::$user;
    }

    public static function id(): int
    {
        return (int) (self::user()['id'] ?? 0);
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function role(): string
    {
        return (string) (self::user()['role'] ?? 'guest');
    }

    public static function roleLabel(?string $role = null): string
    {
        $role = $role ?? self::role();
        return self::ROLE_LABELS[$role] ?? $role;
    }

    public static function can(string $perm): bool
    {
        $role = self::role();
        $perms = self::PERMS[$role] ?? [];
        return in_array('*', $perms, true) || in_array($perm, $perms, true);
    }

    /** 是否必须先改口令 */
    public static function mustChangePassword(): bool
    {
        return (int) (self::user()['must_change_password'] ?? 0) === 1;
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            $next = Request::path();
            Response::redirect('/login?next=' . rawurlencode($next === '/login' ? '/' : $next));
        }
        if (self::mustChangePassword() && !in_array(Request::path(), self::PASSWORD_EXEMPT, true)) {
            Session::flash('warn', '首次登录（或被重置口令后）需要先设置新口令');
            Response::redirect('/account/password');
        }
    }

    public static function requirePerm(string $perm): void
    {
        self::requireLogin();
        if (!self::can($perm)) {
            abort(403, '当前角色（' . self::roleLabel() . '）没有该操作权限');
        }
    }

    // ---------------------------------------------------------------- 口令

    /** 修改自己的口令 */
    public static function changePassword(int $userId, string $old, string $new): array
    {
        $row = Db::one('SELECT * FROM app_user WHERE id = ?', [$userId]);
        if (!$row) {
            return ['ok' => false, 'error' => '账号不存在'];
        }
        if (!password_verify($old, (string) $row['password_hash'])) {
            return ['ok' => false, 'error' => '原口令不正确'];
        }
        $bad = Security::checkPassword($new, (string) $row['username']);
        if ($bad !== null) {
            return ['ok' => false, 'error' => $bad];
        }
        if (password_verify($new, (string) $row['password_hash'])) {
            return ['ok' => false, 'error' => '新口令不能与原口令相同'];
        }
        Db::update('app_user', [
            'password_hash' => password_hash($new, PASSWORD_DEFAULT),
            'must_change_password' => 0,
            'password_changed_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$userId]);
        // 让其他会话失效：轮换当前会话 id，并清空 CSRF
        Session::regenerate();
        Csrf::rotate();
        Audit::log('auth.password_change', 'user', (string) $userId);
        return ['ok' => true, 'error' => null];
    }

    /** 管理员重置他人口令，返回临时口令 */
    public static function resetPassword(int $userId): array
    {
        $row = Db::one('SELECT id, username FROM app_user WHERE id = ?', [$userId]);
        if (!$row) {
            return ['ok' => false, 'error' => '账号不存在', 'password' => ''];
        }
        $temp = Security::randomPassword(12);
        Db::update('app_user', [
            'password_hash' => password_hash($temp, PASSWORD_DEFAULT),
            'must_change_password' => 1,
            'password_changed_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$userId]);
        Audit::log('user.reset_password', 'user', (string) $userId);
        return ['ok' => true, 'error' => null, 'password' => $temp];
    }

    // ---------------------------------------------------------------- 用户

    public static function users(): array
    {
        return Db::all(
            'SELECT id, username, display_name, role, status, must_change_password, last_login_at, created_at
             FROM app_user ORDER BY id ASC'
        );
    }

    public static function createUser(string $username, string $password, string $displayName, string $role): array
    {
        $username = trim($username);
        $displayName = trim($displayName);
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            return ['ok' => false, 'error' => '用户名需 3–32 位字母、数字、下划线、点或横线'];
        }
        if (!isset(self::ROLE_LABELS[$role])) {
            return ['ok' => false, 'error' => '角色不合法'];
        }
        if (Db::value('SELECT id FROM app_user WHERE username = ?', [$username])) {
            return ['ok' => false, 'error' => '用户名已存在'];
        }
        $bad = Security::checkPassword($password, $username);
        if ($bad !== null) {
            return ['ok' => false, 'error' => $bad];
        }
        $id = Db::insert('app_user', [
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'display_name' => $displayName !== '' ? $displayName : $username,
            'role' => $role,
            'status' => 1,
            'must_change_password' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Audit::log('user.create', 'user', (string) $id, ['username' => $username, 'role' => $role]);
        return ['ok' => true, 'error' => null, 'id' => $id];
    }

    public static function updateUser(int $userId, string $displayName, string $role, int $status): array
    {
        $row = Db::one('SELECT * FROM app_user WHERE id = ?', [$userId]);
        if (!$row) {
            return ['ok' => false, 'error' => '账号不存在'];
        }
        if (!isset(self::ROLE_LABELS[$role])) {
            return ['ok' => false, 'error' => '角色不合法'];
        }
        if ($userId === self::id() && ($status !== 1 || $role !== 'admin')) {
            return ['ok' => false, 'error' => '不能停用自己或移除自己的管理员角色'];
        }
        if ($row['role'] === 'admin' && ($role !== 'admin' || $status !== 1)) {
            $admins = (int) Db::value('SELECT COUNT(*) FROM app_user WHERE role = ? AND status = 1', ['admin']);
            if ($admins <= 1) {
                return ['ok' => false, 'error' => '至少需要保留一个启用状态的管理员'];
            }
        }
        Db::update('app_user', [
            'display_name' => $displayName !== '' ? mb_substr($displayName, 0, 60) : (string) $row['username'],
            'role' => $role,
            'status' => $status === 1 ? 1 : 0,
        ], 'id = ?', [$userId]);
        Audit::log('user.update', 'user', (string) $userId, ['role' => $role, 'status' => $status]);
        return ['ok' => true, 'error' => null];
    }

    // ---------------------------------------------------------------- 令牌

    /** 令牌哈希：HMAC + pepper，避免库泄露后直接反查 */
    public static function tokenHash(string $raw): string
    {
        $pepper = (string) config('security.token_pepper', '');
        if ($pepper === '') {
            $pepper = (string) config('security.secret_key', 'live-insight');
        }
        return hash_hmac('sha256', $raw, $pepper);
    }

    /**
     * API 鉴权：只接受 Authorization: Bearer 或 X-API-Key 头。
     * 不再接受 ?api_key= 查询参数（会进访问日志与 Referer）。
     */
    public static function apiToken(): ?array
    {
        $raw = '';
        $auth = Request::header('Authorization');
        if (stripos($auth, 'Bearer ') === 0) {
            $raw = trim(substr($auth, 7));
        }
        if ($raw === '') {
            $raw = trim(Request::header('X-API-Key'));
        }
        if ($raw === '' || strlen($raw) < 20) {
            return null;
        }
        $row = Db::one('SELECT * FROM api_token WHERE token_hash = ? AND enabled = 1', [self::tokenHash($raw)]);
        if (!$row) {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime((string) $row['expires_at']) < time()) {
            Db::update('api_token', ['enabled' => 0], 'id = ?', [$row['id']]);
            Audit::log('api.token_expired', 'token', (string) $row['id']);
            return null;
        }
        Db::update('api_token', ['last_used_at' => date('Y-m-d H:i:s')], 'id = ?', [$row['id']]);
        return $row;
    }
}

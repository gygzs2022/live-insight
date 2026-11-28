<?php
/**
 * 网页安装向导的后端逻辑（v1.3.1）。
 *
 * 为什么单独一套：安装时 app/config/config.php 还不存在，
 * app/bootstrap.php 会主动拦截并只显示「未初始化」页，所以向导不能依赖框架内核。
 * 这里只用原生 PDO + 少量文件操作，保证在「零配置」状态下也能跑起来。
 *
 * 安全约定：
 *  - 安装完成后写 storage/install.lock，向导立刻拒绝再次运行（即使没删掉文件）；
 *  - 只在 !isLocked() 时才允许进入任何写操作；
 *  - 口令策略与 app/Core/Security::checkPassword 保持一致（此处独立实现，避免依赖未初始化的内核）。
 */
declare(strict_types=1);

namespace App\Install;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class Installer
{
    public const MIN_PHP = '8.1.0';

    /** 密码最短长度，与 Security::PASSWORD_MIN 对齐。 */
    public const PASSWORD_MIN = 8;

    /** 存储目录里需要可写的子目录。 */
    public const STORAGE_DIRS = ['', 'logs', 'imports', 'exports', 'tmp', 'reports', 'uploads', 'locks', 'inbox'];

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function configPath(): string
    {
        return self::root() . '/app/config/config.php';
    }

    public static function configDir(): string
    {
        return self::root() . '/app/config';
    }

    public static function lockPath(): string
    {
        return self::root() . '/storage/install.lock';
    }

    public static function schemaPath(): string
    {
        return self::root() . '/database/schema.sql';
    }

    public static function isLocked(): bool
    {
        return is_file(self::lockPath());
    }

    /**
     * 安装锁的元信息。用来判断「是否刚刚装完」，只是为了让同一会话能看一眼完成页，
     * 超过窗口期（15 分钟）后连这个例外也失效。
     *
     * @return array{installed_at: ?string, channel: ?string, age: ?int}
     */
    public static function lockInfo(): array
    {
        $out = ['installed_at' => null, 'channel' => null, 'age' => null];
        if (!is_file(self::lockPath())) {
            return $out;
        }
        $raw = @file_get_contents(self::lockPath());
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($json)) {
            $out['installed_at'] = isset($json['installed_at']) ? (string) $json['installed_at'] : null;
            $out['channel'] = isset($json['channel']) ? (string) $json['channel'] : null;
        }
        if ($out['installed_at'] !== null) {
            $ts = strtotime($out['installed_at']);
            if ($ts !== false) {
                $out['age'] = max(0, time() - $ts);
            }
        }
        return $out;
    }

    /** 安装锁是否在「刚装完」的时间窗内（默认 15 分钟）。 */
    public static function justInstalled(int $windowSec = 900): bool
    {
        $info = self::lockInfo();
        return $info['age'] !== null && $info['age'] <= $windowSec;
    }

    public static function isConfigured(): bool
    {
        return is_file(self::configPath());
    }

    // ---------------------------------------------------------------- 环境体检

    /**
     * @return array{0: list<array{group: string, name: string, ok: bool, detail: string, blocker: bool}>, 1: int, 2: int}
     */
    public static function checks(): array
    {
        $rows = [];
        $add = static function (string $group, string $name, bool $ok, string $detail, bool $blocker = true) use (&$rows): void {
            $rows[] = ['group' => $group, 'name' => $name, 'ok' => $ok, 'detail' => $detail, 'blocker' => $blocker];
        };

        $add('运行环境', 'PHP 版本', version_compare(PHP_VERSION, self::MIN_PHP, '>='), PHP_VERSION . '（需要 ≥ ' . self::MIN_PHP . '）');
        $exts = [
            'pdo_mysql' => ['MySQL 驱动', true],
            'mbstring' => ['多字节字符串（中文字段）', true],
            'openssl' => ['加密（凭据 AES-256-GCM）', true],
            'json' => ['JSON', true],
            'session' => ['会话', true],
            'curl' => ['HTTP 客户端（官方接口同步）', false],
            'fileinfo' => ['上传类型校验', false],
            'zip' => ['Excel（.xlsx）导入', false],
        ];
        foreach ($exts as $ext => $meta) {
            [$label, $blocker] = $meta;
            $loaded = extension_loaded($ext);
            $add('运行环境', $label . '（' . $ext . '）', $loaded, $loaded ? '已启用' : '未启用，请在 php.ini 打开 extension=' . $ext, $blocker);
        }

        foreach (self::STORAGE_DIRS as $dir) {
            $path = self::root() . '/storage' . ($dir === '' ? '' : '/' . $dir);
            $exists = is_dir($path);
            $writable = $exists && is_writable($path);
            $label = 'storage' . ($dir === '' ? '/' : '/' . $dir . '/');
            $add('目录权限', $label, $exists && $writable, $exists ? ($writable ? '可写' : '不可写，请给 Web 用户写权限') : '目录不存在', $dir === '' || in_array($dir, ['logs', 'imports', 'exports', 'tmp'], true));
        }

        $cfgDir = self::configDir();
        $cfgWritable = is_dir($cfgDir) && is_writable($cfgDir);
        $add('目录权限', 'app/config/', $cfgWritable, $cfgWritable ? '可写（将写入 config.php）' : '不可写，安装需要在此生成 config.php');

        $schemaOk = is_file(self::schemaPath()) && is_readable(self::schemaPath());
        $add('安装包完整性', 'database/schema.sql', $schemaOk, $schemaOk ? '已找到建表脚本' : '缺失，安装包不完整');

        $sampleOk = is_file(self::configDir() . '/config.sample.php');
        $add('安装包完整性', 'app/config/config.sample.php', $sampleOk, $sampleOk ? '已找到配置模板' : '缺失，安装包不完整');

        $https = self::requestIsHttps();
        $add('安全提示', 'HTTPS', $https, $https ? '已启用' : '当前为 HTTP。生产环境请启用 HTTPS（Cookie 才会带 Secure）', false);

        if (self::isLocked()) {
            $add('安全提示', '安装锁', false, '检测到 storage/install.lock：系统已安装过，向导将拒绝执行', true);
        }

        $blockers = 0;
        $warns = 0;
        foreach ($rows as $row) {
            if (!$row['ok']) {
                $row['blocker'] ? $blockers++ : $warns++;
            }
        }
        return [$rows, $blockers, $warns];
    }

    public static function requestIsHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        return (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    // ---------------------------------------------------------------- 数据库

    public static function assertDbName(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new RuntimeException('数据库名只能包含字母、数字、下划线，长度 1–64。');
        }
        return $name;
    }

    /** 只连服务器、不选库；失败时抛可读异常。 */
    public static function connect(string $host, int $port, string $user, string $pass): PDO
    {
        if ($host === '') {
            throw new RuntimeException('请填写数据库主机（本机通常是 127.0.0.1）。');
        }
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('数据库端口应在 1–65535 之间（MySQL 默认 3306）。');
        }
        if ($user === '') {
            throw new RuntimeException('请填写数据库账号。');
        }
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
        try {
            return new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException(self::humanizePdoError($e, $host, $port), 0, $e);
        }
    }

    private static function humanizePdoError(PDOException $e, string $host, int $port): string
    {
        $msg = $e->getMessage();
        if (str_contains($msg, 'could not find driver')) {
            return '缺少 pdo_mysql 扩展：请在 php.ini 中启用 extension=pdo_mysql 并重启 Web 服务。';
        }
        $code = (int) ($e->errorInfo[1] ?? 0);
        if ($code === 1045) {
            return '数据库账号或口令不正确（MySQL 1045）。请确认账号是否允许从 127.0.0.1 登录。';
        }
        if ($code === 2002 || str_contains($msg, 'Connection refused')) {
            return '连不上 MySQL（' . $host . ':' . $port . '）：请确认服务已启动、端口正确、防火墙放行。';
        }
        if ($code === 1044 || $code === 1142) {
            return '该账号没有建库/建表权限：请让 DBA 授权，或改用 root 完成安装后再降权。';
        }
        return '数据库连接失败：' . $msg;
    }

    /** 建库（不存在则建），返回是否新建。 */
    public static function ensureDatabase(PDO $pdo, string $name): bool
    {
        $name = self::assertDbName($name);
        $exists = (bool) $pdo->query('SHOW DATABASES LIKE ' . $pdo->quote($name))->fetchColumn();
        if (!$exists) {
            $pdo->exec('CREATE DATABASE `' . $name . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
        }
        return !$exists;
    }

    /**
     * 执行建表脚本并记录迁移版本（schema.sql 已是最新结构）。
     *
     * @return array{tables: int, versions: list<string>}
     */
    public static function applySchema(PDO $pdo, string $dbName): array
    {
        $sql = (string) file_get_contents(self::schemaPath());
        $pdo->exec('USE `' . self::assertDbName($dbName) . '`');
        $pdo->exec($sql);

        $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();

        $versions = [];
        foreach (glob(self::root() . '/database/migrations/*.php') ?: [] as $file) {
            $migration = require $file;
            if (!is_array($migration) || !isset($migration['version'])) {
                continue;
            }
            $version = (string) $migration['version'];
            $versions[] = $version;
            $stmt = $pdo->prepare('INSERT IGNORE INTO schema_version (version, applied_at) VALUES (?, NOW())');
            $stmt->execute([$version]);
        }
        return ['tables' => $tables, 'versions' => $versions];
    }

    // ---------------------------------------------------------------- 配置

    /**
     * 写 app/config/config.php：随机密钥；若已有配置文件则沿用其中的密钥，避免已加密凭据失效。
     *
     * @param array{host: string, port: int, database: string, username: string, password: string} $db
     */
    public static function writeConfig(array $db): string
    {
        $samplePath = self::configDir() . '/config.sample.php';
        if (!is_file($samplePath)) {
            throw new RuntimeException('缺少 app/config/config.sample.php，安装包不完整。');
        }
        $cfg = require $samplePath;
        if (!is_array($cfg)) {
            throw new RuntimeException('配置模板格式不正确。');
        }

        $old = [];
        if (is_file(self::configPath())) {
            $loaded = require self::configPath();
            if (is_array($loaded)) {
                $old = $loaded;
            }
        }
        $reuseKey = (string) ($old['security']['secret_key'] ?? '');
        $reusePepper = (string) ($old['security']['token_pepper'] ?? '');

        $cfg['db'] = [
            'host' => $db['host'],
            'port' => (int) $db['port'],
            'database' => $db['database'],
            'username' => $db['username'],
            'password' => $db['password'],
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_general_ci',
        ];
        $cfg['security']['secret_key'] = $reuseKey !== '' && $reuseKey !== 'CHANGE-ME-RANDOM-32-BYTES'
            ? $reuseKey
            : base64_encode(random_bytes(32));
        $cfg['security']['token_pepper'] = $reusePepper !== '' && $reusePepper !== 'CHANGE-ME-RANDOM-32-BYTES'
            ? $reusePepper
            : base64_encode(random_bytes(24));
        $cfg['app']['debug'] = false;
        if (isset($old['ai']) && is_array($old['ai'])) {
            $cfg['ai'] = array_merge((array) ($cfg['ai'] ?? []), $old['ai']);
        }

        $php = "<?php\n/**\n * 本文件由网页安装向导生成（" . date('Y-m-d H:i:s') . "）。\n * 含密钥与数据库口令：请勿提交到版本库，也不要放进 Web 根。\n */\nreturn "
            . var_export($cfg, true) . ";\n";
        if (@file_put_contents(self::configPath(), $php, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 app/config/config.php，请检查 app/config 目录权限。');
        }
        @chmod(self::configPath(), 0600);
        return self::configPath();
    }

    // ---------------------------------------------------------------- 账号与默认数据

    /** 与 Security::checkPassword 同规则；通过返回 null，否则返回可读原因。 */
    public static function passwordError(string $password, string $username): ?string
    {
        $len = self::length($password);
        if ($len < self::PASSWORD_MIN) {
            return '口令至少 ' . self::PASSWORD_MIN . ' 位。';
        }
        if ($len > 72) {
            return '口令不要超过 72 位。';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            return '口令需同时包含字母和数字。';
        }
        if (preg_match('/^(.)\1+$/u', $password)) {
            return '口令不能是同一个字符重复。';
        }
        $weak = ['123456', '12345678', 'password', 'admin', 'admin123', 'qwerty', '111111', 'abc123', 'iloveyou', '000000', '666666', '888888'];
        $lower = strtolower($password);
        foreach ($weak as $w) {
            if (str_contains($lower, $w)) {
                return '口令包含常见弱口令片段（' . $w . '），请换一个。';
            }
        }
        $user = strtolower(trim($username));
        if ($user !== '' && strlen($user) >= 3 && str_contains($lower, $user)) {
            return '口令不能包含账号名。';
        }
        return null;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? (int) mb_strlen($value, 'UTF-8') : strlen($value);
    }

    public static function randomPassword(int $length = 14): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*-_=+'];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        shuffle($chars);
        return implode('', array_slice($chars, 0, $length));
    }

    /**
     * 创建或更新管理员账号。
     *
     * @return array{created: bool, username: string}
     */
    public static function createAdmin(PDO $pdo, string $username, string $password, string $display, bool $forceChange): array
    {
        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            throw new RuntimeException('账号需为 3–32 位字母、数字、点、下划线或短横线。');
        }
        $bad = self::passwordError($password, $username);
        if ($bad !== null) {
            throw new RuntimeException('管理员口令不合格：' . $bad);
        }
        $display = trim($display) === '' ? '系统管理员' : trim($display);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $now = date('Y-m-d H:i:s');

        $stmt = $pdo->prepare('SELECT id FROM app_user WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            $upd = $pdo->prepare('UPDATE app_user SET password_hash = ?, display_name = ?, role = "admin", status = 1, must_change_password = ? WHERE id = ?');
            $upd->execute([$hash, $display, $forceChange ? 1 : 0, (int) $id]);
            return ['created' => false, 'username' => $username];
        }

        $ins = $pdo->prepare('INSERT INTO app_user (username, password_hash, display_name, role, status, must_change_password, created_at) VALUES (?, ?, ?, "admin", 1, ?, ?)');
        $ins->execute([$username, $hash, $display, $forceChange ? 1 : 0, $now]);
        return ['created' => true, 'username' => $username];
    }

    /** 默认告警规则 + 基础设置（与 bin/install.php 保持一致，幂等）。 */
    public static function seedDefaults(PDO $pdo): array
    {
        $rules = [
            ['在线人数断崖下跌', 'online_viewers', 'drop_pct', 35, 5, 'bad'],
            ['平均在线低于 3000 人', 'online_viewers', 'lt', 3000, 0, 'warn'],
            ['转化率低于 6%', 'conversion_rate', 'lt', 6, 0, 'warn'],
            ['成交额低于 150000 元', 'gmv', 'lt', 150000, 0, 'warn'],
            ['人均停留低于 150 秒', 'avg_stay_sec', 'lt', 150, 0, 'warn'],
        ];
        $count = 0;
        foreach ($rules as [$name, $metric, $op, $threshold, $window, $level]) {
            $stmt = $pdo->prepare('SELECT id FROM alert_rule WHERE name = ? LIMIT 1');
            $stmt->execute([$name]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                $upd = $pdo->prepare('UPDATE alert_rule SET metric = ?, op = ?, threshold = ?, window_min = ?, level = ?, enabled = 1 WHERE id = ?');
                $upd->execute([$metric, $op, $threshold, $window, $level, (int) $id]);
            } else {
                $ins = $pdo->prepare('INSERT INTO alert_rule (name, metric, op, threshold, window_min, level, channel, enabled) VALUES (?, ?, ?, ?, ?, ?, "panel", 1)');
                $ins->execute([$name, $metric, $op, $threshold, $window, $level]);
            }
            $count++;
        }

        $settings = [
            ['app.name', '直播访客行为数据挖掘与趋势研判系统', 0],
            ['ai.provider', 'openai_compatible', 0],
            ['ai.base_url', 'https://api.deepseek.com/v1', 0],
            ['ai.model', 'deepseek-chat', 0],
            ['ai.temperature', '0.3', 0],
            ['ai.max_tokens', '2000', 0],
            ['ai.enabled', '1', 0],
        ];
        foreach ($settings as [$key, $value, $secret]) {
            $stmt = $pdo->prepare('SELECT sk FROM app_setting WHERE sk = ? LIMIT 1');
            $stmt->execute([$key]);
            if ($stmt->fetchColumn() !== false) {
                continue;
            }
            $ins = $pdo->prepare('INSERT INTO app_setting (sk, sv, is_secret, updated_at) VALUES (?, ?, ?, ?)');
            $ins->execute([$key, $value, $secret, date('Y-m-d H:i:s')]);
        }

        return ['rules' => $count, 'settings' => count($settings)];
    }

    // ---------------------------------------------------------------- 安装锁与自毁

    /** 写安装锁：此后向导拒绝再运行（即使安装文件没删掉）。 */
    public static function finish(string $channel = 'web'): string
    {
        $path = self::lockPath();
        @mkdir(dirname($path), 0775, true);
        $body = json_encode([
            'installed_at' => date('c'),
            'channel' => $channel,
            'php' => PHP_VERSION,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (@file_put_contents($path, (string) $body, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 storage/install.lock，请检查 storage 目录权限。');
        }
        @chmod($path, 0644);
        return $path;
    }

    /**
     * 删除安装脚本：先 unlink，失败则改名移入 storage/tmp（Windows 下运行中的文件常被占用）。
     *
     * @return array{ok: bool, message: string}
     */
    public static function selfDestruct(): array
    {
        $file = self::root() . '/public/install.php';
        if (!is_file($file)) {
            return ['ok' => true, 'message' => '安装文件已不存在（可能已删除）。'];
        }
        if (@unlink($file)) {
            return ['ok' => true, 'message' => '安装脚本 public/install.php 已删除。'];
        }
        $trash = self::root() . '/storage/tmp/install.php.removed-' . date('YmdHis');
        if (@rename($file, $trash)) {
            return ['ok' => true, 'message' => '安装脚本已移出 Web 目录：storage/tmp/' . basename($trash) . '（可随后手动删除）。'];
        }
        return ['ok' => false, 'message' => '无法自动删除 public/install.php（文件被占用或权限不足）。请手动删除该文件；在此之前向导也会因 storage/install.lock 拒绝再次运行。'];
    }

    /** 安装完成后清一次会话，避免残留安装态。 */
    public static function cleanupSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            @session_destroy();
        }
    }

    /** 安装完成后的自检（只读）。 */
    public static function postChecks(PDO $pdo): array
    {
        $out = [];
        $out[] = ['name' => '数据表数量', 'ok' => true, 'detail' => (string) (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() . ' 张'];
        $out[] = ['name' => '启用管理员', 'ok' => ((int) $pdo->query('SELECT COUNT(*) FROM app_user WHERE role = "admin" AND status = 1')->fetchColumn()) > 0, 'detail' => '至少一名'];
        $out[] = ['name' => '默认告警规则', 'ok' => true, 'detail' => (string) (int) $pdo->query('SELECT COUNT(*) FROM alert_rule')->fetchColumn() . ' 条'];
        $out[] = ['name' => '默认设置', 'ok' => true, 'detail' => (string) (int) $pdo->query('SELECT COUNT(*) FROM app_setting')->fetchColumn() . ' 项'];
        $out[] = ['name' => '配置文件权限', 'ok' => substr(sprintf('%o', (int) @fileperms(self::configPath())), -3) === '600', 'detail' => '期望 600'];
        $out[] = ['name' => '安装锁', 'ok' => self::isLocked(), 'detail' => self::isLocked() ? '存在' : '缺失'];
        return $out;
    }

    /** 用一个已连接到目标库的 PDO 打开指定库（安装最后步骤复用）。 */
    public static function useDatabase(PDO $pdo, string $dbName): void
    {
        try {
            $pdo->exec('USE `' . self::assertDbName($dbName) . '`');
        } catch (Throwable $e) {
            throw new RuntimeException('无法切换到数据库 ' . mysqlQuoteSafe($dbName) . '：' . $e->getMessage(), 0, $e);
        }
    }
}

/** 仅用于错误文案里安全展示库名（不拼进 SQL）。 */
function mysqlQuoteSafe(string $name): string
{
    return preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '';
}

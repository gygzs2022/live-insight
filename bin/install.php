<?php
declare(strict_types=1);

/**
 * 安装程序（CLI）。
 *
 *   php bin/install.php                 交互式安装：询问数据库信息、生成配置、建表、建管理员
 *   php bin/install.php --demo          额外导入演示场次（仅演示环境：默认不导入任何模拟数据）
 *   php bin/install.php --reset --yes   清空重建（危险，必须先备份）
 *   php bin/install.php --selfcheck     只做体检，不改任何数据
 *
 * 非交互常用参数：
 *   --db-host=127.0.0.1 --db-port=3306 --db-name=live_insight --db-user=live --db-pass=secret
 *   --admin-user=admin --admin-pass=YourPass123 --no-demo-accounts
 *
 * 退出码：0 成功；1 数据库连接失败；2 参数错误；3 数据库权限不足；4 结构执行失败；5 配置写入失败。
 */

define('APP_INSTALL_MODE', true);
require __DIR__ . '/../app/bootstrap.php';

use App\Core\Crypto;
use App\Core\Db;
use App\Core\Log;
use App\Core\Security;
use App\Services\Ai\AiService;
use App\Services\AlertEngine;
use App\Services\Analytics\Anomaly;
use App\Services\Analytics\Cleaner;
use App\Services\Analytics\Clusterer;
use App\Services\Analytics\Correlation;
use App\Services\Analytics\Features;
use App\Services\Analytics\Forecaster;
use App\Services\Analytics\Funnel;
use App\Services\Analytics\PeakFinder;
use App\Services\Analytics\Regression;
use App\Services\Analytics\Segmenter;
use App\Services\Collector\MockCollector;
use App\Services\SessionIngestor;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// ---------------------------------------------------------------- 输出工具
function out(string $msg, string $level = 'i'): void
{
    $tag = ['i' => '  •', 'ok' => '  ✔', 'warn' => '  !', 'bad' => '  ✘', 'h' => ''][$level] ?? '  •';
    fwrite(STDOUT, $tag . ' ' . $msg . PHP_EOL);
}

function section(string $title): void
{
    fwrite(STDOUT, PHP_EOL . '── ' . $title . ' ' . str_repeat('─', max(4, 62 - mb_strlen($title))) . PHP_EOL);
}

/** 读取一行输入；非交互环境返回默认值 */
function ask(string $question, string $default = '', bool $secret = false): string
{
    $interactive = function_exists('stream_isatty') && @stream_isatty(STDIN);
    if (!$interactive) {
        return $default;
    }
    $suffix = $default !== '' ? ' [' . ($secret && $default !== '' ? '已隐藏' : $default) . ']' : '';
    fwrite(STDOUT, $question . $suffix . '：');
    if ($secret) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    $line = fgets(STDIN);
    if ($secret) {
        @shell_exec('stty echo 2>/dev/null');
        fwrite(STDOUT, PHP_EOL);
    }
    $line = $line === false ? '' : trim($line);
    return $line === '' ? $default : $line;
}

function flag(array $args, string $name): ?string
{
    foreach ($args as $a) {
        if (strpos($a, '--' . $name . '=') === 0) {
            return substr($a, strlen($name) + 3);
        }
        if ($a === '--' . $name) {
            return '';
        }
    }
    return null;
}

function hasFlag(array $args, string $name): bool
{
    return in_array('--' . $name, $args, true);
}

$args = array_slice($argv, 1);
$configFile = APP_PATH . '/config/config.php';

fwrite(STDOUT, PHP_EOL . '直播访客行为数据挖掘与趋势研判系统 · 安装程序 v' . APP_VERSION . PHP_EOL);
out('PHP ' . PHP_VERSION . ' · ' . PHP_BINARY . ' · ini ' . (php_ini_loaded_file() ?: '无'));

// ---------------------------------------------------------------- 体检模式
if (hasFlag($args, 'selfcheck')) {
    $ok = true;
    section('环境');
    out('PHP ' . PHP_VERSION, 'ok');
    foreach (['pdo_mysql', 'mbstring', 'openssl', 'json', 'curl'] as $ext) {
        if (extension_loaded($ext)) {
            out('扩展 ' . $ext, 'ok');
        } else {
            out('缺少扩展 ' . $ext . '（官方接口通道需要 curl）', $ext === 'curl' ? 'warn' : 'bad');
            $ok = $ok && $ext === 'curl';
        }
    }
    section('配置');
    if (is_file($configFile)) {
        out('app/config/config.php 存在', 'ok');
        $cfg = require $configFile;
        if (!empty($cfg['app']['debug'])) {
            out('app.debug 为 true，生产环境应关闭', 'warn');
        }
        if (($cfg['security']['secret_key'] ?? '') === 'CHANGE-ME-RANDOM-32-BYTES' || ($cfg['security']['secret_key'] ?? '') === '') {
            out('security.secret_key 仍是占位值，凭据加密不可用', 'bad');
            $ok = false;
        } else {
            out('security.secret_key 已设置', 'ok');
        }
    } else {
        out('缺少 app/config/config.php，请先运行 php bin/install.php', 'bad');
        $ok = false;
    }
    section('目录');
    foreach (['logs', 'imports', 'exports', 'inbox', 'locks', 'reports', 'uploads'] as $dir) {
        $path = STORAGE_PATH . '/' . $dir;
        if (!is_dir($path)) {
            out('缺少 storage/' . $dir . '（安装程序会创建）', 'warn');
            continue;
        }
        if (!is_writable($path)) {
            out('storage/' . $dir . ' 不可写：Linux 执行 chmod -R 775 storage && chown -R www-data:www-data storage', 'bad');
            $ok = false;
        } else {
            out('storage/' . $dir . ' 可写', 'ok');
        }
    }
    if (is_file($configFile)) {
        section('数据库');
        try {
            $cfg = require $configFile;
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cfg['db']['host'], $cfg['db']['port'], $cfg['db']['database'], $cfg['db']['charset'] ?? 'utf8mb4');
            $pdo = new PDO($dsn, $cfg['db']['username'], $cfg['db']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            out('连接成功 ' . $cfg['db']['host'] . ':' . $cfg['db']['port'] . '/' . $cfg['db']['database'], 'ok');
            $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
            out('数据表 ' . $tables . ' 张', $tables > 0 ? 'ok' : 'warn');
            if ($tables > 0) {
                $users = (int) $pdo->query('SELECT COUNT(*) FROM app_user')->fetchColumn();
                $sessions = (int) $pdo->query('SELECT COUNT(*) FROM live_session')->fetchColumn();
                out('账号 ' . $users . ' 个，场次 ' . $sessions . ' 个', 'ok');
            }
        } catch (Throwable $e) {
            out('数据库不可用：' . $e->getMessage(), 'bad');
            $ok = false;
        }
    }
    fwrite(STDOUT, PHP_EOL . ($ok ? '体检通过。' : '存在问题，请按上面的提示处理。') . PHP_EOL);
    exit($ok ? 0 : 1);
}

// ---------------------------------------------------------------- 参数与交互
$reset = hasFlag($args, 'reset');
// 默认不导入任何演示/模拟数据：生产系统只接受真实数据。
// 想先看界面效果再加 --demo（仅演示环境使用，界面上的模拟通道仍保持关闭）。
$withDemo = hasFlag($args, 'demo');
$withDemoAccounts = !hasFlag($args, 'no-demo-accounts');

if ($reset) {
    if (!hasFlag($args, 'yes')) {
        fwrite(STDOUT, PHP_EOL . '--reset 会删除并重建全部数据表。' . PHP_EOL);
        $confirm = ask('确认清空数据库（输入库名确认）', '');
        if ($confirm === '') {
            fwrite(STDERR, '已取消。若要执行，请加 --reset --yes（并先做 mysqldump 备份）。' . PHP_EOL);
            exit(2);
        }
        out('请先用 mysqldump 备份；本次继续执行。', 'warn');
    } else {
        out('--reset --yes：将清空并重建数据表（请确保已有备份）', 'warn');
    }
}

$existingCfg = is_file($configFile) ? (require $configFile) : [];
$dbCfg = array_merge([
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'live_insight',
    'username' => 'root',
    'password' => '',
], (array) ($existingCfg['db'] ?? []));

$cliHost = flag($args, 'db-host');
$cliPort = flag($args, 'db-port');
$cliName = flag($args, 'db-name');
$cliUser = flag($args, 'db-user');
$cliPass = flag($args, 'db-pass');
$interactive = function_exists('stream_isatty') && @stream_isatty(STDIN);

if ($interactive) {
    section('数据库连接');
    $dbCfg['host'] = ask('MySQL 主机', (string) $dbCfg['host']);
    $dbCfg['port'] = (int) ask('MySQL 端口', (string) $dbCfg['port']);
    $dbCfg['database'] = ask('数据库名', (string) $dbCfg['database']);
    $dbCfg['username'] = ask('数据库账号', (string) $dbCfg['username']);
    $dbCfg['password'] = ask('数据库密码（留空表示无密码）', (string) $dbCfg['password'], true);
}
if ($cliHost !== null) { $dbCfg['host'] = $cliHost; }
if ($cliPort !== null) { $dbCfg['port'] = (int) $cliPort; }
if ($cliName !== null) { $dbCfg['database'] = $cliName; }
if ($cliUser !== null) { $dbCfg['username'] = $cliUser; }
if ($cliPass !== null) { $dbCfg['password'] = $cliPass; }

if ($dbCfg['database'] === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', (string) $dbCfg['database'])) {
    fwrite(STDERR, '[参数错误] 数据库名只能包含字母、数字、下划线。' . PHP_EOL);
    exit(2);
}

// ---------------------------------------------------------------- 写配置
if (!is_file($configFile) || hasFlag($args, 'write-config')) {
    section('生成配置');
    $sample = require APP_PATH . '/config/config.sample.php';
    $sample['db'] = [
        'host' => $dbCfg['host'],
        'port' => (int) $dbCfg['port'],
        'database' => $dbCfg['database'],
        'username' => $dbCfg['username'],
        'password' => $dbCfg['password'],
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
    ];
    $sample['security']['secret_key'] = base64_encode(random_bytes(32));
    $sample['security']['token_pepper'] = base64_encode(random_bytes(24));
    $sample['app']['debug'] = false;

    $export = var_export($sample, true);
    $php = "<?php\n/**\n * 本文件由 bin/install.php 生成（" . date('Y-m-d H:i:s') . "）。\n * 含密钥与数据库口令，请勿提交到版本库、勿放入 Web 根目录。\n */\nreturn " . $export . ";\n";
    if (@file_put_contents($configFile, $php, LOCK_EX) === false) {
        fwrite(STDERR, '[配置写入失败] 无法写入 ' . $configFile . '，请检查目录权限。' . PHP_EOL);
        exit(5);
    }
    @chmod($configFile, 0600);
    out('已生成 app/config/config.php（随机密钥、debug=false、权限 600）', 'ok');
    $GLOBALS['__config'] = require $configFile;
} else {
    out('沿用已有 app/config/config.php（如需重写加 --write-config）', 'i');
    $GLOBALS['__config'] = require $configFile;
    $dbCfg = array_merge($dbCfg, [
        'host' => $GLOBALS['__config']['db']['host'],
        'port' => (int) $GLOBALS['__config']['db']['port'],
        'database' => $GLOBALS['__config']['db']['database'],
        'username' => $GLOBALS['__config']['db']['username'],
        'password' => $GLOBALS['__config']['db']['password'],
    ]);
}

// 已有配置时，命令行 db 参数不得与配置冲突（否则会静默把数据写进另一个库）
if (is_file($configFile) && !hasFlag($args, 'write-config')) {
    $cfgDb = (array) (($GLOBALS['__config']['db']) ?? []);
    $conflicts = [];
    $pairs = [['host', $cliHost], ['port', $cliPort], ['database', $cliName], ['username', $cliUser], ['password', $cliPass]];
    foreach ($pairs as $pair) {
        [$key, $val] = $pair;
        if ($val === null) {
            continue;
        }
        $cur = (string) ($cfgDb[$key] ?? '');
        if ((string) $val !== $cur) {
            $mine = $key === 'password' ? '***' : (string) $val;
            $theirs = $key === 'password' ? '***' : $cur;
            $conflicts[] = '--db-' . ($key === 'database' ? 'name' : $key) . '=' . $mine . '（当前配置为 ' . $theirs . '）';
        }
    }
    if ($conflicts) {
        fwrite(STDERR, '[参数冲突] 已存在 app/config/config.php，以下参数与配置不一致：' . PHP_EOL);
        foreach ($conflicts as $line) {
            fwrite(STDERR, '  · ' . $line . PHP_EOL);
        }
        fwrite(STDERR, '确认要连参数指定的库，请加 --write-config 重写配置；否则去掉这些参数（或删掉 config.php 重新安装）。' . PHP_EOL);
        exit(2);
    }
}
// ---------------------------------------------------------------- 目录
section('目录');
foreach (['logs', 'imports', 'exports', 'inbox', 'locks', 'reports', 'uploads',
          'inbox/done', 'inbox/failed'] as $dir) {
    $path = STORAGE_PATH . '/' . $dir;
    if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
        out('无法创建 storage/' . $dir, 'bad');
    } elseif (!is_writable($path)) {
        out('storage/' . $dir . ' 不可写（Linux: chmod -R 775 storage && chown -R www-data:www-data storage）', 'bad');
    } else {
        out('storage/' . $dir, 'ok');
    }
}

// ---------------------------------------------------------------- 连接数据库
section('数据库');
$dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $dbCfg['host'], $dbCfg['port'], 'utf8mb4');
try {
    $pdo = new PDO($dsn, (string) $dbCfg['username'], (string) $dbCfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (Throwable $e) {
    $code = (int) ($e->errorInfo[1] ?? 0);
    fwrite(STDERR, PHP_EOL . '[数据库连接失败] 目标 ' . $dbCfg['host'] . ':' . $dbCfg['port'] . PHP_EOL);
    fwrite(STDERR, '  原始错误：' . $e->getMessage() . PHP_EOL);
    if (stripos($e->getMessage(), 'could not find driver') !== false) {
        fwrite(STDERR, '  原因：PHP 缺少 pdo_mysql 扩展。' . PHP_EOL
            . '  处理：Linux 执行 apt install php8.1-mysql / yum install php-mysql；Windows 在 php.ini 打开 extension=pdo_mysql 后重启。' . PHP_EOL);
        exit(1);
    }
    if ($code === 1045) {
        fwrite(STDERR, '  原因：账号或口令不正确。' . PHP_EOL
            . '  处理：先用 mysql -h ' . $dbCfg['host'] . ' -P ' . $dbCfg['port'] . ' -u ' . $dbCfg['username'] . ' -p 手工验证。' . PHP_EOL);
    } elseif ($code === 2002 || $code === 2005) {
        fwrite(STDERR, '  原因：MySQL 未启动或端口不对（MySQL 默认 3306，请确认实际端口）。' . PHP_EOL
            . '  处理：Windows 服务里启动 MySQL；Linux systemctl start mysql；确认端口 netstat -ano | grep ' . $dbCfg['port'] . PHP_EOL);
    }
    exit(1);
}
$dbName = (string) $dbCfg['database'];
try {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
    out('数据库 `' . $dbName . '` 就绪', 'ok');
} catch (Throwable $e) {
    $code = (int) ($e->errorInfo[1] ?? 0);
    fwrite(STDERR, PHP_EOL . '[数据库权限不足] ' . $e->getMessage() . PHP_EOL);
    if ($code === 1044 || $code === 1142) {
        fwrite(STDERR, '  原因：当前账号没有建库/建表权限（云数据库与虚拟主机常见）。' . PHP_EOL
            . '  处理 A：让有权限的账号执行下面两句 SQL，然后把库名填进 config.php 后重跑安装：' . PHP_EOL
            . "      CREATE DATABASE IF NOT EXISTS `{$dbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;" . PHP_EOL
            . "      GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, OPTIMIZE ON `{$dbName}`.* TO '{$dbCfg['username']}'@'%';" . PHP_EOL
            . '  处理 B：若服务商已建好库，把 config.php 的 database 改成该库名，并确保账号对该库有 DML 权限。' . PHP_EOL);
        exit(3);
    }
    exit(1);
}

section('建表');
if ($reset) {
    $pdo->exec("USE `{$dbName}`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    out('已清空旧数据表', 'warn');
}
$schemaPath = APP_ROOT . '/database/schema.sql';
if (!is_file($schemaPath)) {
    fwrite(STDERR, '[结构失败] 缺少 database/schema.sql，安装包不完整。' . PHP_EOL);
    exit(4);
}
try {
    $pdo->exec("USE `{$dbName}`");
    $pdo->exec((string) file_get_contents($schemaPath));
} catch (Throwable $e) {
    fwrite(STDERR, '[结构执行失败] ' . $e->getMessage() . PHP_EOL);
    exit(4);
}
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
out('数据表 ' . count($tables) . ' 张就绪', 'ok');

// ---------------------------------------------------------------- 管理员
section('账号');
$adminUser = (string) (flag($args, 'admin-user') ?: 'admin');
$adminPass = flag($args, 'admin-pass');
if ($adminPass === null || $adminPass === '') {
    if ($interactive) {
        $adminPass = ask('管理员初始口令（留空自动生成，首登需修改）', '', true);
    }
}
$generatedAdmin = '';
if ($adminPass === null || $adminPass === '') {
    $adminPass = Security::randomPassword(14);
    $generatedAdmin = $adminPass;
} else {
    $bad = Security::checkPassword((string) $adminPass, $adminUser);
    if ($bad !== null) {
        fwrite(STDERR, '[参数错误] 管理员口令不合格：' . $bad . PHP_EOL);
        exit(2);
    }
}
$exists = (int) Db::value('SELECT COUNT(*) FROM app_user WHERE username = ?', [$adminUser]);
if ($exists) {
    out('管理员 ' . $adminUser . ' 已存在，保持原口令不变', 'i');
} else {
    Db::insert('app_user', [
        'username' => $adminUser,
        'password_hash' => password_hash((string) $adminPass, PASSWORD_DEFAULT),
        'display_name' => '系统管理员',
        'role' => 'admin',
        'status' => 1,
        'must_change_password' => 1,
        'created_at' => date('Y-m-d H:i:s'),
    ]);
    out('管理员 ' . $adminUser . ' 已创建' . ($generatedAdmin !== '' ? '，初始口令（只显示这一次）：' . $generatedAdmin : '（首登需改密）'), 'ok');
}

if ($withDemoAccounts) {
    $demoAccounts = [
        ['supervisor', '操盘手主管', 'supervisor'],
        ['operator', '直播运营专员', 'operator'],
        ['analyst', '数据分析师', 'analyst'],
        ['viewer', '只读观察者', 'viewer'],
    ];
    $demoLines = [];
    foreach ($demoAccounts as [$username, $display, $role]) {
        if ((int) Db::value('SELECT COUNT(*) FROM app_user WHERE username = ?', [$username])) {
            continue;
        }
        $pwd = Security::randomPassword(12);
        Db::insert('app_user', [
            'username' => $username,
            'password_hash' => password_hash($pwd, PASSWORD_DEFAULT),
            'display_name' => $display,
            'role' => $role,
            'status' => 1,
            'must_change_password' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $demoLines[] = $username . ' / ' . $pwd . '（' . $display . '）';
    }
    if ($demoLines !== []) {
        out('演示角色账号（首登需改密，口令只显示这一次）：', 'ok');
        foreach ($demoLines as $line) {
            out($line, 'i');
        }
    }
}

// ---------------------------------------------------------------- 规则与设置
section('默认规则与设置');
$rules = [
    ['在线人数断崖下跌', 'online_viewers', 'drop_pct', 35, 5, 'bad'],
    ['平均在线低于 3000 人', 'online_viewers', 'lt', 3000, 0, 'warn'],
    ['转化率低于 6%', 'conversion_rate', 'lt', 6, 0, 'warn'],
    ['成交额低于 150000 元', 'gmv', 'lt', 150000, 0, 'warn'],
    ['人均停留低于 150 秒', 'avg_stay_sec', 'lt', 150, 0, 'warn'],
];
foreach ($rules as [$name, $metric, $op, $threshold, $window, $level]) {
    if ((int) Db::value('SELECT COUNT(*) FROM alert_rule WHERE name = ?', [$name])) {
        Db::update('alert_rule', ['metric' => $metric, 'op' => $op, 'threshold' => $threshold, 'window_min' => $window, 'level' => $level, 'enabled' => 1], 'name = ?', [$name]);
        continue;
    }
    Db::insert('alert_rule', [
        'name' => $name, 'metric' => $metric, 'op' => $op, 'threshold' => $threshold,
        'window_min' => $window, 'level' => $level, 'channel' => 'panel', 'enabled' => 1,
    ]);
}
out('告警规则 ' . count($rules) . ' 条', 'ok');

$settings = [
    ['app.name', '直播访客行为数据挖掘与趋势研判系统', 0],
    ['ai.provider', (string) (config('ai')['provider'] ?? 'openai_compatible'), 0],
    ['ai.base_url', (string) (config('ai')['base_url'] ?? 'https://api.deepseek.com/v1'), 0],
    ['ai.model', (string) (config('ai')['model'] ?? 'deepseek-chat'), 0],
    ['ai.temperature', '0.3', 0],
    ['ai.max_tokens', '2000', 0],
    ['ai.enabled', '1', 0],
];
foreach ($settings as [$k, $v, $secret]) {
    if ((int) Db::value('SELECT COUNT(*) FROM app_setting WHERE sk = ?', [$k])) {
        continue;
    }
    Db::insert('app_setting', ['sk' => $k, 'sv' => $v, 'is_secret' => $secret, 'updated_at' => date('Y-m-d H:i:s')]);
}
out('默认设置 ' . count($settings) . ' 项', 'ok');

// ---------------------------------------------------------------- 演示数据
if ($withDemo) {
    section('演示数据（模拟采集器，日期相对今天，不触碰平台）');
    $plan = [
        ['douyin', '73000000001', '示例美妆旗舰店', '主播A', '美妆护肤', 6, '19:30', 120, '精华专场'],
        ['douyin', '73000000001', '示例美妆旗舰店', '主播A', '美妆护肤', 5, '19:30', 130, '面霜专场'],
        ['douyin', '73000000001', '示例美妆旗舰店', '主播A', '美妆护肤', 4, '20:00', 120, '大促开门红'],
        ['douyin', '73000000001', '示例美妆旗舰店', '主播A', '美妆护肤', 3, '19:00', 150, '主推套装'],
        ['douyin', '73000000001', '示例美妆旗舰店', '主播A', '美妆护肤', 2, '19:30', 110, '返场·爆品补货'],
        ['kuaishou', 'ks_100088', '示例零食专场', '主播B', '食品饮料', 5, '20:00', 120, '零食大礼包'],
        ['kuaishou', 'ks_100088', '示例零食专场', '主播B', '食品饮料', 4, '20:00', 125, '坚果礼盒'],
        ['kuaishou', 'ks_100088', '示例零食专场', '主播B', '食品饮料', 3, '19:30', 140, '零食狂欢'],
        ['kuaishou', 'ks_100088', '示例零食专场', '主播B', '食品饮料', 2, '20:00', 115, '办公室囤货'],
        ['douyin', '73000000002', '示例户外旗舰店', '主播C', '运动户外', 6, '20:30', 100, '秋冬露营装备'],
        ['douyin', '73000000002', '示例户外旗舰店', '主播C', '运动户外', 4, '20:30', 105, '帐篷专场'],
        ['douyin', '73000000002', '示例户外旗舰店', '主播C', '运动户外', 2, '20:30', 95, '取暖炉专场'],
    ];
    $created = 0;
    $updated = 0;
    $failed = 0;
    foreach ($plan as $i => $p) {
        [$platform, $roomId, $roomName, $anchor, $category, $daysAgo, $start, $duration, $title] = $p;
        $date = date('Y-m-d', time() - $daysAgo * 86400);
        try {
            $payload = MockCollector::collect([
                'platform' => $platform, 'room_id' => $roomId, 'room_name' => $roomName,
                'anchor' => $anchor, 'category' => $category, 'seed' => 1000 + $i * 37,
                'date' => $date, 'start_time' => $start, 'duration' => $duration, 'title' => $title,
            ]);
            $res = SessionIngestor::ingest($payload, 'mock', ['note' => '安装演示数据']);
            $res['created'] ? $created++ : $updated++;
            $sid = (int) $res['session_id'];
            Cleaner::run($sid);
            Features::build($sid);
            Anomaly::detect($sid);
            PeakFinder::find($sid);
            Segmenter::run($sid);
            Funnel::run($sid);
            Correlation::run($sid);
            Clusterer::run($sid);
            $sess = Db::one('SELECT room_id FROM live_session WHERE id = ?', [$sid]);
            Regression::fit((int) $sess['room_id'], $sid);
            Forecaster::nextSession((int) $sess['room_id'], $sid);
            AlertEngine::evaluate($sid);
            // 预生成 AI 复盘（未配 Key 时走离线规则模式，约 50ms/场），
            // 这样首次登录就能看到结论卡，而不是空白占位。
            try {
                AiService::summarize($sid, 'standard', true, 0);
            } catch (Throwable $e) {
                Log::warn('install: 演示 AI 复盘生成失败 ' . $e->getMessage());
            }
            out(sprintf('%s %s《%s》%d 分钟 → 场次 #%d', platform_label($platform), $date, $title, $duration, $sid), 'ok');
        } catch (Throwable $e) {
            $failed++;
            out($platform . ' ' . $date . ' 导入失败：' . $e->getMessage(), 'warn');
        }
    }
    out("演示数据：新建 {$created} 场、复用 {$updated} 场、失败 {$failed} 场", 'ok');
}

// ---------------------------------------------------------------- 收尾
section('安装完成 · 自检');
$checks = 0;
$fail = 0;
$check = function (bool $ok, string $label) use (&$checks, &$fail): void {
    $checks++;
    if ($ok) {
        out($label, 'ok');
    } else {
        $fail++;
        out($label, 'bad');
    }
};
$check((int) Db::value('SELECT COUNT(*) FROM app_setting') > 0, '默认设置已写入');
$check((int) Db::value('SELECT COUNT(*) FROM app_user WHERE role = ?', ['admin']) >= 1, '存在管理员账号');
$check((int) Db::value('SELECT COUNT(*) FROM live_session') >= 0, '场次表可读');
$check(is_writable(STORAGE_PATH . '/logs'), '日志目录可写');
$check(Crypto::isConfigured(), '凭据加密密钥已配置');
$tableCount = (int) Db::value(
    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()'
);
$check($tableCount >= 20, '数据表 ' . $tableCount . ' 张');

// 安装锁：让网页安装向导（public/install.php）在 CLI 装完后一律拒绝运行。
try {
    \App\Install\Installer::finish('cli');
    $check(true, '安装锁已写入 storage/install.lock');
} catch (Throwable $e) {
    $check(false, '安装锁写入失败：' . $e->getMessage());
}

$sessions = (int) Db::value('SELECT COUNT(*) FROM live_session');
$facts = (int) Db::value('SELECT COUNT(*) FROM metric_fact');

fwrite(STDOUT, PHP_EOL . '── 启动与验收 ' . str_repeat('─', 48) . PHP_EOL);
out('启动（开发/内网试用）：php -S 127.0.0.1:8080 -t public', 'i');
out('生产部署：Web 根目录必须指向 ' . PUBLIC_PATH . '，并参考 deploy/nginx.conf.sample 或 public/.htaccess', 'i');
out('健康检查：curl http://127.0.0.1:8080/api/v1/health → 期望 "ok":true,"db":"up"', 'i');
out('登录：' . $adminUser . ($generatedAdmin !== '' ? '（初始口令见上方，仅显示一次）' : '（请用你设置的口令）') . ' → 首次登录会要求修改口令', 'i');
out('场次 ' . $sessions . ' 个，分钟级记录 ' . $facts . ' 行', 'i');
out('下一步：① 系统设置里填写 AI Key（不填则用离线规则模式）② 数据接入页导入 CSV ③ 数据源页填写抖音/快手开放平台凭据', 'i');
fwrite(STDOUT, PHP_EOL . '安装脚本退出（自检 ' . ($checks - $fail) . '/' . $checks . ' 通过）。' . PHP_EOL);
exit($fail === 0 ? 0 : 1);

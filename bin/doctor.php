#!/usr/bin/env php
<?php
/**
 * 环境体检：部署前 / 出问题时的第一诊断工具。
 *
 *   php bin/doctor.php            体检（只读，不改任何文件）
 *   php bin/doctor.php --verbose  输出更多细节
 *
 * 退出码：0 全部通过；1 有告警；2 有阻断项。
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_INSTALL_MODE', true);

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

$verbose = in_array('--verbose', $argv ?? [], true);
$errors = 0;
$warns = 0;

function d_line(string $level, string $title, string $detail = ''): void
{
    $marks = ['ok' => '✔', 'warn' => '!', 'bad' => '✖', 'info' => '·'];
    $mark = $marks[$level] ?? '·';
    $suffix = $detail !== '' ? '  ' . $detail : '';
    echo '  ' . $mark . ' ' . $title . $suffix . PHP_EOL;
}

function d_section(string $name): void
{
    echo PHP_EOL . '── ' . $name . ' ' . str_repeat('─', max(2, 46 - mb_strlen($name))) . PHP_EOL;
}

d_section('运行环境');
$phpOk = version_compare(PHP_VERSION, '8.1.0', '>=');
d_line($phpOk ? 'ok' : 'bad', 'PHP 版本', PHP_VERSION . ($phpOk ? '' : '（需要 ≥ 8.1）'));
if (!$phpOk) {
    $errors++;
}
d_line('info', 'SAPI / OS', PHP_SAPI . ' / ' . PHP_OS_FAMILY);
d_line(ini_get('display_errors') ? 'warn' : 'ok', 'display_errors', ini_get('display_errors') ? '开启（生产环境应关闭）' : '关闭');
if (ini_get('display_errors')) {
    $warns++;
}
d_line(ini_get('expose_php') ? 'warn' : 'ok', 'expose_php', ini_get('expose_php') ? '开启（建议 php.ini 设 expose_php=Off）' : '关闭');
if (ini_get('expose_php')) {
    $warns++;
}
d_line('info', '时区', date_default_timezone_get() . ' / ' . date('Y-m-d H:i:s'));

d_section('PHP 扩展');
$extensions = [
    'pdo_mysql' => '数据库驱动（必需）',
    'mbstring' => '中文处理（必需）',
    'openssl' => '凭据加密（必需）',
    'json' => 'JSON（必需）',
    'session' => '会话（必需）',
    'curl' => '官方接口调用（必需）',
    'zip' => 'Excel（.xlsx）报表导入（推荐）',
    'fileinfo' => '上传类型校验（推荐）',
];
foreach ($extensions as $ext => $why) {
    $loaded = extension_loaded($ext);
    $required = strpos($why, '必需') !== false;
    if (!$loaded && $required) {
        $errors++;
        d_line('bad', 'ext-' . $ext, '未加载 —— ' . $why);
    } elseif (!$loaded) {
        $warns++;
        d_line('warn', 'ext-' . $ext, '未加载 —— ' . $why);
    } else {
        d_line('ok', 'ext-' . $ext, $why);
    }
}

d_section('配置文件');
$configPath = APP_PATH . '/config/config.php';
if (!is_file($configPath)) {
    $errors++;
    d_line('bad', 'app/config/config.php', '不存在 —— 先执行 php bin/install.php');
} else {
    $perm = substr(sprintf('%o', fileperms($configPath)), -4);
    $permOk = in_array($perm, ['0600', '0640', '0644'], true);
    d_line($permOk ? 'ok' : 'warn', 'app/config/config.php', '权限 ' . $perm . (in_array($perm, ['0644'], true) ? '（建议 0600/0640）' : ''));
    if (!$permOk) {
        $warns++;
    }
    $cfg = $GLOBALS['__config'] ?? [];
    $secret = (string) ($cfg['security']['secret_key'] ?? '');
    if ($secret === '' || strlen($secret) < 32 || strpos($secret, 'CHANGE-ME') !== false) {
        $errors++;
        d_line('bad', 'security.secret_key', '缺失或仍是占位值 —— 用 install 重新生成');
    } else {
        d_line('ok', 'security.secret_key', '已配置（' . strlen($secret) . ' 字符）');
    }
    $pepper = (string) ($cfg['security']['token_pepper'] ?? '');
    if ($pepper === '') {
        $warns++;
        d_line('warn', 'security.token_pepper', '未设置 —— 将回退用 secret_key，建议在 config.php 加一项');
    } else {
        d_line('ok', 'security.token_pepper', '已配置');
    }
    $debug = !empty($cfg['app']['debug']);
    d_line($debug ? 'warn' : 'ok', 'app.debug', $debug ? '开启（仅限本机调试，生产应关闭）' : '关闭');
    if ($debug) {
        $warns++;
    }
    if (App\Core\Crypto::isConfigured()) {
        d_line('ok', '凭据加密', '可用（AES-256-GCM）');
    } else {
        $errors++;
        d_line('bad', '凭据加密', '不可用 —— secret_key 缺失，无法保存平台凭据');
    }
    $db = $cfg['db'] ?? [];
    d_line('info', '数据库', sprintf('%s:%s/%s', $db['host'] ?? '?', $db['port'] ?? '?', $db['database'] ?? '?'));
}

d_section('目录与权限');
foreach ([
    'storage' => 'storage',
    'storage/logs' => '日志',
    'storage/imports' => '导入缓存',
    'storage/exports' => '导出文件',
    'storage/tmp' => '临时文件',
] as $rel => $label) {
    $dir = APP_ROOT . '/' . $rel;
    if (!is_dir($dir)) {
        $errors++;
        d_line('bad', $label, $rel . ' 不存在');
        continue;
    }
    if (!is_writable($dir)) {
        $errors++;
        d_line('bad', $label, $rel . ' 不可写');
        continue;
    }
    d_line('ok', $label, $rel . ' 可写');
}
$sessionPath = (string) ini_get('session.save_path');
if ($sessionPath !== '' && is_dir($sessionPath) && !is_writable($sessionPath)) {
    $errors++;
    d_line('bad', 'session.save_path', $sessionPath . ' 不可写');
} else {
    d_line('ok', 'session.save_path', $sessionPath !== '' ? $sessionPath : '系统默认');
}

d_section('数据库');
if (!is_file(APP_PATH . '/config/config.php')) {
    d_line('info', '数据库', '尚未安装：运行 php bin/install.php 后本项才会检查');
    $pdo = null;
} else {
    try {
        $pdo = App\Core\Db::pdo();
        d_line('ok', '连接', '成功');
    $tables = ['app_user', 'live_room', 'live_session', 'metric_fact', 'alert_rule', 'ai_summary', 'schema_version'];
    $missing = [];
    foreach ($tables as $t) {
        if (!App\Core\Db::tableExists($t)) {
            $missing[] = $t;
        }
    }
    if ($missing !== []) {
        $errors++;
        d_line('bad', '数据表', '缺失：' . implode('、', $missing) . ' —— 执行 php bin/upgrade.php 或 install');
    } else {
        d_line('ok', '数据表', '核心表齐全');
    }
    $version = App\Core\Db::value('SELECT version FROM schema_version ORDER BY applied_at DESC LIMIT 1');
    d_line('info', '结构版本', $version !== null ? (string) $version : '未记录（执行 php bin/upgrade.php）');
    $sessions = (int) App\Core\Db::value('SELECT COUNT(*) FROM live_session WHERE deleted_at IS NULL');
    $rooms = (int) App\Core\Db::value('SELECT COUNT(*) FROM live_room');
    $facts = (int) App\Core\Db::value('SELECT COUNT(*) FROM metric_fact');
    d_line('info', '数据量', sprintf('%d 场 / %d 直播间 / %d 分钟事实', $sessions, $rooms, $facts));
    $admins = (int) App\Core\Db::value("SELECT COUNT(*) FROM app_user WHERE role = 'admin' AND status = 1");
    if ($admins === 0) {
        $errors++;
        d_line('bad', '管理员账号', '没有启用的管理员');
    } else {
        d_line('ok', '管理员账号', $admins . ' 个启用');
    }
    $mustChange = (int) App\Core\Db::value('SELECT COUNT(*) FROM app_user WHERE must_change_password = 1');
    if ($mustChange > 0) {
        $warns++;
        d_line('warn', '待改密账号', $mustChange . ' 个（首次登录会强制修改口令）');
    }
    $plainTokens = 0;
    if (App\Core\Db::tableExists('api_token')) {
        $plainTokens = (int) App\Core\Db::value('SELECT COUNT(*) FROM api_token WHERE token_hash NOT LIKE "%" AND LENGTH(token_hash) < 32');
    }
    if ($plainTokens > 0) {
        $errors++;
        d_line('bad', 'API 令牌存储', $plainTokens . ' 条疑似明文令牌 —— 立刻作废重发');
    }
} catch (\Throwable $e) {
    $errors++;
    d_line('bad', '连接', '失败：' . $e->getMessage());
}
}

d_section('Web 暴露面');
// CLI 下 $_SERVER['DOCUMENT_ROOT'] 不可靠，改为探测「项目根是否被直接当作文档根」：
// 若根目录存在 index.php（单入口只在 public/ 下），说明根目录可能被 Web 直接暴露。
if (is_file(APP_ROOT . '/index.php')) {
    $errors++;
    d_line('bad', '根目录 index.php', '存在 —— 文档根必须指向 public/，否则 app/、storage/ 会被下载');
} else {
    d_line('ok', '文档根约定', '项目根无入口文件，文档根应为 public/');
}
$htaccess = PUBLIC_PATH . '/.htaccess';
d_line(is_file($htaccess) ? 'ok' : 'warn', 'public/.htaccess', is_file($htaccess) ? '存在' : '缺失（Apache 部署建议保留）');
if (!is_file($htaccess)) {
    $warns++;
}
$https = App\Core\Security::isHttps();
d_line($https ? 'ok' : 'warn', 'HTTPS', $https ? '已启用' : '未启用（生产环境务必开启，Cookie 才会带 Secure）');
if (!$https) {
    $warns++;
}
// 网页安装向导：文件应在上线后删除；即使没删，安装锁也会拒绝执行。
$installFile = PUBLIC_PATH . '/install.php';
$installLock = STORAGE_PATH . '/install.lock';
if (is_file($installFile)) {
    if (is_file($installLock)) {
        d_line('warn', 'public/install.php', '仍存在（安装锁已生效，向导会返回 403）——建议删除该文件');
        $warns++;
    } else {
        $errors++;
        d_line('bad', 'public/install.php 与安装锁', 'install.php 存在但缺少 storage/install.lock —— 安装向导可被再次访问，请立即运行安装或删除 install.php');
    }
} else {
    d_line('ok', 'public/install.php', '已删除');
}

d_section('可选组件');
d_line(App\Core\Security::isHttps() ? 'ok' : 'info', 'HSTS', $https ? '已随响应下发' : '仅 HTTPS 下有效');
$ai = ai_config();
$aiKey = (string) ($ai['api_key'] ?? '');
d_line($aiKey !== '' ? 'ok' : 'info', 'AI 接口', $aiKey !== '' ? '已配置 Key（' . ($ai['model'] ?? '?') . '）' : '未配置 Key —— 使用离线规则模式，功能不受影响');

echo PHP_EOL;
if ($errors > 0) {
    echo '体检结果：' . $errors . ' 项阻断、' . $warns . ' 项告警。请先处理阻断项，参考 docs/INSTALL.md。' . PHP_EOL;
    exit(2);
}
if ($warns > 0) {
    echo '体检结果：全部阻断项通过，' . $warns . ' 项告警（可接受但建议处理）。' . PHP_EOL;
    exit(1);
}
echo '体检结果：全部通过，可以对外提供服务。' . PHP_EOL;
exit(0);

<?php
/**
 * 应用引导：环境守卫 → 配置 → 错误处理 → 安全头 → 会话。
 *
 * 设计要点：
 * 1) 任何缺依赖/缺配置的情况都必须给出「可行动的下一步」，并且 CLI 用非 0 退出码；
 * 2) 安装器（bin/install.php）与体检器（bin/doctor.php）需要在本文件之前自己判断配置，
 *    因此本文件提供 APP_INSTALL_MODE 开关供它们跳过「缺配置即退出」的分支。
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_PATH', APP_ROOT . '/app');
define('STORAGE_PATH', APP_ROOT . '/storage');
define('PUBLIC_PATH', APP_ROOT . '/public');
define('APP_VERSION', '1.3.1');

spl_autoload_register(function (string $class): void {
    if (strpos($class, 'App\\') !== 0) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, 4));
    $file = APP_PATH . '/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// ---------------------------------------------------------------- 环境守卫
$__isCli = PHP_SAPI === 'cli';
$__installMode = defined('APP_INSTALL_MODE') && APP_INSTALL_MODE === true;

$__requirements = [
    'pdo_mysql' => 'MySQL 数据库驱动（Debian/Ubuntu: apt install php-mysql；Windows: php.ini 打开 extension=pdo_mysql）',
    'mbstring'  => '多字节字符串（apt install php-mbstring；php.ini 打开 extension=mbstring）',
    'openssl'   => '加密与 HTTPS 客户端（php.ini 打开 extension=openssl）',
    'json'      => 'JSON 扩展（PHP 8 通常内置）',
    'session'   => '会话支持（PHP 默认启用）',
];
$__missing = [];
if (PHP_VERSION_ID < 80100) {
    $__missing[] = 'PHP 版本 ' . PHP_VERSION . '，需要 8.1 及以上';
}
$__missingExt = [];
foreach ($__requirements as $__ext => $__hint) {
    if (!extension_loaded($__ext)) {
        $__missingExt[$__ext] = $__hint;
    }
}
if ($__missingExt !== []) {
    $__missing[] = '缺少 PHP 扩展：' . implode('、', array_keys($__missingExt));
}
if ($__missing !== []) {
    if ($__isCli) {
        fwrite(STDERR, "[环境不满足] " . implode('；', $__missing) . "\n");
        foreach ($__missingExt as $__ext => $__hint) {
            fwrite(STDERR, "  - {$__ext}：{$__hint}\n");
        }
        fwrite(STDERR, "当前 PHP：{PHP_BINARY}（" . PHP_VERSION . "），ini：" . php_ini_loaded_file() . "\n");
        exit(78); // EX_CONFIG
    }
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    $list = '';
    foreach ($__missing as $m) {
        $list .= '<li>' . htmlspecialchars($m, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    foreach ($__missingExt as $__ext => $__hint) {
        $list .= '<li><code>' . htmlspecialchars($__ext, ENT_QUOTES, 'UTF-8') . '</code>：'
            . htmlspecialchars($__hint, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>运行环境不满足</title>'
        . '<div style="font:15px/1.8 system-ui,-apple-system,\'Microsoft YaHei\',sans-serif;max-width:720px;margin:60px auto;padding:0 20px">'
        . '<h2>运行环境不满足，系统未启动</h2><ul>' . $list . '</ul>'
        . '<p>处理完成后刷新本页。若在命令行，可运行 <code>php bin/doctor.php</code> 查看完整体检结果。</p></div>';
    exit;
}

// ---------------------------------------------------------------- 配置
$configFile = APP_PATH . '/config/config.php';
if (!is_file($configFile)) {
    if ($__installMode) {
        // 安装/体检脚本还需要 config()/e() 等辅助函数，先把 helpers 载入，
        // 否则它们在本文件 return 之后调用 Security/Crypto 会报「未定义函数」。
        require_once __DIR__ . '/Core/helpers.php';
        return; // 由 install.php / doctor.php 自行引导
    }
    if ($__isCli) {
        fwrite(STDERR, "[未初始化] 缺少 app/config/config.php\n");
        fwrite(STDERR, "下一步：运行 php bin/install.php（会询问数据库信息并自动生成配置）\n");
        exit(78);
    }
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    $installerExists = is_file(PUBLIC_PATH . '/install.php') || is_file(APP_ROOT . '/public/install.php');
    echo '<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>系统尚未安装</title>'
        . '<div style="font:15px/1.8 system-ui,-apple-system,\'Microsoft YaHei\',sans-serif;max-width:720px;margin:60px auto;padding:0 20px">'
        . '<h2>系统尚未安装</h2>'
        . '<p>缺少 <code>app/config/config.php</code>，请先完成安装。</p>'
        . ($installerExists
            ? '<p style="margin:24px 0"><a href="/install.php" style="display:inline-block;background:#2f5cf6;color:#fff;text-decoration:none;padding:11px 22px;border-radius:9px;font-weight:600">打开网页安装向导</a></p>'
              . '<p style="color:#667">四步完成：环境检查 → 数据库 → 管理员 → 完成（安装脚本会自动删除）。</p>'
            : '<p>未找到网页安装向导（public/install.php，可能已删除）。请在服务器命令行执行：</p>'
              . '<pre style="background:#0b101a;color:#8ee6b0;padding:14px;border-radius:8px">cd ' . htmlspecialchars(APP_ROOT, ENT_QUOTES, 'UTF-8') . "\n" . 'php bin/install.php</pre>')
        . '<p>排查环境问题可运行 <code>php bin/doctor.php</code>。</p></div>';
    exit;
}

$GLOBALS['__config'] = require $configFile;

date_default_timezone_set($GLOBALS['__config']['app']['timezone'] ?? 'Asia/Shanghai');
mb_internal_encoding('UTF-8');

// debug 只在本地（127.0.0.1 / ::1 / localhost）生效，避免生产误配泄露堆栈
$__debug = !empty($GLOBALS['__config']['app']['debug']);
if ($__debug && !$__isCli) {
    $__remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (!in_array($__remote, ['127.0.0.1', '::1'], true)) {
        $__debug = false;
    }
}
error_reporting(E_ALL);
ini_set('display_errors', $__debug ? '1' : '0');

require_once __DIR__ . '/Core/helpers.php';

App\Core\Log::init(STORAGE_PATH . '/logs');
App\Core\ErrorHandler::register();

if (!$__isCli) {
    App\Core\Security::headers();
    App\Core\Session::start((string) ($GLOBALS['__config']['security']['session_name'] ?? 'live_sid'));
}

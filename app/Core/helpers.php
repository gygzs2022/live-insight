<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/** 读取配置，支持点号：config('db.host') */
function config(string $key, $default = null)
{
    $cfg = $GLOBALS['__config'] ?? [];
    $cur = $cfg;
    foreach (explode('.', $key) as $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) {
            return $default;
        }
        $cur = $cur[$part];
    }
    return $cur;
}

/** HTML 转义 */
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 生成站内 URL（自动带 base_url 路径前缀） */
function url(string $path = '/'): string
{
    $base = rtrim((string) config('app.base_url', ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
        $base = $scheme . '://' . $host;
    }
    if ($path === '') {
        return $base;
    }
    return $base . ($path[0] === '/' ? $path : '/' . $path);
}

/** 静态资源 URL，带版本号防缓存 */
function asset(string $path): string
{
    return url('/assets/' . ltrim($path, '/')) . '?v=' . APP_VERSION;
}

/** 中断请求：404/403 等 */
function abort(int $code, string $message = ''): void
{
    if (Request::isApi()) {
        Response::json(['ok' => false, 'error' => $message ?: 'error', 'code' => $code], $code);
    }
    http_response_code($code);
    $title = ['400' => '请求有误', '403' => '无权访问', '404' => '页面不存在', '405' => '方法不允许', '419' => '页面已过期', '409' => '数据冲突'][(string) $code] ?? '出错了';
    $msg = e($message ?: $title);
    echo <<<HTML
<!doctype html><html lang="zh-CN"><meta charset="utf-8"><title>{$code} {$title}</title>
<style>body{font:14px/1.7 system-ui,"Segoe UI","Microsoft YaHei",sans-serif;background:#0f1420;color:#dfe6f3;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
.b{text-align:center;background:#161d2c;border:1px solid #26314a;border-radius:16px;padding:44px 56px;max-width:520px}
.n{font-size:52px;font-weight:700;color:#3f6df5;margin:0}h2{margin:6px 0 14px;font-size:18px}p{color:#93a3bf;margin:0 0 20px}
a{color:#6fb4ff;text-decoration:none}</style>
<div class="b"><div class="n">{$code}</div><h2>{$title}</h2><p>{$msg}</p><a href="/">返回首页</a></div>
HTML;
    exit;
}

function fmt_int($n): string
{
    return number_format((float) $n, 0, '.', ',');
}

/** 中文数字缩写：1.2万 / 3.4亿 */
function num_short($n): string
{
    $n = (float) $n;
    $abs = abs($n);
    if ($abs >= 100000000) {
        return rtrim(rtrim(number_format($n / 100000000, 2, '.', ''), '0'), '.') . '亿';
    }
    if ($abs >= 10000) {
        return rtrim(rtrim(number_format($n / 10000, 2, '.', ''), '0'), '.') . '万';
    }
    return number_format($n, 0, '.', ',');
}

function fmt_money($n): string
{
    return '¥' . number_format((float) $n, 2, '.', ',');
}

function fmt_money_short($n): string
{
    return '¥' . num_short($n);
}

function fmt_pct($ratio, int $digits = 2): string
{
    return number_format((float) $ratio * 100, $digits, '.', '') . '%';
}

function fmt_duration(int $sec): string
{
    if ($sec <= 0) {
        return '—';
    }
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    if ($h > 0) {
        return $h . ' 小时 ' . $m . ' 分';
    }
    return $m . ' 分 ' . ($sec % 60) . ' 秒';
}

function fmt_dt(?string $dt, string $fmt = 'Y-m-d H:i'): string
{
    if (!$dt || $dt === '0000-00-00 00:00:00') {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts ? date($fmt, $ts) : (string) $dt;
}

function ago(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $diff = time() - (int) strtotime($dt);
    if ($diff < 60) {
        return '刚刚';
    }
    if ($diff < 3600) {
        return intdiv($diff, 60) . ' 分钟前';
    }
    if ($diff < 86400) {
        return intdiv($diff, 3600) . ' 小时前';
    }
    return intdiv($diff, 86400) . ' 天前';
}

function platform_label(string $code): string
{
    return ['douyin' => '抖音', 'kuaishou' => '快手', 'other' => '其他'][$code] ?? strtoupper($code);
}

function source_label(string $code): string
{
    $map = [
        'manual'        => '手工录入',
        'csv'           => 'CSV 导入',
        'douyin_api'    => '抖音开放平台',
        'kuaishou_api'  => '快手开放平台',
        'browser'       => '授权导出',
        'mock'          => '模拟数据（演示）',
        'api'           => '接口同步',
    ];
    return $map[$code] ?? $code;
}

/** 侧边栏图标（内联 SVG，18px 线性图标） */
function app_icon(string $key): string
{
    $paths = [
        'dashboard' => '<path d="M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 9h8V3h-8z"/>',
        'sessions'  => '<path d="M4 19V5m0 14h16M8 15V9m4 6V6m4 9v-4"/>',
        'ingest'    => '<path d="M12 3v12m0 0l-4-4m4 4l4-4M4 17v3h16v-3"/>',
        'sources'   => '<path d="M3 7h18M3 12h18M3 17h18"/><circle cx="7" cy="7" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="17" cy="17" r="1.6"/>',
        'alerts'    => '<path d="M12 3l9 16H3z"/><path d="M12 9v4m0 3h.01"/>',
        'reports'   => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h7M9 17h5"/>',
        'settings'  => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3M4.9 4.9l2.1 2.1m10 10l2.1 2.1M19.1 4.9L17 7m-10 10l-2.1 2.1"/>',
        'ai'        => '<path d="M12 3l2.2 5.6L20 11l-5.8 2.4L12 19l-2.2-5.6L4 11l5.8-2.4z"/>',
    ];
    $d = $paths[$key] ?? $paths['dashboard'];
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $d . '</svg>';
}

/** 当前导航高亮 */
function nav_active(string $prefix): string
{
    $path = Request::path();
    if ($prefix === '/') {
        return $path === '/' ? 'active' : '';
    }
    return strpos($path, $prefix) === 0 ? 'active' : '';
}

function is_post(): bool
{
    return Request::isPost();
}

/** 一次性提示 */
function flashes(): array
{
    return Session::takeFlashes();
}

/** 读取设置（含加密项解密） */
function setting(string $key, ?string $default = null)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (Db::all('SELECT sk, sv, is_secret FROM app_setting') as $row) {
                $cache[$row['sk']] = ['v' => $row['sv'], 'secret' => (int) $row['is_secret']];
            }
        } catch (\Throwable $e) {
            $cache = [];
        }
    }
    if (!array_key_exists($key, $cache)) {
        return $default;
    }
    $item = $cache[$key];
    if ($item['secret']) {
        return \App\Core\Crypto::decrypt((string) $item['v']);
    }
    $v = $item['v'];
    if (is_string($v) && ($v !== '' ) && ($v[0] === '{' || $v[0] === '[')) {
        $decoded = json_decode($v, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
    }
    return $v;
}

function setting_set(string $key, $value, bool $secret = false): void
{
    $stored = $secret ? \App\Core\Crypto::encrypt((string) $value) : (is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value);
    Db::exec(
        'INSERT INTO app_setting (sk, sv, is_secret, updated_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE sv = VALUES(sv), is_secret = VALUES(is_secret)',
        [$key, $stored, $secret ? 1 : 0]
    );
}

/** 取 AI 运行配置：数据库设置优先于 config.php */
function ai_config(): array
{
    $base = config('ai');
    $map = [
        'ai.provider'    => 'provider',
        'ai.base_url'    => 'base_url',
        'ai.model'       => 'model',
        'ai.temperature' => 'temperature',
        'ai.max_tokens'  => 'max_tokens',
        'ai.enabled'     => 'enabled',
    ];
    foreach ($map as $sk => $dk) {
        $v = setting($sk, null);
        if ($v !== null && $v !== '') {
            $base[$dk] = $v;
        }
    }
    $key = setting('ai.api_key', null);
    $base['api_key'] = ($key !== null && $key !== '') ? $key : (string) ($base['api_key'] ?? '');
    return $base;
}

/** 越界保护的数字转换 */
function to_float($v, float $default = 0.0): float
{
    if (is_numeric($v)) {
        return (float) $v;
    }
    return $default;
}

/**
 * 极简 Markdown → HTML（仅用于 AI 返回文本，已转义，杜绝 XSS）
 * 支持：# 标题、- 列表、**加粗**、--- 分隔线、段落
 */
function md_text(?string $text): string
{
    $text = (string) $text;
    if ($text === '') {
        return '';
    }
    $lines = preg_split('/\R/u', $text) ?: [];
    $html = '';
    $inList = false;
    foreach ($lines as $line) {
        $t = trim((string) $line);
        if (preg_match('/^(#{1,4})\s+(.+)$/u', $t, $m)) {
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $lv = min(3, strlen($m[1]) + 1);
            $html .= '<h' . $lv . '>' . md_inline($m[2]) . '</h' . $lv . '>';
        } elseif (preg_match('/^[-*•]\s+(.+)$/u', $t, $m)) {
            if (!$inList) {
                $html .= '<ul>';
                $inList = true;
            }
            $html .= '<li>' . md_inline($m[1]) . '</li>';
        } elseif (preg_match('/^(\d{1,2})[.、)]\s+(.+)$/u', $t, $m)) {
            if (!$inList) {
                $html .= '<ul>';
                $inList = true;
            }
            $html .= '<li>' . md_inline($m[2]) . '</li>';
        } elseif (preg_match('/^-{3,}$/', $t)) {
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $html .= '<hr>';
        } elseif ($t === '') {
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
        } else {
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $html .= '<p>' . md_inline($t) . '</p>';
        }
    }
    if ($inList) {
        $html .= '</ul>';
    }
    return $html;
}

function md_inline(string $s): string
{
    $s = e($s);
    $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s) ?? $s;
    $s = preg_replace('/`([^`]+)`/u', '<code>$1</code>', $s) ?? $s;
    return $s;
}

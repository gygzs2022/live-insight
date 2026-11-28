<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\Ai\AiClient;
use App\Services\AlertEngine;

/**
 * 系统设置：AI 接口、API 令牌、账号审计、运维操作。
 *
 * 权限分层（避免「能看设置」= 「能改一切」）：
 *   settings.view        查看页面（主管可看 AI 配置与用量）
 *   settings.write       改 AI 配置、测试连通、改通用设置
 *   settings.token       签发 / 启停 API 令牌
 *   settings.maintenance 运维动作（回填告警、清理导出、优化表）
 *   settings.audit       查看审计日志与运行日志（仅管理员）
 */
final class SettingsController
{
    public function index(array $params): void
    {
        Auth::requirePerm('settings.view');

        $cfg = ai_config();
        $cfg['api_key_set'] = !empty($cfg['api_key']);
        $cfg['api_key_mask'] = $cfg['api_key_set'] ? \App\Core\Crypto::mask((string) $cfg['api_key']) : '';

        // 令牌只对有权管理者展示，避免普通只读角色看到别人的凭据前缀
        $tokens = [];
        if (Auth::can('settings.token')) {
            $tokens = Db::all(
                'SELECT t.id, t.name, t.token_prefix, t.scopes, t.enabled, t.last_used_at, t.expires_at, t.created_at,
                        u.display_name AS creator
                 FROM api_token t
                 LEFT JOIN app_user u ON u.id = t.created_by
                 ORDER BY t.id DESC LIMIT 50'
            );
        }

        $audits = [];
        if (Auth::can('settings.audit')) {
            $audits = Db::all(
                'SELECT a.*, u.username FROM audit_log a LEFT JOIN app_user u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 30'
            );
        }

        $counts = [
            'sessions' => (int) Db::value('SELECT COUNT(*) FROM live_session WHERE deleted_at IS NULL'),
            'facts' => (int) Db::value('SELECT COUNT(*) FROM metric_fact'),
            'summaries' => (int) Db::value('SELECT COUNT(*) FROM ai_summary'),
            'reports' => (int) Db::value('SELECT COUNT(*) FROM report_file'),
        ];
        $storage = 0;
        foreach (['/exports', '/imports', '/logs'] as $sub) {
            $storage += self::dirSize(STORAGE_PATH . $sub);
        }

        View::render('settings/index', [
            'title' => '系统设置',
            'crumb' => 'AI 接口 / 令牌 / 运维',
            'ai' => $cfg,
            'tokens' => $tokens,
            'newToken' => Session::get('new_token_plain'),
            'audits' => $audits,
            'counts' => $counts,
            'storageBytes' => $storage,
            'phpVersion' => PHP_VERSION,
            'mysqlVersion' => (string) Db::value('SELECT VERSION()', [], ''),
            'appVersion' => APP_VERSION,
            'aiLogs' => Auth::can('settings.audit') ? self::maskLogs(Log::tail(120)) : [],
        ]);
        Session::forget('new_token_plain');
    }

    /** POST /settings/ai */
    public function saveAi(array $params): void
    {
        Auth::requirePerm('settings.write');
        $provider = Request::string('provider', 'openai_compatible');
        if (!in_array($provider, ['openai_compatible', 'deepseek', 'offline'], true)) {
            $provider = 'openai_compatible';
        }
        $baseUrl = rtrim(Request::string('base_url', 'https://api.deepseek.com/v1'), '/');
        if ($baseUrl !== '' && !preg_match('#^https?://[A-Za-z0-9._\-]+(:\d+)?(/[^\s]*)?$#', $baseUrl)) {
            Session::flash('error', '接口地址格式不正确，应形如 https://api.deepseek.com/v1');
            Response::redirect(url('/settings#ai'));
            return;
        }
        setting_set('ai.provider', $provider);
        setting_set('ai.base_url', $baseUrl);
        setting_set('ai.model', mb_substr(Request::string('model', 'deepseek-chat'), 0, 96));
        setting_set('ai.temperature', (string) max(0, min(2, (float) Request::input('temperature', 0.3))));
        setting_set('ai.max_tokens', (string) max(256, min(8192, (int) Request::input('max_tokens', 2000))));
        setting_set('ai.enabled', Request::input('enabled') ? '1' : '0');

        $key = trim(Request::string('api_key'));
        $keyChanged = false;
        if ($key !== '') {
            if (strlen($key) < 16) {
                Session::flash('error', 'API Key 过短，看起来不是有效密钥');
                Response::redirect(url('/settings#ai'));
                return;
            }
            setting_set('ai.api_key', $key, true);
            $keyChanged = true;
        }
        if (Request::input('clear_key')) {
            setting_set('ai.api_key', '', true);
            $keyChanged = true;
        }
        Audit::log('settings.ai.save', 'app_setting', 'ai', ['provider' => $provider, 'model' => Request::string('model'), 'key_changed' => $keyChanged]);
        Session::flash('success', 'AI 配置已保存' . ($keyChanged ? '（Key 已更新）' : '（Key 未修改）'));
        Response::redirect(url('/settings#ai'));
    }

    /** POST /settings/ai/test */
    public function testAi(array $params): void
    {
        Auth::requirePerm('settings.write');
        $cfg = ai_config();
        try {
            $client = new AiClient($cfg);
        } catch (\Throwable $e) {
            Session::flash('error', '初始化失败：' . $e->getMessage());
            Response::redirect(url('/settings#ai'));
            return;
        }
        if (!$client->available()) {
            Session::flash('warn', '未配置 API Key 或未启用 —— 当前系统处于离线规则模式，AI 总结仍可用（确定性生成）。');
            Response::redirect(url('/settings#ai'));
            return;
        }
        $t0 = microtime(true);
        $res = $client->chat([
            ['role' => 'system', 'content' => '你是接口连通性测试助手，只回复 JSON：{"ok":true,"msg":"pong"}'],
            ['role' => 'user', 'content' => 'ping'],
        ], ['max_tokens' => 64, 'temperature' => 0]);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if (!empty($res['ok'])) {
            Session::flash('success', '连通正常：' . $client->provider() . ' / ' . $client->model() . ' · ' . $ms . 'ms');
            Audit::log('settings.ai.test', 'app_setting', 'ai', ['ok' => true, 'latency_ms' => $ms]);
        } else {
            Session::flash('error', '连通失败：' . mb_substr((string) ($res['error'] ?? '未知错误'), 0, 200) . '（' . $ms . 'ms）');
            Audit::log('settings.ai.test', 'app_setting', 'ai', ['ok' => false, 'error' => mb_substr((string) ($res['error'] ?? ''), 0, 200)]);
        }
        Response::redirect(url('/settings#ai'));
    }

    /** POST /settings/token/create */
    public function createToken(array $params): void
    {
        Auth::requirePerm('settings.token');
        $name = mb_substr(trim(Request::string('name', '外部系统')), 0, 96);
        if ($name === '') {
            $name = '外部系统';
        }
        $scopes = Request::string('scopes', 'read');
        if (!in_array($scopes, ['read', 'read,write', 'read,write,ai'], true)) {
            $scopes = 'read';
        }
        $days = (int) Request::input('expires_days', 90);
        if (!in_array($days, [0, 30, 90, 180, 365], true)) {
            $days = 90;
        }
        $plain = 'lk_' . bin2hex(random_bytes(20));
        $id = (int) Db::insert('api_token', [
            'name' => $name,
            'token_prefix' => substr($plain, 0, 10),
            'token_hash' => Auth::tokenHash($plain),
            'scopes' => $scopes,
            'enabled' => 1,
            'expires_at' => $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null,
            'created_by' => Auth::id(),
        ]);
        Session::set('new_token_plain', ['id' => $id, 'token' => $plain, 'expires_days' => $days]);
        Audit::log('settings.token.create', 'api_token', (string) $id, ['name' => $name, 'scopes' => $scopes, 'days' => $days]);
        Session::flash('success', '令牌已创建：请立即复制保存，页面刷新后不再显示完整令牌。');
        Response::redirect(url('/settings#token'));
    }

    /** POST /settings/token/toggle */
    public function toggleToken(array $params): void
    {
        Auth::requirePerm('settings.token');
        $id = (int) Request::input('id', 0);
        $row = Db::one('SELECT * FROM api_token WHERE id = ?', [$id]);
        if (!$row) {
            Session::flash('error', '令牌不存在');
            Response::redirect(url('/settings#token'));
            return;
        }
        $next = (int) $row['enabled'] === 1 ? 0 : 1;
        Db::update('api_token', ['enabled' => $next], 'id = :id', ['id' => $id]);
        Audit::log('settings.token.toggle', 'api_token', (string) $id, ['enabled' => $next]);
        Session::flash('success', '令牌「' . $row['name'] . '」已' . ($next ? '启用' : '停用'));
        Response::redirect(url('/settings#token'));
    }

    /** POST /settings/general —— 运维动作与通用设置 */
    public function saveGeneral(array $params): void
    {
        $action = Request::string('action');

        if ($action === 'general') {
            Auth::requirePerm('settings.write');
            setting_set('app.name', mb_substr(Request::string('app_name', '直播访客行为数据挖掘与趋势研判系统'), 0, 64));
            Audit::log('settings.general.save', 'app_setting', 'app', []);
            Session::flash('success', '通用设置已保存');
            Response::redirect(url('/settings#general'));
            return;
        }

        Auth::requirePerm('settings.maintenance');

        if ($action === 'rebackfill') {
            $n = AlertEngine::backfill(50);
            Audit::log('settings.maintenance.rebackfill', 'alert_rule', null, ['new_events' => $n]);
            Session::flash('success', '已对最近 50 场重新评估告警，新增 ' . $n . ' 条事件');
        } elseif ($action === 'cleanup') {
            $cut = time() - 30 * 86400;
            $removed = 0;
            foreach (glob(STORAGE_PATH . '/exports/*') ?: [] as $file) {
                if (is_file($file) && filemtime($file) < $cut) {
                    @unlink($file);
                    $removed++;
                }
            }
            Db::exec('DELETE FROM report_file WHERE created_at < ?', [date('Y-m-d H:i:s', $cut)]);
            Audit::log('settings.maintenance.cleanup', 'report_file', null, ['removed' => $removed]);
            Session::flash('success', '已清理 ' . $removed . ' 个 30 天前的导出文件');
        } elseif ($action === 'optimize') {
            foreach (['metric_fact', 'metric_processed', 'anomaly_event', 'alert_event', 'ai_summary'] as $t) {
                try {
                    Db::exec('OPTIMIZE TABLE ' . $t);
                } catch (\Throwable $e) {
                    Log::warn('optimize failed: ' . $t . ' ' . $e->getMessage());
                }
            }
            Audit::log('settings.maintenance.optimize', 'app_setting', 'db', []);
            Session::flash('success', '表优化完成');
        } else {
            Session::flash('error', '未知操作');
        }
        Response::redirect(url('/settings'));
    }

    /** GET /settings/logs/download —— 管理员下载完整运行日志（最近 2MB） */
    public function downloadLogs(array $params): void
    {
        Auth::requirePerm('settings.audit');
        $file = STORAGE_PATH . '/logs/app-' . date('Ymd') . '.log';
        if (!is_file($file)) {
            $parts = glob(STORAGE_PATH . '/logs/app-*.log') ?: [];
            rsort($parts);
            $file = $parts[0] ?? '';
        }
        if ($file === '' || !is_file($file)) {
            Session::flash('error', '还没有日志文件');
            Response::redirect(url('/settings#ops'));
            return;
        }
        $size = (int) filesize($file);
        $max = 2 * 1024 * 1024;
        if ($size > $max) {
            $fh = fopen($file, 'rb');
            fseek($fh, -$max, SEEK_END);
            $content = (string) fread($fh, $max);
            fclose($fh);
            $tmp = STORAGE_PATH . '/tmp/log-tail-' . bin2hex(random_bytes(4)) . '.log';
            file_put_contents($tmp, $content);
            $file = $tmp;
        }
        Audit::log('settings.logs.download', 'app_setting', 'logs', ['bytes' => $size]);
        Response::download($file, 'live-insight-log-' . date('Ymd-His') . '.log', 'text/plain; charset=utf-8');
    }

    /** 日志里可能出现的历史密钥，兜底打码，避免整页泄露 */
    private static function maskLogs(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            $line = preg_replace('/(sk-|lk_)[A-Za-z0-9_\-]{8,}/', '$1***', $line) ?? $line;
            $line = preg_replace('/(api_key|token|secret|password|sign)=([^&\s"\']+)/i', '$1=***', $line) ?? $line;
            $out[] = $line;
        }
        return $out;
    }

    private static function dirSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $sum = 0;
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                $sum += (int) filesize($f);
            } elseif (is_dir($f)) {
                $sum += self::dirSize($f);
            }
        }
        return $sum;
    }
}

<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/**
 * 数据源配置：抖音/快手开放平台凭据、CSV 通道、授权导出 JSON 通道
 * 凭据使用 AES-256-CBC 加密落库（config_enc），页面只显示掩码
 * 自检结果持久化到 app_setting（source_test_log_{code}），跨会话可见
 */
final class SourceController
{
    /** 通道展示名覆盖：browser 的合规文案统一为「授权导出 JSON」 */
    private const LABEL_OVERRIDES = ['browser' => '授权导出 JSON'];

    /** 视为「上次同步失败」的 last_status 取值 */
    private const BAD_STATUS = ['error', 'fail', 'failed', 'unauthorized', 'denied', 'forbidden', 'invalid'];

    public function index(array $params): void
    {
        Auth::requirePerm('source.manage');

        $collectors = IngestController::collectors();
        $rows = Db::all('SELECT * FROM data_source ORDER BY id ASC');
        $byCode = [];
        foreach ($rows as $r) {
            $byCode[(string) $r['type']] = $r;
        }

        $sources = [];
        foreach ($collectors as $code => $c) {
            $row = $byCode[$code] ?? null;
            $cfg = [];
            if ($row && (string) $row['config_enc'] !== '') {
                try {
                    $cfg = json_decode(Crypto::decrypt((string) $row['config_enc']), true) ?: [];
                } catch (\Throwable $e) {
                    Log::warn('data source decrypt failed: ' . $e->getMessage());
                }
            }
            $health = self::healthOf($code, $row);
            $sources[$code] = [
                'code' => $code,
                'label' => self::labelOf($code, (string) $c['label']),
                'description' => $c['description'],
                'fields' => $c['fields'],
                'sample' => $c['sample'],
                'row' => $row,
                'config' => $cfg,
                'enabled' => $row ? (int) $row['enabled'] === 1 : false,
                'last_status' => $row ? (string) ($row['last_status'] ?? '') : '',
                'last_run_at' => $row['last_run_at'] ?? null,
                'last_ok_at' => $row['last_ok_at'] ?? null,
                'expires_at' => $row['expires_at'] ?? null,
                'expires_in_days' => $health['expires_in_days'],
                'last_error' => $row ? IngestController::redact((string) ($row['last_error'] ?? '')) : '',
                'health' => $health['health'],
                'health_label' => $health['health_label'],
                'last_self_test' => self::selfTestLog($code),
            ];
        }

        View::render('sources/index', [
            'title' => '数据源管理',
            'crumb' => '凭据 / 连通性 / 合规',
            'sources' => $sources,
            'flashes' => flashes(),
            'compliance' => [
                '禁止绕过平台鉴权获取数据；禁止采集用户级个人信息；禁止转售数据。',
                '「授权导出 JSON」通道默认关闭：仅允许导入「您自己有权访问」的后台导出文件，开启即视为已获授权。本系统不发起任何浏览器抓取。',
                '抖音/快手开放平台数据为场次级聚合，通常 T+1 更新；分钟级明细需第三方工具或手工录入。',
            ],
        ]);
    }

    /** POST /sources/save */
    public function save(array $params): void
    {
        Auth::requirePerm('source.manage');
        $code = Request::string('code');
        $collectors = IngestController::collectors();
        if (!isset($collectors[$code])) {
            Session::flash('error', '未知采集通道');
            Response::redirect(url('/sources'));
            return;
        }
        $c = $collectors[$code];
        $cfg = $c['sample'];
        foreach ($c['fields'] as $f) {
            $k = (string) $f['key'];
            $type = (string) ($f['type'] ?? 'text');
            if ($type === 'checkbox') {
                $cfg[$k] = Request::input($k) ? true : false;
                continue;
            }
            $v = Request::input($k, null);
            if ($v === null) {
                continue;
            }
            if (is_string($v) && trim($v) === '') {
                continue;
            }
            $cfg[$k] = $v;
        }
        $browserEnabled = $code === 'browser' ? (bool) ($cfg['enabled'] ?? false) : true;
        $enabled = $code === 'browser' ? ($browserEnabled ? 1 : 0) : (Request::input('enabled') ? 1 : 0);
        $platform = (string) Request::string('platform', (string) ($cfg['platform'] ?? 'douyin'));
        $name = Request::string('name', (string) $c['label']);
        $enc = Crypto::encrypt(json_encode($cfg, JSON_UNESCAPED_UNICODE) ?: '{}');

        $existing = Db::one('SELECT id FROM data_source WHERE type = ? LIMIT 1', [$code]);
        if ($existing) {
            $id = (int) $existing['id'];
            Db::update('data_source', [
                'name' => $name,
                'platform' => $platform,
                'config_enc' => $enc,
                'enabled' => $enabled,
            ], 'id = ?', [$id]);
        } else {
            $id = (int) Db::insert('data_source', [
                'name' => $name,
                'platform' => $platform,
                'type' => $code,
                'config_enc' => $enc,
                'enabled' => $enabled,
            ]);
        }
        Audit::log('source.save', 'data_source', (string) $id, ['code' => $code, 'enabled' => $enabled]);
        Session::flash('success', self::labelOf($code, (string) $c['label']) . ' 配置已保存（凭据已加密存储）');
        Response::redirect(url('/sources#src-' . $code));
    }

    /** POST /sources/test —— 连通性自检，不写业务数据；结果持久化到 app_setting */
    public function test(array $params): void
    {
        Auth::requirePerm('source.manage');
        $code = Request::string('code');
        $collectors = IngestController::collectors();
        if (!isset($collectors[$code])) {
            Session::flash('error', '未知采集通道');
            Response::redirect(url('/sources'));
            return;
        }
        $c = $collectors[$code];
        $cfg = $c['sample'];
        $row = Db::one('SELECT * FROM data_source WHERE type = ? LIMIT 1', [$code]);
        if ($row && (string) $row['config_enc'] !== '') {
            try {
                $saved = json_decode(Crypto::decrypt((string) $row['config_enc']), true) ?: [];
                $cfg = array_merge($cfg, $saved);
            } catch (\Throwable $e) {
                Session::flash('error', '已保存配置无法解密，请重新保存');
                Response::redirect(url('/sources'));
                return;
            }
        }
        try {
            $res = $c['class']::selfTest($cfg);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'message' => $e->getMessage(), 'log' => []];
        }
        $ok = (bool) ($res['ok'] ?? false);
        Audit::log('source.test', 'data_source', (string) ($row['id'] ?? 0), ['code' => $code, 'ok' => $ok]);
        Session::flash($ok ? 'success' : 'error', '自检结果：' . (string) ($res['message'] ?? ''));

        // 持久化自检日志（跨会话可见；setting_set 内部 json_encode，读回自动解码）
        setting_set('source_test_log_' . $code, json_encode([
            'ok' => $ok,
            'message' => mb_substr((string) ($res['message'] ?? ''), 0, 300),
            'at' => date('Y-m-d H:i:s'),
            'by' => (string) (is_array(Auth::user()) ? (Auth::user()['username'] ?? '') : ''),
            'log' => array_slice(array_values(array_map('strval', (array) ($res['log'] ?? []))), 0, 12),
        ], JSON_UNESCAPED_UNICODE) ?: '{}');
        Session::forget('source_test_log_' . $code);

        Response::redirect(url('/sources#src-' . $code));
    }

    /** POST /sources/delete */
    public function destroy(array $params): void
    {
        Auth::requirePerm('source.manage');
        $id = (int) Request::input('id', 0);
        $row = Db::one('SELECT * FROM data_source WHERE id = ?', [$id]);
        if (!$row) {
            Session::flash('error', '数据源不存在');
            Response::redirect(url('/sources'));
            return;
        }
        Db::exec('DELETE FROM data_source WHERE id = ?', [$id]);
        Audit::log('source.delete', 'data_source', (string) $id, ['name' => $row['name']]);
        Session::flash('success', '已删除数据源：' . $row['name']);
        Response::redirect(url('/sources'));
    }

    /** 通道展示名（browser → 授权导出 JSON） */
    private static function labelOf(string $code, string $fallback): string
    {
        return self::LABEL_OVERRIDES[$code] ?? $fallback;
    }

    /**
     * 健康度：ok / warn / bad，依据 last_status、last_ok_at、expires_at
     * @return array{health:string,health_label:string,expires_in_days:?int}
     */
    private static function healthOf(string $code, ?array $row): array
    {
        $now = time();
        $local = in_array($code, ['mock', 'csv'], true);
        if ($row === null) {
            return ['health' => 'warn', 'health_label' => $code === 'browser' ? '待授权' : '未配置', 'expires_in_days' => null];
        }
        $expiresTs = !empty($row['expires_at']) ? (int) strtotime((string) $row['expires_at']) : null;
        $expiresInDays = $expiresTs !== null ? (int) floor(($expiresTs - $now) / 86400) : null;
        $lastOkTs = !empty($row['last_ok_at']) ? (int) strtotime((string) $row['last_ok_at']) : null;
        $status = strtolower(trim((string) ($row['last_status'] ?? '')));

        if ((int) $row['enabled'] !== 1) {
            return ['health' => 'warn', 'health_label' => '已停用', 'expires_in_days' => $expiresInDays];
        }
        if ($expiresTs !== null && $expiresTs <= $now) {
            return ['health' => 'bad', 'health_label' => '凭据已过期', 'expires_in_days' => $expiresInDays];
        }
        if (in_array($status, self::BAD_STATUS, true)) {
            return ['health' => 'bad', 'health_label' => '上次同步失败', 'expires_in_days' => $expiresInDays];
        }
        if ($local) {
            return ['health' => 'ok', 'health_label' => '本地通道', 'expires_in_days' => $expiresInDays];
        }
        if ($expiresInDays !== null && $expiresInDays <= 7) {
            return ['health' => 'bad', 'health_label' => '凭据即将过期', 'expires_in_days' => $expiresInDays];
        }
        if ($lastOkTs === null) {
            return ['health' => 'warn', 'health_label' => '从未成功同步', 'expires_in_days' => $expiresInDays];
        }
        if ($now - $lastOkTs > 7 * 86400) {
            return ['health' => 'warn', 'health_label' => '超过 7 天未同步', 'expires_in_days' => $expiresInDays];
        }
        if ($expiresInDays !== null && $expiresInDays <= 30) {
            return ['health' => 'warn', 'health_label' => '凭据 30 天内到期', 'expires_in_days' => $expiresInDays];
        }
        return ['health' => 'ok', 'health_label' => '正常', 'expires_in_days' => $expiresInDays];
    }

    /** 读取持久化自检结果（app_setting.source_test_log_{code}） */
    private static function selfTestLog(string $code): ?array
    {
        $raw = setting('source_test_log_' . $code, '');
        if ($raw === '' || $raw === null) {
            // 兼容旧版 Session 存储，读到即搬移到 app_setting
            $legacy = Session::get('source_test_log_' . $code);
            if (!is_array($legacy) || !$legacy) {
                return null;
            }
            Session::forget('source_test_log_' . $code);
            return ['ok' => true, 'message' => '', 'at' => '', 'by' => '', 'log' => array_values(array_map('strval', $legacy))];
        }
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        return [
            'ok' => (bool) ($decoded['ok'] ?? false),
            'message' => IngestController::redact((string) ($decoded['message'] ?? '')),
            'at' => (string) ($decoded['at'] ?? ''),
            'by' => (string) ($decoded['by'] ?? ''),
            'log' => array_values(array_map(
                static fn($line): string => IngestController::redact((string) $line),
                (array) ($decoded['log'] ?? [])
            )),
        ];
    }
}

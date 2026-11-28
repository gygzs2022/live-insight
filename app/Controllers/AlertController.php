<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\AlertEngine;

/**
 * 监控告警：规则管理 + 事件列表 + 确认处理 + 规则试运行（回测）
 */
final class AlertController
{
    public const LEVEL_LABELS = ['critical' => '严重', 'warn' => '警告', 'info' => '提示'];
    public const STATUS_LABELS = ['open' => '待处理', 'ack' => '已确认', 'closed' => '已关闭'];
    public const LEVEL_TONES = ['critical' => 'bad', 'warn' => 'warn', 'info' => 'info'];
    /** 兼容历史数据里的非规范级别（bad/error/warning/notice），仅用于展示与编辑回显 */
    public const LEVEL_ALIASES = ['bad' => 'critical', 'error' => 'critical', 'warning' => 'warn', 'notice' => 'info'];

    /** 分钟级可回测的指标 → metric_fact 列 */
    private const MINUTE_COLUMNS = [
        'online_viewers' => 'online_viewers',
        'gmv' => 'gmv',
        'comments' => 'comments',
        'likes' => 'likes',
        'shares' => 'shares',
        'orders' => 'orders',
        'product_clicks' => 'product_clicks',
    ];

    public function index(array $params): void
    {
        Auth::requireLogin();
        $status = (string) Request::query('status', '');
        $level = (string) Request::query('level', '');
        $room = (int) Request::query('room', 0);
        $page = max(1, (int) Request::query('page', 1));
        $perPage = 30;

        $where = [];
        $bind = [];
        if (in_array($status, ['open', 'ack', 'closed'], true)) {
            $where[] = 'e.status = ?';
            $bind[] = $status;
        } else {
            $status = '';
        }
        if (in_array($level, ['critical', 'warn', 'info'], true)) {
            $where[] = 'e.level = ?';
            $bind[] = $level;
        } else {
            $level = '';
        }
        if ($room > 0) {
            $where[] = 's.room_id = ?';
            $bind[] = $room;
        }
        $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $from = ' FROM alert_event e
             LEFT JOIN live_session s ON s.id = e.session_id
             LEFT JOIN live_room r ON r.id = s.room_id
             LEFT JOIN alert_rule ru ON ru.id = e.rule_id';
        $total = (int) Db::value('SELECT COUNT(*)' . $from . $sqlWhere, $bind, 0);
        $pages = max(1, (int) ceil($total / $perPage));
        if ($page > $pages) {
            $page = $pages;
        }
        $events = Db::all(
            'SELECT e.*, s.title, s.started_at, s.room_id, r.platform, r.room_name, ru.name AS rule_name' . $from
            . $sqlWhere . ' ORDER BY e.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage),
            $bind
        );
        foreach ($events as &$ev) {
            $ev['level_canonical'] = self::LEVEL_ALIASES[(string) $ev['level']] ?? (string) $ev['level'];
            $ev['level_label'] = self::LEVEL_LABELS[$ev['level_canonical']] ?? (string) $ev['level'];
            $ev['level_tone'] = self::LEVEL_TONES[$ev['level_canonical']] ?? 'muted';
            $ev['status_label'] = self::STATUS_LABELS[(string) $ev['status']] ?? (string) $ev['status'];
            $ev['session_started_at'] = $ev['started_at'] ?? null;
            $ev['minute_idx'] = null;
            if (preg_match('/:m(\d+)$/', (string) ($ev['dedupe_key'] ?? ''), $m)) {
                $ev['minute_idx'] = (int) $m[1];
            }
        }
        unset($ev);

        $rules = Db::all(
            'SELECT ru.*, r.room_name
             FROM alert_rule ru
             LEFT JOIN live_room r ON r.id = ru.room_id
             ORDER BY ru.id ASC'
        );
        foreach ($rules as &$ru) {
            $canon = self::LEVEL_ALIASES[(string) $ru['level']] ?? (string) $ru['level'];
            $ru['level_canonical'] = isset(self::LEVEL_LABELS[$canon]) ? $canon : 'warn';
            $ru['level_label'] = self::LEVEL_LABELS[$canon] ?? (string) $ru['level'];
        }
        unset($ru);
        $counts = [
            'open' => (int) Db::value('SELECT COUNT(*) FROM alert_event WHERE status = "open"'),
            'ack' => (int) Db::value('SELECT COUNT(*) FROM alert_event WHERE status = "ack"'),
            'today' => (int) Db::value('SELECT COUNT(*) FROM alert_event WHERE created_at >= ?', [date('Y-m-d') . ' 00:00:00']),
            'critical' => (int) Db::value('SELECT COUNT(*) FROM alert_event WHERE level = "critical" AND status = "open"'),
        ];
        $rooms = Db::all('SELECT id, room_name, platform FROM live_room ORDER BY room_name ASC');

        View::render('alerts/index', [
            'title' => '监控告警',
            'crumb' => '规则 / 事件 / 处置',
            'events' => $events,
            'rules' => $rules,
            'counts' => $counts,
            'rooms' => $rooms,
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $total, 'per_page' => $perPage],
            'filters' => ['status' => $status, 'level' => $level, 'room' => $room],
            'metrics' => AlertEngine::METRICS,
            'ops' => AlertEngine::OPS,
            'levelLabels' => self::LEVEL_LABELS,
            'statusLabels' => self::STATUS_LABELS,
            'flashes' => flashes(),
        ]);
    }

    /** POST /alerts/ack —— 支持备注（≤200 字），AJAX 返回 JSON */
    public function ack(array $params): void
    {
        Auth::requireLogin();
        if (!Auth::can('alert.ack')) {
            abort(403, '无告警处置权限');
            return;
        }
        $id = (int) Request::input('id', 0);
        $ajax = Request::isAjax() || Request::isApi();
        $event = Db::one('SELECT * FROM alert_event WHERE id = ?', [$id]);
        if (!$event) {
            if ($ajax) {
                self::jsonOut(['ok' => false, 'error' => '告警不存在'], 404);
                return;
            }
            Session::flash('error', '告警不存在');
            Response::redirect(url('/alerts'));
            return;
        }
        $note = self::noteOf();
        Db::update('alert_event', [
            'status' => 'ack',
            'ack_by' => Auth::id(),
            'ack_at' => date('Y-m-d H:i:s'),
            'ack_note' => $note,
        ], 'id = ?', [$id]);
        Audit::log('alert.ack', 'alert_event', (string) $id, ['message' => $event['message'], 'note' => $note]);
        if ($ajax) {
            self::jsonOut([
                'ok' => true,
                'id' => $id,
                'status' => 'ack',
                'status_label' => self::STATUS_LABELS['ack'],
                'ack_note' => $note,
                'ack_by' => Auth::id(),
                'ack_at' => date('Y-m-d H:i:s'),
            ]);
            return;
        }
        Session::flash('success', '已确认告警 #' . $id . ($note !== '' ? '（备注：' . $note . '）' : ''));
        Response::redirect(url('/alerts'));
    }

    /** POST /alerts/ack-bulk —— ids[]（≤200）批量确认 */
    public function ackBulk(array $params): void
    {
        Auth::requireLogin();
        if (!Auth::can('alert.ack')) {
            abort(403, '无告警处置权限');
            return;
        }
        $ajax = Request::isAjax() || Request::isApi();
        $raw = (array) Request::input('ids', []);
        $ids = [];
        foreach ($raw as $v) {
            $n = (int) $v;
            if ($n > 0) {
                $ids[$n] = $n;
            }
        }
        $ids = array_values($ids);
        $truncated = false;
        if (count($ids) > 200) {
            $ids = array_slice($ids, 0, 200);
            $truncated = true;
        }
        if (!$ids) {
            if ($ajax) {
                self::jsonOut(['ok' => false, 'error' => '请先勾选告警'], 400);
                return;
            }
            Session::flash('error', '请先勾选要确认的告警');
            Response::redirect(url('/alerts'));
            return;
        }
        $note = self::noteOf();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $now = date('Y-m-d H:i:s');
        $openBefore = (int) Db::value(
            'SELECT COUNT(*) FROM alert_event WHERE status <> "ack" AND id IN (' . $in . ')',
            $ids,
            0
        );
        Db::exec(
            'UPDATE alert_event SET status = "ack", ack_by = ?, ack_at = ?, ack_note = ? WHERE status <> "ack" AND id IN (' . $in . ')',
            array_merge([Auth::id(), $now, $note], $ids)
        );
        Audit::log('alert.ack_bulk', 'alert_event', '0', [
            'submitted' => count($ids),
            'acked' => $openBefore,
            'note' => $note,
            'truncated' => $truncated,
        ]);
        $msg = '已批量确认 ' . $openBefore . ' 条告警（提交 ' . count($ids) . ' 条）' . ($truncated ? '，超出 200 条部分已忽略' : '');
        if ($ajax) {
            self::jsonOut([
                'ok' => true,
                'submitted' => count($ids),
                'acked' => $openBefore,
                'note' => $note,
                'message' => $msg,
            ]);
            return;
        }
        Session::flash($openBefore > 0 ? 'success' : 'info', $msg);
        Response::redirect(url('/alerts'));
    }

    /** POST /alerts/rule/save —— 支持 room_id（0=全部）、白名单与数值范围校验 */
    public function saveRule(array $params): void
    {
        Auth::requireLogin();
        if (!Auth::can('alert.manage')) {
            abort(403, '无规则管理权限');
            return;
        }
        $id = (int) Request::input('id', 0);
        $name = Request::string('name');
        $metric = Request::string('metric', 'online_viewers');
        $op = Request::string('op', 'drop_pct');
        $thresholdRaw = Request::input('threshold', '');
        $windowRaw = Request::input('window_min', '');
        $level = Request::string('level', 'warn');
        $channel = Request::string('channel', 'inapp');
        $roomId = (int) Request::input('room_id', 0);

        $back = static function (): void {
            Response::redirect(url('/alerts#rules'));
        };
        if ($name === '') {
            Session::flash('error', '规则名称不能为空');
            $back();
            return;
        }
        if (!isset(AlertEngine::METRICS[$metric]) || !isset(AlertEngine::OPS[$op])) {
            Session::flash('error', '指标或比较方式不合法');
            $back();
            return;
        }
        if (!is_numeric($thresholdRaw)) {
            Session::flash('error', '阈值必须是数字');
            $back();
            return;
        }
        $threshold = (float) $thresholdRaw;
        if ($op === 'drop_pct') {
            if ($threshold <= 0 || $threshold > 100) {
                Session::flash('error', '回落百分比阈值需在 0–100 之间（不含 0）');
                $back();
                return;
            }
        } elseif ($threshold < 0 || $threshold > 1000000000) {
            Session::flash('error', '阈值需在 0–10 亿之间');
            $back();
            return;
        }
        if (!is_numeric($windowRaw)) {
            Session::flash('error', '统计窗口必须是 1–60 的整数');
            $back();
            return;
        }
        $window = (int) $windowRaw;
        if ($window < 1 || $window > 60) {
            Session::flash('error', '统计窗口需在 1–60 分钟之间');
            $back();
            return;
        }
        if ($roomId < 0) {
            $roomId = 0;
        }
        if ($roomId > 0 && !Db::one('SELECT id FROM live_room WHERE id = ?', [$roomId])) {
            Session::flash('error', '适用直播间不存在');
            $back();
            return;
        }
        $existingRule = $id > 0 ? Db::one('SELECT * FROM alert_rule WHERE id = ?', [$id]) : null;
        if (!in_array($level, ['critical', 'warn', 'info'], true)) {
            // 编辑历史规则时保留其原有级别（如 bad/warning），避免静默改写
            $level = (string) ($existingRule['level'] ?? 'warn');
            if ($level === '') {
                $level = 'warn';
            }
        }
        $data = [
            'name' => mb_substr($name, 0, 96),
            'metric' => $metric,
            'op' => $op,
            'threshold' => $threshold,
            'window_min' => $window,
            'level' => $level,
            'channel' => in_array($channel, ['inapp', 'email', 'webhook'], true)
                ? $channel
                : (string) ($existingRule['channel'] ?? 'inapp'),
            'room_id' => $roomId > 0 ? $roomId : null,
            'enabled' => Request::input('enabled') ? 1 : 0,
        ];
        if ($id > 0 && $existingRule) {
            Db::update('alert_rule', $data, 'id = ?', [$id]);
        } else {
            $id = (int) Db::insert('alert_rule', $data);
        }
        Audit::log('alert.rule.save', 'alert_rule', (string) $id, $data);
        Session::flash('success', '告警规则已保存（适用范围：' . ($roomId > 0 ? '指定直播间' : '全部直播间') . '）');
        $back();
    }

    /** POST /alerts/rule/delete */
    public function deleteRule(array $params): void
    {
        Auth::requireLogin();
        if (!Auth::can('alert.manage')) {
            abort(403, '无规则管理权限');
            return;
        }
        $id = (int) Request::input('id', 0);
        Db::exec('DELETE FROM alert_rule WHERE id = ?', [$id]);
        Audit::log('alert.rule.delete', 'alert_rule', (string) $id);
        Session::flash('success', '规则已删除（历史告警保留）');
        Response::redirect(url('/alerts#rules'));
    }

    /**
     * POST /alerts/rule/test —— 用最近 30 场（deleted_at IS NULL）回测命中次数
     * 返回 JSON：{ok,hits,samples,note:'样本 N 场'}
     */
    public function testRule(array $params): void
    {
        Auth::requireLogin();
        if (!Auth::can('alert.manage') && !Auth::can('alert.ack')) {
            self::jsonOut(['ok' => false, 'error' => '无规则管理权限', 'hits' => 0, 'samples' => [], 'note' => ''], 403);
            return;
        }
        $metric = Request::string('metric', 'online_viewers');
        $op = Request::string('op', 'drop_pct');
        $thresholdRaw = Request::input('threshold', '');
        $windowRaw = Request::input('window_min', '');

        if (!isset(AlertEngine::METRICS[$metric]) || !isset(AlertEngine::OPS[$op])) {
            self::jsonOut(['ok' => false, 'error' => '指标或比较方式不合法', 'hits' => 0, 'samples' => [], 'note' => ''], 400);
            return;
        }
        if (!is_numeric($thresholdRaw)) {
            self::jsonOut(['ok' => false, 'error' => '阈值必须是数字', 'hits' => 0, 'samples' => [], 'note' => ''], 400);
            return;
        }
        $threshold = (float) $thresholdRaw;
        $window = is_numeric($windowRaw) ? (int) $windowRaw : 5;
        $window = max(1, min(60, $window));

        $sessions = Db::all(
            'SELECT s.* FROM live_session s WHERE s.deleted_at IS NULL ORDER BY s.started_at DESC LIMIT 30'
        );
        $sampleCount = count($sessions);
        if ($sampleCount === 0) {
            self::jsonOut(['ok' => true, 'hits' => 0, 'samples' => [], 'note' => '样本 0 场', 'first_hit_at' => null]);
            return;
        }

        $col = self::MINUTE_COLUMNS[$metric] ?? null;
        if ($op === 'drop_pct' && $col === null) {
            self::jsonOut([
                'ok' => true,
                'hits' => 0,
                'samples' => [],
                'note' => '样本 ' . $sampleCount . ' 场',
                'error' => '指标「' . AlertEngine::METRICS[$metric] . '」只有场次级数据，无法按分钟窗口回测；请改用「高于/低于阈值」比较方式',
            ]);
            return;
        }

        $hits = 0;
        $samples = [];
        $firstHitAt = null;
        foreach ($sessions as $s) {
            $sid = (int) $s['id'];
            if ($op === 'drop_pct') {
                $rows = Db::all(
                    'SELECT minute_idx, `' . $col . '` AS v FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC',
                    [$sid]
                );
                $series = [];
                foreach ($rows as $r) {
                    $series[(int) $r['minute_idx']] = (float) $r['v'];
                }
                if (count($series) < 2) {
                    continue;
                }
                $maxIdx = max(array_keys($series));
                for ($i = $window; $i <= $maxIdx; $i++) {
                    if (!isset($series[$i])) {
                        continue;
                    }
                    $peak = 0.0;
                    for ($k = $i - $window; $k <= $i; $k++) {
                        if (isset($series[$k]) && $series[$k] > $peak) {
                            $peak = $series[$k];
                        }
                    }
                    $cur = $series[$i];
                    if ($peak <= 0) {
                        continue;
                    }
                    $dropPct = ($peak - $cur) / $peak * 100;
                    if ($dropPct >= $threshold) {
                        $hits++;
                        if ($firstHitAt === null) {
                            $firstHitAt = (string) $s['started_at'];
                        }
                        if (count($samples) < 5) {
                            $samples[] = sprintf(
                                '%s · 第 %d 分钟 · %s 由 %s 降至 %s（-%.1f%%）',
                                fmt_dt((string) $s['started_at'], 'm-d H:i'),
                                $i,
                                AlertEngine::METRICS[$metric],
                                self::fmtMetric($metric, $peak),
                                self::fmtMetric($metric, $cur),
                                $dropPct
                            );
                        }
                        break;
                    }
                }
            } else {
                $val = self::sessionMetricValue($s, $metric);
                if ($val === null) {
                    continue;
                }
                $hit = $op === 'gt' ? $val > $threshold : $val < $threshold;
                if ($hit) {
                    $hits++;
                    if ($firstHitAt === null) {
                        $firstHitAt = (string) $s['started_at'];
                    }
                    if (count($samples) < 5) {
                        $samples[] = sprintf(
                            '%s · %s = %s，%s %s',
                            fmt_dt((string) $s['started_at'], 'm-d H:i'),
                            AlertEngine::METRICS[$metric],
                            self::fmtMetric($metric, $val),
                            $op === 'gt' ? '高于阈值' : '低于阈值',
                            self::fmtMetric($metric, $threshold)
                        );
                    }
                }
            }
        }

        self::jsonOut([
            'ok' => true,
            'hits' => $hits,
            'samples' => $samples,
            'note' => '样本 ' . $sampleCount . ' 场',
            'first_hit_at' => $firstHitAt,
            'window_min' => $window,
        ]);
    }

    /** 场次级指标取值（与 AlertEngine::evaluate 的 gt/lt 口径一致） */
    private static function sessionMetricValue(array $s, string $metric): ?float
    {
        switch ($metric) {
            case 'gmv':
                return (float) $s['gmv'];
            case 'conversion_rate':
                return (float) $s['conversion_rate'] * 100;
            case 'peak_online':
                return (float) $s['peak_online'];
            case 'avg_stay_sec':
                return (float) $s['avg_stay_sec'];
            case 'online_viewers':
                return (float) ($s['avg_online'] ?? 0);
        }
        return null;
    }

    /** 备注：≤200 字 */
    private static function noteOf(): string
    {
        return mb_substr(trim((string) Request::input('note', '')), 0, 200);
    }

    /** 按指标口径格式化回测样本里的数值（GMV 元 / 转化率 % / 停留时长 / 人数） */
    private static function fmtMetric(string $metric, float $value): string
    {
        switch ($metric) {
            case 'gmv':
                return fmt_money($value);
            case 'conversion_rate':
                return number_format($value, 2) . '%';
            case 'avg_stay_sec':
                return fmt_duration((int) round($value));
        }
        return number_format($value, 0) . ' 人';
    }

    /** JSON 输出（带 JSON_HEX_TAG，避免 </script> 注入） */
    private static function jsonOut(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        exit;
    }
}

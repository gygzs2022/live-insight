<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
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
use App\Services\Analytics\Summary as MetricSummary;

final class SessionController
{
    public function index(array $params): void
    {
        Auth::requireLogin();

        $platform = (string) Request::query('platform', '');
        $roomId = (int) Request::query('room_id', 0);
        $q = trim((string) Request::query('q', ''));
        $from = (string) Request::query('from', '');
        $to = (string) Request::query('to', '');
        $source = (string) Request::query('source', '');
        $sortKey = (string) Request::query('sort', '');
        $dir = strtolower((string) Request::query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $page = max(1, (int) Request::query('page', 1));
        $per = 15;

        $sources = ['manual', 'csv', 'mock', 'douyin_api', 'kuaishou_api', 'api', 'browser'];
        if (!in_array($source, $sources, true)) {
            $source = '';
        }

        // 只允许白名单列排序，避免拼接注入
        $sortable = [
            'started_at' => 's.started_at',
            'gmv' => 's.gmv',
            'peak' => 's.peak_online',
            'peak_online' => 's.peak_online',
            'uv' => 's.uv',
            'cvr' => 's.conversion_rate',
            'conversion_rate' => 's.conversion_rate',
            'quality' => 's.quality_score',
            'quality_score' => 's.quality_score',
        ];
        if (!isset($sortable[$sortKey])) {
            $sortKey = '';
        }
        $orderBy = $sortKey !== ''
            ? $sortable[$sortKey] . ' ' . strtoupper($dir) . ', s.id DESC'
            : 's.started_at DESC';

        // 软删除的场次不再出现在列表/统计里（数据仍在库中，可恢复）
        $where = ['s.deleted_at IS NULL'];
        $args = [];
        if ($platform !== '') {
            $where[] = 'r.platform = ?';
            $args[] = $platform;
        }
        if ($roomId > 0) {
            $where[] = 'r.id = ?';
            $args[] = $roomId;
        }
        if ($q !== '') {
            $where[] = '(s.title LIKE ? OR r.room_name LIKE ? OR r.anchor_name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like);
        }
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where[] = 's.started_at >= ?';
            $args[] = $from . ' 00:00:00';
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where[] = 's.started_at <= ?';
            $args[] = $to . ' 23:59:59';
        }
        if ($source !== '') {
            $where[] = 's.source = ?';
            $args[] = $source;
        }
        $w = implode(' AND ', $where);

        $total = (int) Db::value(
            "SELECT COUNT(*) FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE $w", $args
        );
        $pages = max(1, (int) ceil($total / $per));
        $page = min($page, $pages);
        $offset = ($page - 1) * $per;

        $sessions = Db::all(
            "SELECT s.*, r.platform, r.room_name, r.anchor_name,
                    (SELECT COUNT(*) FROM anomaly_event a WHERE a.session_id = s.id) AS anomaly_count,
                    (SELECT COUNT(*) FROM ai_summary ai WHERE ai.session_id = s.id) AS ai_count
             FROM live_session s JOIN live_room r ON r.id = s.room_id
             WHERE $w ORDER BY $orderBy LIMIT $per OFFSET $offset", $args
        );

        $rooms = Db::all('SELECT id, platform, room_name, anchor_name FROM live_room ORDER BY platform, room_name');
        $agg = Db::one(
            "SELECT COUNT(*) c, COALESCE(SUM(gmv),0) gmv, COALESCE(AVG(peak_online),0) peak, COALESCE(AVG(conversion_rate),0) cvr
             FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE $w", $args
        ) ?: [];

        View::render('sessions/index', [
            'title' => '场次复盘',
            'crumb' => '共 ' . $total . ' 场 · 按开播时间倒序',
            'sessions' => $sessions,
            'rooms' => $rooms,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'filters' => [
                'platform' => $platform,
                'roomId' => $roomId,
                'q' => $q,
                'from' => $from,
                'to' => $to,
                'source' => $source,
                'sort' => $sortKey,
                'dir' => $dir,
            ],
            'agg' => $agg,
        ]);
    }

    public function show(array $params): void
    {
        Auth::requireLogin();
        $id = (int) ($params['id'] ?? 0);
        $session = $this->load($id);
        if (!$session) {
            abort(404, '场次不存在或已被删除');
            return;
        }

        $this->ensureAnalysis($id);

        $facts = Db::all('SELECT * FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC', [$id]);
        $proc = [];
        foreach (Db::all('SELECT * FROM metric_processed WHERE session_id = ? ORDER BY minute_idx ASC', [$id]) as $p) {
            $proc[(int) $p['minute_idx']] = $p;
        }
        $anomalies = Db::all('SELECT * FROM anomaly_event WHERE session_id = ? ORDER BY minute_idx ASC', [$id]);
        $peaks = Db::all('SELECT * FROM peak_valley WHERE session_id = ? AND type = "peak" ORDER BY minute_idx ASC', [$id]);
        $valleys = Db::all('SELECT * FROM peak_valley WHERE session_id = ? AND type = "valley" ORDER BY minute_idx ASC', [$id]);

        $labels = [];
        $onlineRaw = [];
        $onlineSm = [];
        $gmvSeries = [];
        $commentSeries = [];
        $clickSeries = [];
        foreach ($facts as $f) {
            $mi = (int) $f['minute_idx'];
            $labels[] = $this->labelFor((string) $f['ts'], (string) $session['started_at'], $mi);
            $onlineRaw[] = (int) $f['online_viewers'];
            $onlineSm[] = isset($proc[$mi]) ? round((float) $proc[$mi]['online_sm'], 1) : (int) $f['online_viewers'];
            $gmvSeries[] = round((float) $f['gmv'], 2);
            $commentSeries[] = (int) $f['comments'];
            $clickSeries[] = (int) $f['product_clicks'];
        }

        $markers = array_map(static fn ($a) => [
            'index' => (int) $a['minute_idx'],
            'value' => (float) $a['value'],
            'color' => $a['direction'] === 'down' ? '#f2555a' : '#f5a524',
        ], $anomalies);

        $segments = Db::all('SELECT * FROM segment_result WHERE session_id = ? ORDER BY segment_no ASC', [$id]);
        $funnelRow = Db::one('SELECT * FROM analysis_run WHERE session_id = ? AND type = "funnel" ORDER BY id DESC LIMIT 1', [$id]);
        $corrRow = Db::one('SELECT * FROM analysis_run WHERE session_id = ? AND type IN ("corr","correlation") ORDER BY id DESC LIMIT 1', [$id]);
        $forecastRow = Db::one('SELECT * FROM forecast_result WHERE room_id = ? ORDER BY id DESC LIMIT 1', [(int) $session['room_id']]);
        $qualityRow = Db::one('SELECT * FROM analysis_run WHERE session_id = ? AND type = "clean" ORDER BY id DESC LIMIT 1', [$id]);

        $funnel = $funnelRow ? json_decode((string) $funnelRow['result'], true) : null;
        $corr = $corrRow ? json_decode((string) $corrRow['result'], true) : null;
        $quality = $qualityRow ? (json_decode((string) $qualityRow['result'], true)['quality'] ?? null) : null;

        $aiLatest = Db::one('SELECT * FROM ai_summary WHERE session_id = ? ORDER BY id DESC LIMIT 1', [$id]);

        $metrics = $this->derivedMetrics($session, $facts);

        // 数据等级（A 平台接口 / B 人工或第三方导入 / C 演示或模拟），缺失按 B
        $grade = strtoupper(trim((string) ($session['data_grade'] ?? '')));
        if (!in_array($grade, ['A', 'B', 'C'], true)) {
            $grade = 'B';
        }
        $isDeleted = !empty($session['deleted_at']);
        $reviewNote = (string) ($session['review_note'] ?? '');
        $reviewedAt = !empty($session['reviewed_at']) ? (string) $session['reviewed_at'] : null;
        $reviewedBy = !empty($session['reviewed_by_name']) ? (string) $session['reviewed_by_name'] : null;

        // 数据截止 = 最后一条分钟明细的 ts；无明细时退到结束时间
        $dataCutoff = null;
        if ($facts !== []) {
            $last = $facts[count($facts) - 1];
            $dataCutoff = (string) $last['ts'];
        } elseif (!empty($session['ended_at'])) {
            $dataCutoff = (string) $session['ended_at'];
        }

        // 异常点「展开 ±10 分钟」上下文：一次性算完，避免视图里 N+1 查询
        $anomalyContext = $this->anomalyContextMap($id, $anomalies);

        // 抖店订单归因（订单级通道开启后才有数据；没有就整块不渲染）
        $shopOrders = [];
        $shopStats = ['count' => 0, 'gmv' => 0.0, 'enabled' => false];
        if (Db::tableExists('shop_order')) {
            $shopStats['enabled'] = true;
            $attrCount = (int) ($session['order_attr_count'] ?? 0);
            $attrGmv = (float) ($session['order_attr_gmv'] ?? 0);
            $shopOrders = \App\Services\Shop\ShopOrderSync::sessionOrders($id, 10);
            $shopStats['count'] = $attrCount > 0 ? $attrCount : count($shopOrders);
            $shopStats['gmv'] = $attrGmv > 0 ? $attrGmv : array_sum(array_map(static fn ($o) => (float) $o['pay_amount'], $shopOrders));
            $shopStats['attributed_at'] = $session['order_attr_at'] ?? null;
        }

        View::render('sessions/show', [
            'title' => ($session['title'] ?: '未命名场次'),
            'crumb' => platform_label((string) $session['platform']) . ' · ' . $session['room_name'] . ' · ' . fmt_dt((string) $session['started_at'], 'Y-m-d H:i'),
            'session' => $session,
            'facts' => $facts,
            'anomalies' => $anomalies,
            'peaks' => $peaks,
            'valleys' => $valleys,
            'segments' => $segments,
            'funnel' => $funnel,
            'corr' => $corr,
            'forecast' => $forecastRow,
            'quality' => $quality,
            'aiLatest' => $aiLatest,
            'metrics' => $metrics,
            'grade' => $grade,
            'isDeleted' => $isDeleted,
            'reviewNote' => $reviewNote,
            'reviewedAt' => $reviewedAt,
            'reviewedBy' => $reviewedBy,
            'dataCutoff' => $dataCutoff,
            'anomalyContext' => $anomalyContext,
            'shopOrders' => $shopOrders,
            'shopStats' => $shopStats,
            'charts' => [
                'online' => [
                    'labels' => $labels,
                    'series' => [
                        ['name' => '在线人数', 'color' => '#4c7bff', 'data' => $onlineRaw],
                        ['name' => '平滑后', 'color' => '#22d3ee', 'data' => $onlineSm, 'area' => false],
                    ],
                    'markers' => $markers,
                ],
                'gmv' => [
                    'labels' => $labels,
                    'series' => [
                        ['name' => '分钟 GMV', 'color' => '#8b5cf6', 'data' => $gmvSeries],
                    ],
                ],
                'engage' => [
                    'labels' => $labels,
                    'series' => [
                        ['name' => '评论数', 'color' => '#2ecc8f', 'data' => $commentSeries],
                        ['name' => '商品点击', 'color' => '#f5a524', 'data' => $clickSeries, 'area' => false],
                    ],
                ],
            ],
        ]);
    }

    /** POST /sessions/{id}/analyze —— 重算全部算法 */
    public function analyze(array $params): void
    {
        Auth::requirePerm('analytics');
        $id = (int) ($params['id'] ?? 0);
        $session = $this->load($id);
        if (!$session) {
            abort(404, '场次不存在');
            return;
        }
        if (count(Db::all('SELECT id FROM metric_fact WHERE session_id = ? LIMIT 1', [$id])) === 0) {
            $this->flash('error', '该场次没有分钟级数据，无法做行为挖掘分析');
            Response::redirect('/sessions/' . $id);
            return;
        }
        $t0 = microtime(true);
        $errors = [];
        foreach ([
            '清洗' => static fn () => Cleaner::run($id),
            '特征' => static fn () => Features::build($id),
            '异常' => static fn () => Anomaly::detect($id),
            '峰谷' => static fn () => PeakFinder::find($id),
            '分层' => static fn () => Segmenter::run($id),
            '漏斗' => static fn () => Funnel::run($id),
            '相关' => static fn () => Correlation::run($id),
            '聚类' => static fn () => Clusterer::run($id),
            '回归' => static fn () => Regression::fit((int) $session['room_id'], $id),
            '预测' => static fn () => Forecaster::nextSession((int) $session['room_id'], $id),
            '告警' => static fn () => \App\Services\AlertEngine::evaluate($id),
        ] as $name => $fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $errors[] = $name . '：' . $e->getMessage();
            }
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);
        Audit::log('session.analyze', 'session', (string) $id, ['ms' => $ms, 'errors' => $errors]);
        if ($errors) {
            $this->flash('warn', '分析完成但有 ' . count($errors) . ' 项异常：' . implode('；', array_slice($errors, 0, 3)));
        } else {
            $this->flash('success', '已重算全部分析（' . $ms . 'ms）：清洗、特征、异常、峰谷、分层、漏斗、相关性、聚类、回归、下一场预测、告警评估');
        }
        Response::redirect('/sessions/' . $id);
    }

    /** POST /sessions/{id}/delete —— 软删除：只标记，分钟数据与分析结果保留可恢复 */
    public function destroy(array $params): void
    {
        Auth::requirePerm('session.write');
        $id = (int) ($params['id'] ?? 0);
        $s = $this->load($id);
        if (!$s) {
            abort(404, '场次不存在');
            return;
        }
        if (!empty($s['deleted_at'])) {
            $this->flash('info', '该场次已删除，可在数据库恢复');
            Response::redirect('/sessions');
            return;
        }
        Db::exec(
            'UPDATE live_session SET deleted_at = NOW(), deleted_by = ? WHERE id = ?',
            [Auth::id(), $id]
        );
        Audit::log('session.delete', 'session', (string) $id, ['title' => $s['title'], 'soft' => true]);
        $this->flash('success', '已删除，可在数据库恢复');
        Response::redirect('/sessions');
    }

    /** POST /sessions/{id}/note —— 保存复盘结论（≤2000 字，空内容视为清空） */
    public function saveNote(array $params): void
    {
        Auth::requireLogin();
        Auth::requirePerm('session.write');
        $id = (int) ($params['id'] ?? 0);
        $session = $this->load($id);
        if (!$session) {
            abort(404, '场次不存在');
            return;
        }
        $note = trim((string) Request::input('note', ''));
        if (mb_strlen($note, 'UTF-8') > 2000) {
            $note = mb_substr($note, 0, 2000, 'UTF-8');
        }
        Db::exec(
            'UPDATE live_session SET review_note = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?',
            [$note === '' ? null : $note, Auth::id(), $id]
        );
        Audit::log('session.note', 'session', (string) $id, ['len' => mb_strlen($note, 'UTF-8')]);
        $this->flash('success', '复盘结论已保存');
        Response::redirect('/sessions/' . $id . '#review');
    }

    // ---------------------------------------------------------------- 内部
    public function load(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return Db::one(
            'SELECT s.*, r.platform, r.room_id AS platform_room_id, r.room_name, r.anchor_name, r.category,
                    u.display_name AS reviewed_by_name
             FROM live_session s
             JOIN live_room r ON r.id = s.room_id
             LEFT JOIN app_user u ON u.id = s.reviewed_by
             WHERE s.id = ?', [$id]
        );
    }

    /** 无分析结果时自动跑一遍（页面打开即可看，失败不阻断） */
    private function ensureAnalysis(int $id): void
    {
        $factCount = (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$id]);
        if ($factCount === 0) {
            return;
        }
        $procCount = (int) Db::value('SELECT COUNT(*) FROM metric_processed WHERE session_id = ?', [$id]);
        $session = Db::one('SELECT room_id FROM live_session WHERE id = ?', [$id]);
        try {
            if ($procCount < $factCount) {
                Cleaner::run($id);
                Features::build($id);
            }
            if ((int) Db::value('SELECT COUNT(*) FROM anomaly_event WHERE session_id = ?', [$id]) === 0) {
                Anomaly::detect($id);
            }
            if ((int) Db::value('SELECT COUNT(*) FROM peak_valley WHERE session_id = ?', [$id]) === 0) {
                PeakFinder::find($id);
            }
            if ((int) Db::value('SELECT COUNT(*) FROM segment_result WHERE session_id = ?', [$id]) === 0) {
                Segmenter::run($id);
            }
            if (!Db::one('SELECT id FROM analysis_run WHERE session_id = ? AND type = "funnel" LIMIT 1', [$id])) {
                Funnel::run($id);
            }
            if (!Db::one('SELECT id FROM analysis_run WHERE session_id = ? AND type IN ("corr","correlation") LIMIT 1', [$id])) {
                Correlation::run($id);
            }
            if (!Db::one('SELECT id FROM analysis_run WHERE session_id = ? AND type = "cluster" LIMIT 1', [$id])) {
                Clusterer::run($id);
            }
            if (!Db::one('SELECT id FROM analysis_run WHERE session_id = ? AND type = "regression" LIMIT 1', [$id])) {
                Regression::fit((int) $session['room_id'], $id);
            }
            if ($session && !Db::one('SELECT id FROM forecast_result WHERE room_id = ? LIMIT 1', [(int) $session['room_id']])) {
                Forecaster::nextSession((int) $session['room_id'], $id);
            }
        } catch (\Throwable $e) {
            \App\Core\Log::warn('analysis auto-run failed: ' . $e->getMessage() . ' @session ' . $id);
        }
    }

    /**
     * 某个异常分钟前后 ±$window 分钟的分钟级明细（供页面「展开 ±10 分钟」）。
     * 只取页面需要的列，返回按 minute_idx 升序的数组。
     */
    public static function anomalyContext(int $sessionId, int $minuteIdx, int $window = 10): array
    {
        if ($sessionId <= 0) {
            return [];
        }
        $w = max(1, $window);
        return Db::all(
            'SELECT minute_idx, ts, online_viewers, product_clicks, orders, gmv, comments
             FROM metric_fact WHERE session_id = ? AND minute_idx BETWEEN ? AND ?
             ORDER BY minute_idx ASC',
            [$sessionId, max(0, $minuteIdx - $w), $minuteIdx + $w]
        );
    }

    /**
     * 全部异常点的上下文一次性取回（最多 20 个异常点，单条 SQL + 内存切片，避免 N+1）。
     * @return array<int, array<int, array<string, mixed>>> minute_idx => rows
     */
    private function anomalyContextMap(int $sessionId, array $anomalies): array
    {
        $points = [];
        foreach ($anomalies as $a) {
            $mi = (int) ($a['minute_idx'] ?? -1);
            if ($mi >= 0) {
                $points[$mi] = true;
            }
        }
        $points = array_slice(array_keys($points), 0, 20);
        if ($points === []) {
            return [];
        }
        sort($points);
        $from = max(0, min($points) - 10);
        $to = max($points) + 10;
        $rows = Db::all(
            'SELECT minute_idx, ts, online_viewers, product_clicks, orders, gmv, comments
             FROM metric_fact WHERE session_id = ? AND minute_idx BETWEEN ? AND ?
             ORDER BY minute_idx ASC',
            [$sessionId, $from, $to]
        );
        $out = [];
        foreach ($points as $p) {
            $ctx = [];
            foreach ($rows as $r) {
                $mi = (int) $r['minute_idx'];
                if ($mi < $p - 10 || $mi > $p + 10) {
                    continue;
                }
                $ctx[] = [
                    'minute_idx' => $mi,
                    'ts' => (string) $r['ts'],
                    'online_viewers' => (int) $r['online_viewers'],
                    'product_clicks' => (int) $r['product_clicks'],
                    'orders' => (int) $r['orders'],
                    'gmv' => round((float) $r['gmv'], 2),
                    'comments' => (int) $r['comments'],
                ];
            }
            $out[$p] = $ctx;
        }
        return $out;
    }

    private function labelFor(string $ts, string $startedAt, int $minuteIdx): string
    {
        $t = strtotime($ts);
        if ($t === false) {
            return '+' . $minuteIdx . 'm';
        }
        return date('H:i', $t);
    }

    /** 场次级派生指标（不落库，页面展示用） */
    private function derivedMetrics(array $s, array $facts): array
    {
        $n = count($facts);
        $gmv = (float) $s['gmv'];
        $uv = max(1, (int) $s['uv']);
        $peak = (int) $s['peak_online'];
        $comments = (int) $s['comments'];
        $likes = (int) $s['likes'];
        $shares = (int) $s['shares'];
        $engagement = $comments + $likes + $shares;
        $interactionRate = $uv > 0 ? $engagement / $uv : 0;
        $gmvPerCapita = $uv > 0 ? $gmv / $uv : 0;

        // 掉人点（连续 3 分钟净流出）
        $drops = [];
        $streak = 0;
        foreach ($facts as $i => $f) {
            $net = (int) $f['entering'] - (int) $f['leaving'];
            if ($net < 0) {
                $streak++;
            } else {
                $streak = 0;
                continue;
            }
            if ($streak >= 3) {
                $drops[$i] = ['minute' => (int) $f['minute_idx'], 'ts' => (string) $f['ts'], 'online' => (int) $f['online_viewers'], 'net' => $net, 'streak' => $streak];
            }
        }
        $drops = array_values($drops);
        usort($drops, static fn ($a, $b) => $a['net'] <=> $b['net']);
        $drops = array_slice($drops, 0, 5);

        // 短停留占比（估算：停留 < 60s 视为短停留，用进出与在线推导）
        $shortStay = 0.0;
        if ($n > 0 && (int) $s['avg_stay_sec'] > 0) {
            $shortStay = max(0.0, min(1.0, 1 - ((int) $s['avg_stay_sec'] / 600)));
        }

        return [
            'rows' => $n,
            'interaction_rate' => $interactionRate,
            'gmv_per_capita' => $gmvPerCapita,
            'gmv_per_thousand' => $uv > 0 ? $gmv / $uv * 1000 : 0,
            'drops' => $drops,
            'short_stay' => $shortStay,
            'engagement' => $engagement,
            'follow_rate' => $uv > 0 ? (int) $s['new_followers'] / $uv : 0,
            'rpm' => $uv > 0 ? $gmv / $uv * 1000 : 0,
        ];
    }

    private function flash(string $type, string $msg): void
    {
        \App\Core\Session::flash($type, $msg);
    }
}

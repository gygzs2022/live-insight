<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Services\Ai\AiService;
use App\Services\SessionIngestor;
use App\Services\AlertEngine;

/**
 * 对外 REST API —— token 鉴权，供 AI Agent / BI / 第三方系统读取直播间数据
 *
 * 认证：Authorization: Bearer lk_xxx（或 X-API-Key / ?api_key=）
 * 权限：read（读取）、write（写入导入）、ai（AI 总结与追问）
 * 版本：/api/v1
 */
final class ApiController
{
    /** @var array<string,mixed> */
    private static array $token = [];

    // ---------------------------------------------------------------- meta

    public function health(array $params): void
    {
        $dbOk = true;
        try {
            Db::value('SELECT 1');
        } catch (\Throwable $e) {
            $dbOk = false;
        }
        Response::json([
            'ok' => $dbOk,
            'service' => 'live-insight',
            'version' => APP_VERSION,
            'api' => 'v1',
            'time' => date('c'),
            'db' => $dbOk ? 'up' : 'down',
            'sessions' => $dbOk ? (int) Db::value('SELECT COUNT(*) FROM live_session WHERE deleted_at IS NULL') : 0,
            'auth' => 'Bearer token (see /settings → API 令牌)',
        ], $dbOk ? 200 : 503);
    }

    // -------------------------------------------------------------- read

    public function sessions(array $params): void
    {
        $this->auth('read');
        $limit = max(1, min(100, Request::int('limit', 20)));
        $offset = max(0, Request::int('offset', 0));
        $where = ['s.deleted_at IS NULL'];
        $args = [];
        if (($p = Request::string('platform')) !== '') {
            $where[] = 'r.platform = :platform';
            $args['platform'] = $p;
        }
        if (($rid = Request::string('room_id')) !== '') {
            $where[] = 'r.room_id = :room_id';
            $args['room_id'] = $rid;
        }
        if (($from = Request::string('from')) !== '') {
            $where[] = 's.started_at >= :from';
            $args['from'] = $from . ' 00:00:00';
        }
        if (($to = Request::string('to')) !== '') {
            $where[] = 's.started_at <= :to';
            $args['to'] = $to . ' 23:59:59';
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) Db::value("SELECT COUNT(*) FROM live_session s JOIN live_room r ON r.id = s.room_id $w", $args);

        $sql = "SELECT s.id, s.session_no, s.title, s.started_at, s.duration_sec, s.viewers_total, s.uv,
                       s.peak_online, s.avg_online, s.avg_stay_sec, s.new_followers, s.order_count, s.gmv,
                       s.conversion_rate, s.quality_score, s.source,
                       r.platform, r.room_id AS platform_room_id, r.room_name, r.anchor_name, r.category
                FROM live_session s JOIN live_room r ON r.id = s.room_id
                $w ORDER BY s.started_at DESC, s.id DESC LIMIT $limit OFFSET $offset";
        $rows = Db::all($sql, $args);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['gmv'] = (float) $r['gmv'];
            $r['conversion_rate'] = (float) $r['conversion_rate'];
            $r['platform_label'] = platform_label((string) $r['platform']);
        }
        unset($r);

        Response::json(['ok' => true, 'total' => $total, 'limit' => $limit, 'offset' => $offset, 'data' => $rows]);
    }

    public function session(array $params): void
    {
        $this->auth('read');
        $s = $this->loadSession((int) ($params['id'] ?? 0));
        if (!$s) {
            Response::json(['ok' => false, 'error' => '场次不存在'], 404);
        }
        $ai = Db::one('SELECT style, provider, model, content_json, created_at FROM ai_summary WHERE session_id = ? AND status = ? ORDER BY id DESC LIMIT 1', [$s['id'], 'ok']);
        Response::json([
            'ok' => true,
            'data' => [
                'session' => $s,
                'kpi' => $this->kpi($s),
                'counts' => [
                    'minutes' => (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$s['id']]),
                    'anomalies' => (int) Db::value('SELECT COUNT(*) FROM anomaly_event WHERE session_id = ?', [$s['id']]),
                    'peaks' => (int) Db::value('SELECT COUNT(*) FROM peak_valley WHERE session_id = ?', [$s['id']]),
                ],
                'latest_ai' => $ai ? [
                    'style' => $ai['style'],
                    'provider' => $ai['provider'],
                    'model' => $ai['model'],
                    'summary' => json_decode((string) $ai['content_json'], true),
                    'created_at' => $ai['created_at'],
                ] : null,
            ],
        ]);
    }

    public function metrics(array $params): void
    {
        $this->auth('read');
        $s = $this->loadSession((int) ($params['id'] ?? 0));
        if (!$s) {
            Response::json(['ok' => false, 'error' => '场次不存在'], 404);
        }
        $rows = Db::all(
            'SELECT f.minute_idx, f.online_viewers, f.entering, f.leaving, f.product_clicks, f.orders, f.gmv,
                    f.comments, f.likes, f.shares, f.followers_added, f.is_filled,
                    p.online_sm, p.momentum, p.engage_score, p.quality_flag
             FROM metric_fact f LEFT JOIN metric_processed p ON p.session_id = f.session_id AND p.minute_idx = f.minute_idx
             WHERE f.session_id = ? ORDER BY f.minute_idx ASC LIMIT 3000',
            [$s['id']]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'm' => (int) $r['minute_idx'],
                'online' => (int) $r['online_viewers'],
                'online_sm' => $r['online_sm'] === null ? null : (int) $r['online_sm'],
                'in' => (int) $r['entering'],
                'out' => (int) $r['leaving'],
                'clicks' => (int) $r['product_clicks'],
                'orders' => (int) $r['orders'],
                'gmv' => round((float) $r['gmv'], 2),
                'comments' => (int) $r['comments'],
                'likes' => (int) $r['likes'],
                'shares' => (int) $r['shares'],
                'follows' => (int) $r['followers_added'],
                'momentum' => $r['momentum'] === null ? null : round((float) $r['momentum'], 4),
                'engage' => $r['engage_score'] === null ? null : round((float) $r['engage_score'], 2),
            ];
        }
        Response::json([
            'ok' => true,
            'session_id' => $s['id'],
            'columns' => ['m=分钟序号', 'online=在线人数', 'in=进入', 'out=离开', 'clicks=商品点击', 'orders=订单', 'gmv=成交额', 'follows=新增关注'],
            'count' => count($out),
            'data' => $out,
        ]);
    }

    /**
     * AI 读取专用上下文：结构化、语义化、体量可控，适合直接拼进 Prompt。
     */
    public function context(array $params): void
    {
        $this->auth('read');
        $s = $this->loadSession((int) ($params['id'] ?? 0));
        if (!$s) {
            Response::json(['ok' => false, 'error' => '场次不存在'], 404);
        }
        $sid = (int) $s['id'];
        $facts = Db::all('SELECT * FROM metric_fact WHERE session_id = ? ORDER BY minute_idx', [$sid]);
        $procs = Db::all('SELECT * FROM metric_processed WHERE session_id = ? ORDER BY minute_idx', [$sid]);
        $anomalies = Db::all('SELECT minute_idx, metric, value, baseline, z_score, direction, level, rule, note FROM anomaly_event WHERE session_id = ? ORDER BY minute_idx LIMIT 60', [$sid]);
        $peaks = Db::all("SELECT type, minute_idx, value, prominence FROM peak_valley WHERE session_id = ? ORDER BY minute_idx", [$sid]);
        $segments = Db::all('SELECT bucket, minute_from, minute_to, share, avg_online, avg_gmv, label FROM segment_result WHERE session_id = ? ORDER BY bucket ASC, minute_from ASC', [$sid]);
        $forecast = Db::one('SELECT * FROM forecast_result WHERE room_id = ? ORDER BY id DESC LIMIT 1', [$s['room_id']]);
        $funnel = Db::one("SELECT result FROM analysis_run WHERE session_id = ? AND type = 'funnel' ORDER BY id DESC LIMIT 1", [$sid]);

        $series = [];
        foreach (array_values($facts) as $i => $f) {
            $p = $procs[$i] ?? [];
            $series[] = [
                'm' => (int) $f['minute_idx'],
                'online' => (int) $f['online_viewers'],
                'enter' => (int) $f['entering'],
                'leave' => (int) $f['leaving'],
                'clicks' => (int) $f['product_clicks'],
                'orders' => (int) $f['orders'],
                'gmv' => round((float) $f['gmv'], 2),
                'comments' => (int) $f['comments'],
                'follows' => (int) $f['followers_added'],
                'filled' => (int) $f['is_filled'],
                'smooth' => isset($p['online_sm']) ? (int) $p['online_sm'] : null,
                'momentum' => isset($p['momentum']) ? round((float) $p['momentum'], 3) : null,
                'flag' => (string) ($p['quality_flag'] ?? ''),
            ];
        }
        $maxPoints = max(30, min(600, Request::int('points', 180)));
        if (count($series) > $maxPoints) {
            $step = (int) ceil(count($series) / $maxPoints);
            $series = array_values(array_filter($series, fn ($r, $i) => $i % $step === 0, ARRAY_FILTER_USE_BOTH));
        }

        $kpi = $this->kpi($s);
        $drops = [];
        $run = 0;
        foreach ($facts as $f) {
            $net = (int) $f['entering'] - (int) $f['leaving'];
            if ($net < 0) {
                $run++;
                $drops[$run] = ['from' => (int) $f['minute_idx'] - $run + 1, 'to' => (int) $f['minute_idx'], 'net' => ($drops[$run]['net'] ?? 0) + $net];
            } else {
                $run = 0;
            }
        }
        $drops = array_values(array_filter($drops, fn ($d) => $d['net'] <= -3));
        usort($drops, fn ($a, $b) => $a['net'] <=> $b['net']);
        $drops = array_slice($drops, 0, 5);

        Response::json([
            'ok' => true,
            'generated_at' => date('c'),
            'session' => $s,
            'kpi' => $kpi,
            'timeline' => [
                'note' => 'm=分钟序号（从开播起 0 开始）；filled=1 表示平台缺失已补零；smooth=平滑值；momentum=动量',
                'points' => $series,
            ],
            'anomalies' => array_map(fn ($a) => [
                'm' => (int) $a['minute_idx'],
                'metric' => (string) $a['metric'],
                'value' => round((float) $a['value'], 2),
                'baseline' => round((float) $a['baseline'], 2),
                'z' => round((float) $a['z_score'], 2),
                'dir' => (string) $a['direction'],
                'level' => (string) $a['level'],
                'desc' => (string) $a['note'],
            ], $anomalies),
            'peaks' => $peaks,
            'segments' => $segments,
            'funnel' => $funnel ? json_decode((string) $funnel['result'], true) : null,
            'forecast' => $forecast ? [
                'target' => (string) $forecast['target'],
                'pred' => round((float) $forecast['pred_value'], 1),
                'lower' => round((float) $forecast['lower_bound'], 1),
                'upper' => round((float) $forecast['upper_bound'], 1),
                'mape' => round((float) $forecast['mape'], 2),
                'baseline_mape' => round((float) $forecast['baseline_mape'], 2),
                'model' => (string) $forecast['model'],
            ] : null,
            'drop_points' => $drops,
        ]);
    }

    public function analysis(array $params): void
    {
        $this->auth('read');
        $sid = (int) ($params['id'] ?? 0);
        $runs = Db::all('SELECT id, type, status, summary, duration_ms, created_at, result FROM analysis_run WHERE session_id = ? ORDER BY id DESC', [$sid]);
        $out = [];
        foreach ($runs as $r) {
            $out[] = [
                'id' => (int) $r['id'],
                'type' => $r['type'],
                'status' => $r['status'],
                'summary' => $r['summary'],
                'duration_ms' => (int) $r['duration_ms'],
                'created_at' => $r['created_at'],
                'result' => json_decode((string) $r['result'], true),
            ];
        }
        Response::json(['ok' => true, 'data' => $out]);
    }

    // ------------------------------------------------------------- write

    public function summary(array $params): void
    {
        $this->auth('ai');
        $sid = (int) ($params['id'] ?? 0);
        $body = Request::json() ?: [];
        $style = (string) ($body['style'] ?? Request::string('style', 'standard'));
        $force = (bool) ($body['force'] ?? Request::input('force', false));
        try {
            $res = AiService::summarize($sid, $style, $force, 0);
            Response::json(['ok' => true] + $res);
        } catch (\Throwable $e) {
            Log::error('api summary failed: ' . $e->getMessage(), ['session_id' => $sid]);
            Response::json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function chat(array $params): void
    {
        $this->auth('ai');
        $sid = (int) ($params['id'] ?? 0);
        $body = Request::json() ?: [];
        $q = trim((string) ($body['question'] ?? Request::string('question')));
        if ($q === '' || mb_strlen($q) > 500) {
            Response::json(['ok' => false, 'error' => 'question 必填且不超过 500 字'], 422);
        }
        try {
            $res = AiService::chat($sid, $q, (string) ($body['conversation_id'] ?? ''), 0);
            Response::json(['ok' => true] + $res);
        } catch (\Throwable $e) {
            Log::error('api chat failed: ' . $e->getMessage(), ['session_id' => $sid]);
            Response::json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function ingest(array $params): void
    {
        $this->auth('write');
        $payload = Request::json();
        if (!$payload) {
            Response::json(['ok' => false, 'error' => '请求体必须是 JSON 归一化载荷（见 docs/API.md）'], 400);
        }
        $source = (string) ($payload['source'] ?? 'api');
        try {
            $res = (new SessionIngestor())->ingest($payload, $source, ['note' => 'REST API']);
            AlertEngine::evaluate((int) $res['session_id']);
            Response::json(['ok' => true] + $res, 201);
        } catch (\Throwable $e) {
            Log::error('api ingest failed: ' . $e->getMessage());
            Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function ackAlert(array $params): void
    {
        $this->auth('write');
        $id = (int) ($params['id'] ?? 0);
        $row = Db::one('SELECT * FROM alert_event WHERE id = ?', [$id]);
        if (!$row) {
            Response::json(['ok' => false, 'error' => '告警不存在'], 404);
        }
        Db::update('alert_event', ['status' => 'ack'], 'id = ?', [$id]);
        Response::json(['ok' => true, 'id' => $id, 'status' => 'ack']);
    }

    // ------------------------------------------------------------ helpers

    private function auth(string $scope): void
    {
        $token = Auth::apiToken();
        if (!$token) {
            Response::json(['ok' => false, 'error' => '未授权：请提供 Bearer 令牌（在系统设置→API 令牌创建）'], 401);
        }
        $scopes = array_map('trim', explode(',', (string) $token['scopes']));
        if (!in_array($scope, $scopes, true) && !in_array('*', $scopes, true)) {
            Response::json(['ok' => false, 'error' => '令牌权限不足，需要 scope=' . $scope], 403);
        }
        self::$token = $token;
    }

    private function loadSession(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $s = Db::one(
            'SELECT s.*, r.platform, r.room_id AS platform_room_id, r.room_name, r.anchor_name, r.category
             FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE s.id = ? AND s.deleted_at IS NULL',
            [$id]
        );
        if (!$s) {
            return null;
        }
        foreach (['id', 'room_id', 'duration_sec', 'viewers_total', 'uv', 'peak_online', 'avg_online', 'avg_stay_sec', 'new_followers', 'likes', 'comments', 'shares', 'order_count', 'click_count'] as $k) {
            if (isset($s[$k])) {
                $s[$k] = (int) $s[$k];
            }
        }
        foreach (['gmv', 'gift_value', 'conversion_rate', 'click_rate', 'quality_score'] as $k) {
            if (isset($s[$k])) {
                $s[$k] = round((float) $s[$k], 4);
            }
        }
        $s['platform_label'] = platform_label((string) $s['platform']);
        return $s;
    }

    private function kpi(array $s): array
    {
        $gmv = (float) $s['gmv'];
        $uv = max(1, (int) $s['uv']);
        $stay = (int) $s['avg_stay_sec'];
        return [
            'viewers_total' => (int) $s['viewers_total'],
            'uv' => (int) $s['uv'],
            'peak_online' => (int) $s['peak_online'],
            'avg_online' => (int) $s['avg_online'],
            'avg_stay_sec' => $stay,
            'avg_stay_text' => fmt_duration($stay),
            'short_stay_ratio' => round(max(0, 1 - $stay / 600), 3),
            'gmv' => round($gmv, 2),
            'orders' => (int) $s['order_count'],
            'conversion_rate' => round((float) $s['conversion_rate'], 4),
            'gmv_per_capita' => round($gmv / $uv, 2),
            'rpm' => round($gmv / $uv * 1000, 2),
            'new_followers' => (int) $s['new_followers'],
            'likes' => (int) $s['likes'],
            'comments' => (int) $s['comments'],
            'shares' => (int) $s['shares'],
            'interaction_rate' => round(((int) $s['likes'] + (int) $s['comments']) / $uv, 4),
            'quality_score' => round((float) $s['quality_score'], 1),
            'duration_sec' => (int) $s['duration_sec'],
            'duration_text' => fmt_duration((int) $s['duration_sec']),
        ];
    }
}

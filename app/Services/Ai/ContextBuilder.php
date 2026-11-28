<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Db;
use App\Core\Log;

/**
 * AI 分析上下文构建器。
 *
 * 职责：把「一场直播」整理成 AI 与规则引擎都能直接消费的结构化上下文。
 * 原则：**不硬依赖其他模块**——所有数据优先自己用 Db 查；
 *      若分析模块（App\Services\Analytics\Summary）已就绪，则优先采用它的口径。
 *
 * 上下文结构（build 返回）：
 *  session      场次 + 直播间/平台/主播信息
 *  derived      派生指标（峰值/均值/谷值/最大回落/GMV/互动/GMV 效率/波动/留存…）
 *  series       分钟级序列（精简字段，time 为 H:i）
 *  buckets      5 分钟分桶（阶段复盘用）
 *  anomalies    异常事件（表里有就用表，没有则内置滚动 z-score 检测）
 *  peaks        峰谷（表里有就用表，没有则内置局部极值 + 15% prominence）
 *  history      同直播间历史场次（按时间升序，含本场对其的环比）
 *  compare      与上一场的环比（可能为空）
 *  forecast     下一场在线人数预判（forecast_result 优先，否则历史线性趋势）
 *  segments     时段价值分层（segment_result，可空）
 *  correlation  相关性（analysis_run(type=correlation) 优先，否则内置 Pearson）
 *  meta         构建信息（truncated 等由 compact 填写）
 */
final class ContextBuilder
{
    /** 单场最多读取的分钟行数，防御异常大表 */
    private const MAX_SERIES = 360;

    /** 分钟字段中文名，供规则引擎与提示词复用 */
    private const METRIC_LABELS = [
        'online_viewers'  => '在线人数',
        'online'          => '在线人数',
        'gmv'             => '成交额',
        'orders'          => '订单数',
        'product_clicks'  => '商品点击',
        'clicks'          => '商品点击',
        'comments'        => '评论',
        'likes'           => '点赞',
        'shares'          => '分享',
        'entering'        => '进场',
        'leaving'         => '离场',
        'followers_added' => '涨粉',
    ];

    /**
     * 构建一场直播的完整上下文。
     *
     * @throws \RuntimeException 场次不存在
     */
    public static function build(int $sessionId): array
    {
        $session = self::loadSession($sessionId);
        if ($session === null) {
            throw new \RuntimeException('场次不存在或已被删除（session_id=' . $sessionId . '）');
        }

        $series = self::loadSeries($sessionId);
        $seriesSource = $series !== [] ? 'metric_fact' : 'none';

        // 分析模块存在则优先采用（同一场次的清洗序列/口径），失败则回退到直查。
        // 注意：不能无条件替换——分析模块给前端的序列是降采样版本，可能缺少点赞/分享等
        // 互动字段，覆盖后会让我们算出的互动率与健康分失真（踩过：点赞/分享被填成 0，
        // 互动率从 13.6% 掉到 3.3%）。因此这里做可用性校验，字段齐全才采纳。
        $analytics = self::analyticsMetrics($sessionId);
        if ($analytics !== null) {
            if (!empty($analytics['series']) && is_array($analytics['series'])) {
                $alt = self::normalizeSeries($analytics['series']);
                if (self::analyticsSeriesUsable($analytics['series'], $alt, $series)) {
                    $series = $alt;
                    $seriesSource = 'analytics';
                }
            }
            if (!empty($analytics['session']) && is_array($analytics['session'])) {
                $session = self::normalizeSession(array_merge($analytics['session'], $session));
            }
        }

        $derived     = self::derive($session, $series);
        $derived['series_source'] = $seriesSource;
        $buckets     = self::bucketize($series);
        $anomalies   = self::loadAnomalies($sessionId);
        $peaks       = self::loadPeaks($sessionId, $series, $derived);
        $history     = self::loadHistory($session);
        $compare     = self::compare($session, $history, $derived);
        $forecast    = self::loadForecast($session, $history, $derived);
        $segments    = self::loadSegments($sessionId);
        $correlation = self::loadCorrelation($sessionId, $series);

        return [
            'session'     => $session,
            'derived'     => $derived,
            'series'      => $series,
            'buckets'     => $buckets,
            'anomalies'   => $anomalies,
            'peaks'       => $peaks,
            'history'     => $history,
            'compare'     => $compare,
            'forecast'    => $forecast,
            'segments'    => $segments,
            'correlation' => $correlation,
            'meta'        => [
                'session_id'      => $sessionId,
                'built_at'        => date('Y-m-d H:i:s'),
                'series_points'   => count($series),
                'series_source'   => $seriesSource,
                'anomaly_source'  => $anomalies[0]['source'] ?? 'none',
                'peak_source'     => $peaks['source'] ?? 'none',
                'truncated'       => false,
                'truncated_sections' => [],
                'chars'           => 0,
            ],
        ];
    }

    /**
     * 压缩上下文，保证字符数 ≤ $budget（默认 6000）。
     *
     * 超预算时按「相关性 → 历史 → 异常 → 分钟序列 → 分桶 → 时段分层」的顺序裁剪，
     * 并在 meta.truncated / meta.truncated_sections 里如实标注，绝不假装数据完整。
     */
    public static function compact(array $ctx, int $budget = 6000): array
    {
        $budget = max(1200, $budget);
        $out = self::promptShape($ctx);
        $out['meta']['chars'] = self::size($out);
        if ($out['meta']['chars'] <= $budget) {
            return $out;
        }

        // 每一步都是「更激进」的裁剪；执行到满足预算为止。
        // 顺序原则：先削「说给模型听的细节」（相关性/历史/异常/分钟序列），
        // 最后才动 5 分钟分桶——阶段复盘由分桶聚合而来，桶太少会让复盘只剩 2 段。
        $steps = [
            ['相关性明细', static function (array $c): array {
                $c['correlation']['strong'] = array_values(array_slice((array) ($c['correlation']['strong'] ?? []), 0, 3));
                return $c;
            }],
            ['历史场次', static function (array $c): array {
                $c['history'] = array_values(array_slice((array) $c['history'], -8));
                return $c;
            }],
            ['异常事件', static function (array $c): array {
                $c['anomalies'] = array_values(array_slice((array) $c['anomalies'], 0, 5));
                return $c;
            }],
            ['分钟序列', static function (array $c): array {
                $c['series'] = self::downsample((array) $c['series'], 40);
                return $c;
            }],
            ['分钟序列', static function (array $c): array {
                $c['series'] = self::downsample((array) $c['series'], 20);
                return $c;
            }],
            ['历史场次', static function (array $c): array {
                $c['history'] = array_values(array_slice((array) $c['history'], -3));
                return $c;
            }],
            ['时段分层', static function (array $c): array {
                $c['segments'] = [];
                return $c;
            }],
            ['分钟序列', static function (array $c): array {
                $c['series'] = self::downsample((array) $c['series'], 10);
                return $c;
            }],
            ['异常事件', static function (array $c): array {
                $c['anomalies'] = array_values(array_slice((array) $c['anomalies'], 0, 3));
                return $c;
            }],
            ['分钟序列', static function (array $c): array {
                $c['series'] = self::downsample((array) $c['series'], 5);
                return $c;
            }],
            ['分钟序列', static function (array $c): array {
                // 最后手段：彻底去掉分钟序列（派生指标与分桶仍保留，结论不会失真）
                $c['series'] = [];
                return $c;
            }],
            ['5分钟分桶', static function (array $c): array {
                // 合并（而不是截断）成全 10 分钟桶，保证阶段复盘仍覆盖全场
                $c['buckets'] = self::mergeBuckets((array) $c['buckets'], 8);
                return $c;
            }],
            ['5分钟分桶', static function (array $c): array {
                $c['buckets'] = self::mergeBuckets((array) $c['buckets'], 4);
                return $c;
            }],
            ['历史场次', static function (array $c): array {
                $c['history'] = array_values(array_slice((array) $c['history'], -1));
                return $c;
            }],
        ];

        foreach ($steps as [$label, $fn]) {
            if (self::size($out) <= $budget) {
                break;
            }
            $out = $fn($out);
            $out['meta']['truncated'] = true;
            if (!in_array($label, $out['meta']['truncated_sections'], true)) {
                $out['meta']['truncated_sections'][] = $label;
            }
        }

        $out['meta']['series_points'] = count((array) $out['series']);
        $out['meta']['chars'] = self::size($out);
        return $out;
    }

    /**
     * 读取异常事件；表里没有或为 0 时，用内置滚动 z-score 现场检测（不写库）。
     */
    public static function loadAnomalies(int $sessionId, int $runId = 0): array
    {
        $rows = [];
        try {
            $sql = 'SELECT id, minute_idx, ts, metric, value, baseline, z_score, direction, level, rule
                    FROM anomaly_event WHERE session_id = ?';
            $params = [$sessionId];
            if ($runId > 0) {
                $sql .= ' AND run_id = ?';
                $params[] = $runId;
            }
            $sql .= ' ORDER BY ABS(z_score) DESC, minute_idx ASC LIMIT 8';
            $rows = Db::all($sql, $params);
        } catch (\Throwable $e) {
            Log::warn('读取异常事件失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            $rows = [];
        }

        if ($rows === []) {
            $series = self::loadSeries($sessionId);
            return self::detectAnomalies($series);
        }

        $out = [];
        foreach ($rows as $r) {
            $metric = (string) ($r['metric'] ?? '');
            $out[] = [
                'id'         => (int) ($r['id'] ?? 0),
                'minute_idx' => (int) ($r['minute_idx'] ?? 0),
                'time'       => self::timeOf($r['ts'] ?? null),
                'metric'     => $metric,
                'metric_label' => self::METRIC_LABELS[$metric] ?? $metric,
                'value'      => round((float) ($r['value'] ?? 0), 2),
                'baseline'   => round((float) ($r['baseline'] ?? 0), 2),
                'z_score'    => round((float) ($r['z_score'] ?? 0), 2),
                'direction'  => (string) ($r['direction'] ?? 'up'),
                'level'      => (string) ($r['level'] ?? 'warn'),
                'rule'       => (string) ($r['rule'] ?? ''),
                'source'     => 'analytics',
            ];
        }
        return $out;
    }

    /** 未做压缩的「对话友好」结构（系列转为表头 + 行，体积最小） */
    private static function promptShape(array $ctx): array
    {
        $session = (array) ($ctx['session'] ?? []);
        $keep = [
            'id', 'title', 'started_date', 'started_time', 'ended_time', 'duration_min',
            'platform_label', 'room_name', 'anchor_name', 'category', 'source_label',
            'viewers_total', 'uv', 'avg_stay_sec', 'new_followers', 'likes', 'comments',
            'shares', 'order_count', 'gmv', 'click_count', 'conversion_rate', 'click_rate', 'status',
        ];
        $s = [];
        foreach ($keep as $k) {
            if (array_key_exists($k, $session)) {
                $s[$k] = $session[$k];
            }
        }

        $rows = [];
        foreach ((array) ($ctx['series'] ?? []) as $r) {
            $rows[] = [
                (int) ($r['minute_idx'] ?? 0),
                (string) ($r['time'] ?? ''),
                (int) ($r['online'] ?? 0),
                round((float) ($r['gmv'] ?? 0), 2),
                (int) ($r['clicks'] ?? 0),
                (int) ($r['orders'] ?? 0),
                (int) ($r['comments'] ?? 0),
                (int) ($r['likes'] ?? 0),
                (int) ($r['shares'] ?? 0),
            ];
        }

        $history = [];
        foreach ((array) ($ctx['history'] ?? []) as $h) {
            $history[] = [
                'session_no'    => (int) ($h['session_no'] ?? 0),
                'date'          => mb_substr((string) ($h['started_at'] ?? ''), 0, 10),
                'avg_online'    => (int) ($h['avg_online'] ?? 0),
                'peak_online'   => (int) ($h['peak_online'] ?? 0),
                'gmv'           => round((float) ($h['gmv'] ?? 0), 2),
                'order_count'   => (int) ($h['order_count'] ?? 0),
                'conversion_rate' => round((float) ($h['conversion_rate'] ?? 0), 4),
                'avg_stay_sec'  => (int) ($h['avg_stay_sec'] ?? 0),
            ];
        }

        $anomalies = [];
        foreach ((array) ($ctx['anomalies'] ?? []) as $a) {
            $anomalies[] = [
                'time'       => (string) ($a['time'] ?? ''),
                'minute_idx' => (int) ($a['minute_idx'] ?? 0),
                'metric'     => (string) ($a['metric_label'] ?? $a['metric'] ?? ''),
                'value'      => $a['value'] ?? 0,
                'baseline'   => $a['baseline'] ?? 0,
                'z_score'    => $a['z_score'] ?? 0,
                'direction'  => (string) ($a['direction'] ?? 'up'),
                'level'      => (string) ($a['level'] ?? 'warn'),
            ];
        }

        return [
            'session'     => $s,
            'derived'     => (array) ($ctx['derived'] ?? []),
            'peaks'       => (array) ($ctx['peaks'] ?? []),
            'anomalies'   => $anomalies,
            'history'     => $history,
            'compare'     => (array) ($ctx['compare'] ?? []),
            'forecast'    => (array) ($ctx['forecast'] ?? []),
            'buckets'     => (array) ($ctx['buckets'] ?? []),
            'segments'    => (array) ($ctx['segments'] ?? []),
            'correlation' => (array) ($ctx['correlation'] ?? []),
            'series_header' => ['minute', 'time', 'online', 'gmv', 'clicks', 'orders', 'comments', 'likes', 'shares'],
            'series'      => $rows,
            'meta'        => array_merge((array) ($ctx['meta'] ?? []), ['series_points' => count($rows)]),
        ];
    }

    /** 上下文 JSON 字符数（中文按 1 字符计） */
    private static function size(array $ctx): int
    {
        $json = json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? 0 : (int) mb_strlen($json, 'UTF-8');
    }

    /** 等间隔抽稀，但保留首行、末行与在线峰值行，避免把曲线最关键的拐点裁掉 */
    private static function downsample(array $rows, int $max): array
    {
        $n = count($rows);
        if ($n <= $max || $max <= 0) {
            return $rows;
        }
        $keep = [];
        $keep[0] = $rows[0];
        $keep[$n - 1] = $rows[$n - 1];
        // 峰值行
        $peakIdx = 0;
        $peakVal = -1;
        foreach ($rows as $i => $r) {
            $v = (int) ($r[2] ?? 0);
            if ($v > $peakVal) {
                $peakVal = $v;
                $peakIdx = $i;
            }
        }
        $keep[$peakIdx] = $rows[$peakIdx];
        $step = max(1, (int) floor($n / max(1, $max - 3)));
        for ($i = 0; $i < $n; $i += $step) {
            $keep[$i] = $rows[$i];
            if (count($keep) >= $max - 1) {
                break;
            }
        }
        ksort($keep);
        return array_values($keep);
    }

    /** 场次 + 直播间信息 */
    private static function loadSession(int $sessionId): ?array
    {
        $row = Db::one(
            'SELECT s.*, r.platform, r.room_id AS room_code, r.room_name, r.anchor_name, r.category
             FROM live_session s LEFT JOIN live_room r ON r.id = s.room_id
             WHERE s.id = ? LIMIT 1',
            [$sessionId]
        );
        return $row === null ? null : self::normalizeSession($row);
    }

    /** 统一场次字段类型；缺字段补默认值，避免后续 isset 判断散落各处 */
    private static function normalizeSession(array $row): array
    {
        $started = (string) ($row['started_at'] ?? '');
        $ended   = isset($row['ended_at']) ? (string) $row['ended_at'] : '';
        $durationSec = (int) ($row['duration_sec'] ?? 0);
        $startTs = $started !== '' ? (int) strtotime($started) : 0;
        $endTs   = $ended !== '' ? (int) strtotime($ended) : 0;
        if ($durationSec <= 0 && $startTs > 0 && $endTs > $startTs) {
            $durationSec = $endTs - $startTs;
        }
        $platform = (string) ($row['platform'] ?? 'other');
        $source   = (string) ($row['source'] ?? '');

        return [
            'id'             => (int) ($row['id'] ?? 0),
            'room_id'        => (int) ($row['room_id'] ?? 0),
            'session_no'     => (int) ($row['session_no'] ?? 0),
            'title'          => (string) ($row['title'] ?? ''),
            'started_at'     => $started,
            'ended_at'       => $ended,
            'started_date'   => $startTs > 0 ? date('Y-m-d', $startTs) : '',
            'started_time'   => $startTs > 0 ? date('H:i', $startTs) : '',
            'ended_time'     => $endTs > 0 ? date('H:i', $endTs) : '',
            'duration_sec'   => $durationSec,
            'duration_min'   => $durationSec > 0 ? (int) round($durationSec / 60) : 0,
            'viewers_total'  => (int) ($row['viewers_total'] ?? 0),
            'uv'             => (int) ($row['uv'] ?? 0),
            'peak_online'    => (int) ($row['peak_online'] ?? 0),
            'avg_online'     => (int) ($row['avg_online'] ?? 0),
            'avg_stay_sec'   => (int) ($row['avg_stay_sec'] ?? 0),
            'new_followers'  => (int) ($row['new_followers'] ?? 0),
            'likes'          => (int) ($row['likes'] ?? 0),
            'comments'       => (int) ($row['comments'] ?? 0),
            'shares'         => (int) ($row['shares'] ?? 0),
            'gift_value'     => round((float) ($row['gift_value'] ?? 0), 2),
            'order_count'    => (int) ($row['order_count'] ?? 0),
            'gmv'            => round((float) ($row['gmv'] ?? 0), 2),
            'click_count'    => (int) ($row['click_count'] ?? 0),
            'conversion_rate'=> round((float) ($row['conversion_rate'] ?? 0), 4),
            'click_rate'     => round((float) ($row['click_rate'] ?? 0), 4),
            'quality_score'  => round((float) ($row['quality_score'] ?? 0), 2),
            'source'         => $source,
            'source_label'   => function_exists('source_label') ? source_label($source) : $source,
            'status'         => (string) ($row['status'] ?? ''),
            'platform'       => $platform,
            'platform_label' => function_exists('platform_label') ? platform_label($platform) : $platform,
            'room_code'      => (string) ($row['room_code'] ?? ''),
            'room_name'      => (string) ($row['room_name'] ?? ''),
            'anchor_name'    => (string) ($row['anchor_name'] ?? ''),
            'category'       => (string) ($row['category'] ?? ''),
        ];
    }

    /** 分钟级事实（升序） */
    private static function loadSeries(int $sessionId): array
    {
        try {
            $rows = Db::all(
                'SELECT minute_idx, ts, online_viewers, entering, leaving, product_clicks, orders,
                        gmv, comments, likes, shares, followers_added
                 FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC LIMIT ' . self::MAX_SERIES,
                [$sessionId]
            );
        } catch (\Throwable $e) {
            Log::warn('读取分钟序列失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            return [];
        }
        return self::normalizeSeries($rows);
    }

    /** 兼容 metric_fact 原始字段与分析模块返回的字段（online_sm / online_raw / clicks…） */
    private static function normalizeSeries(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $ts = (string) ($r['ts'] ?? '');
            $online = $r['online'] ?? ($r['online_sm'] ?? ($r['online_raw'] ?? ($r['online_viewers'] ?? 0)));
            $out[] = [
                'minute_idx' => (int) ($r['minute_idx'] ?? 0),
                'ts'         => $ts,
                'time'       => self::timeOf($ts),
                'online'     => (int) round((float) $online),
                'gmv'        => round((float) ($r['gmv'] ?? 0), 2),
                'clicks'     => (int) ($r['clicks'] ?? ($r['product_clicks'] ?? 0)),
                'orders'     => (int) ($r['orders'] ?? 0),
                'comments'   => (int) ($r['comments'] ?? 0),
                'likes'      => (int) ($r['likes'] ?? 0),
                'shares'     => (int) ($r['shares'] ?? 0),
                'entering'   => (int) ($r['entering'] ?? 0),
                'leaving'    => (int) ($r['leaving'] ?? 0),
                'followers'  => (int) ($r['followers_added'] ?? ($r['followers'] ?? 0)),
            ];
        }
        // 防重复 minute_idx（历史脏数据）：按分钟升序去重保留最后一条
        $map = [];
        foreach ($out as $row) {
            $map[$row['minute_idx']] = $row;
        }
        ksort($map);
        return array_values($map);
    }

    /** 派生指标：所有关键结论的「数字来源」，规则引擎与提示词都从这里取数 */
    private static function derive(array $session, array $series): array
    {
        $n = count($series);
        $d = [
            'has_session'   => $session !== [],
            'has_series'    => $n > 1,
            'minutes'       => $n,
            'duration_min'  => (int) ($session['duration_min'] ?? 0),
            'peak_online'   => 0, 'peak_minute' => 0, 'peak_time' => '',
            'avg_online'    => 0,
            'valley_online' => 0, 'valley_minute' => 0, 'valley_time' => '',
            'first_online'  => 0, 'last_online' => 0,
            'gmv_total'     => 0.0, 'orders_total' => 0, 'clicks_total' => 0,
            'comments_total' => 0, 'likes_total' => 0, 'shares_total' => 0,
            'interactions'  => 0,
            'entering_total' => 0, 'leaving_total' => 0, 'followers_total' => 0,
            'biggest_drop'  => null,
            'biggest_rise'  => null,
            'drop_window'   => null,
            'engage_per_1k' => 0.0,
            'interaction_rate' => 0.0,
            'conversion_rate'  => 0.0,
            'click_rate'       => 0.0,
            'gmv_per_1k_min'   => 0.0,
            'stickiness'       => 0.0,
            'volatility'       => 0.0,
            'series_source'    => 'none',
        ];

        if ($n > 1) {
            $sumOnline = 0;
            $sumGmv = 0.0;
            $minuteFrom = (int) $series[0]['minute_idx'];
            $minuteTo = (int) $series[$n - 1]['minute_idx'];
            $onlineSeq = [];
            $prev = null;
            $valley = PHP_INT_MAX;
            $valleyIdx = -1;
            $peak = -1;
            $peakIdx = -1;

            foreach ($series as $row) {
                $m = (int) $row['minute_idx'];
                $online = (int) $row['online'];
                $onlineSeq[] = $online;
                $sumOnline += $online;
                $sumGmv += (float) $row['gmv'];
                $d['orders_total']    += (int) $row['orders'];
                $d['clicks_total']    += (int) $row['clicks'];
                $d['comments_total']  += (int) $row['comments'];
                $d['likes_total']     += (int) $row['likes'];
                $d['shares_total']    += (int) $row['shares'];
                $d['entering_total']  += (int) $row['entering'];
                $d['leaving_total']   += (int) $row['leaving'];
                $d['followers_total'] += (int) $row['followers'];

                if ($online > $peak) {
                    $peak = $online;
                    $peakIdx = $m;
                    $d['peak_time'] = (string) $row['time'];
                }
                // 谷值跳过开场 3 分钟（正常爬坡不是「掉人」）
                if ($m >= 3 && $online < $valley) {
                    $valley = $online;
                    $valleyIdx = $m;
                    $d['valley_time'] = (string) $row['time'];
                }

                if ($prev !== null) {
                    $delta = $online - (int) $prev['online'];
                    if ($delta < 0) {
                        $pct = (int) $prev['online'] > 0 ? $delta / (int) $prev['online'] : 0.0;
                        if ($d['biggest_drop'] === null || $delta < $d['biggest_drop']['delta']) {
                            $d['biggest_drop'] = [
                                'from_minute' => (int) $prev['minute_idx'],
                                'to_minute'   => $m,
                                'from_time'   => (string) $prev['time'],
                                'to_time'     => (string) $row['time'],
                                'from'        => (int) $prev['online'],
                                'to'          => $online,
                                'delta'       => $delta,
                                'pct'         => round($pct, 4),
                            ];
                        }
                    } elseif ($delta > 0) {
                        $pct = (int) $prev['online'] > 0 ? $delta / (int) $prev['online'] : 0.0;
                        if ($d['biggest_rise'] === null || $delta > $d['biggest_rise']['delta']) {
                            $d['biggest_rise'] = [
                                'from_minute' => (int) $prev['minute_idx'],
                                'to_minute'   => $m,
                                'from_time'   => (string) $prev['time'],
                                'to_time'     => (string) $row['time'],
                                'from'        => (int) $prev['online'],
                                'to'          => $online,
                                'delta'       => $delta,
                                'pct'         => round($pct, 4),
                            ];
                        }
                    }
                }
                $prev = $row;
            }

            $d['minutes'] = $n;
            $d['duration_min'] = $d['duration_min'] > 0 ? $d['duration_min'] : ($minuteTo - $minuteFrom + 1);
            $d['peak_online'] = $peak;
            $d['peak_minute'] = $peakIdx;
            $d['avg_online'] = (int) round($sumOnline / $n);
            $d['gmv_total'] = round($sumGmv, 2);
            $d['valley_online'] = $valley === PHP_INT_MAX ? $d['avg_online'] : $valley;
            $d['valley_minute'] = $valleyIdx < 0 ? $d['peak_minute'] : $valleyIdx;
            $d['first_online'] = (int) $series[0]['online'];
            $d['last_online'] = (int) $series[$n - 1]['online'];
            $d['interactions'] = $d['comments_total'] + $d['likes_total'] + $d['shares_total'];

            // 波动：在线人数变异系数
            $mean = $n > 0 ? $sumOnline / $n : 0.0;
            $var = 0.0;
            foreach ($onlineSeq as $v) {
                $var += ($v - $mean) * ($v - $mean);
            }
            $std = $n > 0 ? sqrt($var / $n) : 0.0;
            $d['volatility'] = $mean > 0 ? round($std / $mean, 4) : 0.0;

            // 5 分钟窗口内的最大连续下滑（比单分钟更能说明「掉人」）
            $d['drop_window'] = self::dropWindow($series);

            // 留存：收尾在线 / 峰值在线
            if ($peak > 0) {
                $d['stickiness'] = round($d['last_online'] / $peak, 4);
            }
        } else {
            // 没有分钟数据时退回场次聚合字段，保证仍然能出结论（缺失即「数据不足」）
            $d['peak_online']   = (int) ($session['peak_online'] ?? 0);
            $d['avg_online']    = (int) ($session['avg_online'] ?? 0);
            $d['gmv_total']     = round((float) ($session['gmv'] ?? 0), 2);
            $d['orders_total']  = (int) ($session['order_count'] ?? 0);
            $d['clicks_total']  = (int) ($session['click_count'] ?? 0);
            $d['comments_total'] = (int) ($session['comments'] ?? 0);
            $d['likes_total']   = (int) ($session['likes'] ?? 0);
            $d['shares_total']  = (int) ($session['shares'] ?? 0);
            $d['interactions']  = $d['comments_total'] + $d['likes_total'] + $d['shares_total'];
            $d['followers_total'] = (int) ($session['new_followers'] ?? 0);
            $d['minutes'] = $d['duration_min'];
            $d['first_online'] = 0;
            $d['last_online'] = 0;
        }

        // ---- 比率类：优先场次字段（平台口径），否则用序列现算 ----
        $viewers = (int) ($session['viewers_total'] ?? 0);
        $uv      = (int) ($session['uv'] ?? 0);
        $minutes = max(1, (int) $d['minutes']);
        $avgOnline = max(1, (int) $d['avg_online']);
        $personMinutes = $avgOnline * $minutes;

        // 互动率：互动次数 / 累计观看人次（口径缺失时用「在线分钟」兜底）
        $base = $viewers > 0 ? $viewers : ($uv > 0 ? $uv : $personMinutes);
        $d['interaction_rate'] = $base > 0 ? round($d['interactions'] / $base, 4) : 0.0;
        // 千人在线分钟互动次数：跨场次可比性更好
        $d['engage_per_1k'] = $personMinutes > 0 ? round($d['interactions'] / $personMinutes * 1000, 2) : 0.0;

        $conv = (float) ($session['conversion_rate'] ?? 0);
        if ($conv <= 0 && $d['clicks_total'] > 0) {
            $conv = $d['orders_total'] / $d['clicks_total'];
        } elseif ($conv <= 0 && $uv > 0) {
            $conv = $d['orders_total'] / $uv;
        }
        $d['conversion_rate'] = round($conv, 4);

        $clickRate = (float) ($session['click_rate'] ?? 0);
        if ($clickRate <= 0 && $d['clicks_total'] > 0) {
            $denom = $uv > 0 ? $uv : ($viewers > 0 ? $viewers : 0);
            $clickRate = $denom > 0 ? $d['clicks_total'] / $denom : 0.0;
        }
        $d['click_rate'] = round($clickRate, 4);

        // 千人在线分钟 GMV：衡量「流量变现效率」
        $d['gmv_per_1k_min'] = $personMinutes > 0 ? round($d['gmv_total'] / $personMinutes * 1000, 2) : 0.0;

        return $d;
    }

    /** 5 分钟窗口内的最大连续下滑 */
    private static function dropWindow(array $series): ?array
    {
        $n = count($series);
        if ($n < 3) {
            return null;
        }
        $best = null;
        for ($i = 0; $i + 1 < $n; $i++) {
            $start = (int) $series[$i]['online'];
            if ($start <= 0) {
                continue;
            }
            $low = $start;
            $lowIdx = $i;
            $end = min($n - 1, $i + 5);
            for ($j = $i + 1; $j <= $end; $j++) {
                $v = (int) $series[$j]['online'];
                if ($v < $low) {
                    $low = $v;
                    $lowIdx = $j;
                }
            }
            $drop = $start - $low;
            if ($drop <= 0) {
                continue;
            }
            $pct = $drop / $start;
            if ($best === null || $drop > $best['drop']) {
                $best = [
                    'start_minute' => (int) $series[$i]['minute_idx'],
                    'end_minute'   => (int) $series[$lowIdx]['minute_idx'],
                    'start_time'   => (string) $series[$i]['time'],
                    'end_time'     => (string) $series[$lowIdx]['time'],
                    'from'         => $start,
                    'to'           => $low,
                    'drop'         => $drop,
                    'pct'          => round($pct, 4),
                ];
            }
        }
        return $best;
    }

    /** 5 分钟分桶，供阶段复盘使用 */
    private static function bucketize(array $series): array
    {
        if ($series === []) {
            return [];
        }
        $groups = [];
        foreach ($series as $row) {
            $m = (int) $row['minute_idx'];
            $k = intdiv(max(0, $m), 5);
            if (!isset($groups[$k])) {
                $groups[$k] = [
                    'minute_from' => $k * 5,
                    'minute_to'   => $k * 5 + 4,
                    'count'       => 0,
                    'sum_online'  => 0,
                    'peak_online' => 0,
                    'gmv'         => 0.0,
                    'orders'      => 0,
                    'clicks'      => 0,
                    'interactions' => 0,
                    'entering'    => 0,
                    'leaving'     => 0,
                    'time_from'   => (string) $row['time'],
                    'time_to'     => (string) $row['time'],
                ];
            }
            $g = &$groups[$k];
            $g['count']++;
            $g['sum_online'] += (int) $row['online'];
            $g['peak_online'] = max($g['peak_online'], (int) $row['online']);
            $g['gmv'] += (float) $row['gmv'];
            $g['orders'] += (int) $row['orders'];
            $g['clicks'] += (int) $row['clicks'];
            $g['interactions'] += (int) $row['comments'] + (int) $row['likes'] + (int) $row['shares'];
            $g['entering'] += (int) $row['entering'];
            $g['leaving'] += (int) $row['leaving'];
            $g['time_to'] = (string) $row['time'];
            unset($g);
        }

        $out = [];
        foreach ($groups as $g) {
            $out[] = [
                'minute_from'  => (int) $g['minute_from'],
                'minute_to'    => (int) $g['minute_to'],
                'label'        => sprintf('%02d–%02d 分钟', $g['minute_from'], (int) $g['minute_to']),
                'time_from'    => $g['time_from'],
                'time_to'      => $g['time_to'],
                'avg_online'   => (int) round($g['sum_online'] / max(1, $g['count'])),
                'peak_online'  => (int) $g['peak_online'],
                'gmv'          => round($g['gmv'], 2),
                'orders'       => (int) $g['orders'],
                'clicks'       => (int) $g['clicks'],
                'interactions' => (int) $g['interactions'],
                'entering'     => (int) $g['entering'],
                'leaving'      => (int) $g['leaving'],
                // 桶内分钟数：合并桶时用它算加权平均在线，避免把宽桶当成窄桶平均
                'minutes'      => (int) $g['count'],
            ];
        }
        return $out;
    }

    /**
     * 把 5 分钟桶按相邻关系合并成 $target 个宽桶（保持覆盖全场）。
     *
     * 为什么不直接截断前 N 个桶：截断会让阶段复盘只覆盖前半场，
     * 出现「80 分钟的场次，收尾段却写第 35–39 分钟」这种明显错误。
     * 合并后每段的 minute_from/minute_to 仍然连续，规则总结照样能按段归纳。
     */
    private static function mergeBuckets(array $buckets, int $target): array
    {
        $n = count($buckets);
        if ($target < 1 || $n <= $target) {
            return array_values($buckets);
        }
        $chunk = (int) ceil($n / $target);
        $out = [];
        foreach (array_chunk(array_values($buckets), $chunk) as $group) {
            if ($group === []) {
                continue;
            }
            $minutes = 0;
            $sumOnline = 0;
            $peak = 0;
            $gmv = 0.0;
            $orders = 0;
            $clicks = 0;
            $interactions = 0;
            $entering = 0;
            $leaving = 0;
            foreach ($group as $b) {
                $m = max(1, (int) ($b['minutes'] ?? 5));
                $minutes += $m;
                $sumOnline += (int) ($b['avg_online'] ?? 0) * $m;
                $peak = max($peak, (int) ($b['peak_online'] ?? 0));
                $gmv += (float) ($b['gmv'] ?? 0);
                $orders += (int) ($b['orders'] ?? 0);
                $clicks += (int) ($b['clicks'] ?? 0);
                $interactions += (int) ($b['interactions'] ?? 0);
                $entering += (int) ($b['entering'] ?? 0);
                $leaving += (int) ($b['leaving'] ?? 0);
            }
            $first = $group[0];
            $last = $group[count($group) - 1];
            $out[] = [
                'minute_from'  => (int) ($first['minute_from'] ?? 0),
                'minute_to'    => (int) ($last['minute_to'] ?? 0),
                'label'        => sprintf('%02d–%02d 分钟', (int) ($first['minute_from'] ?? 0), (int) ($last['minute_to'] ?? 0)),
                'time_from'    => (string) ($first['time_from'] ?? ''),
                'time_to'      => (string) ($last['time_to'] ?? ''),
                'avg_online'   => (int) round($sumOnline / max(1, $minutes)),
                'peak_online'  => $peak,
                'gmv'          => round($gmv, 2),
                'orders'       => $orders,
                'clicks'       => $clicks,
                'interactions' => $interactions,
                'entering'     => $entering,
                'leaving'      => $leaving,
                'minutes'      => $minutes,
            ];
        }
        return $out;
    }

    /** 峰谷：优先 peak_valley 表，否则内置局部极值检测 */
    private static function loadPeaks(int $sessionId, array $series, array $derived): array
    {
        $peaks = [];
        $valleys = [];
        try {
            $rows = Db::all(
                'SELECT type, minute_idx, ts, value, prominence, width FROM peak_valley
                 WHERE session_id = ? ORDER BY minute_idx ASC LIMIT 40',
                [$sessionId]
            );
            foreach ($rows as $r) {
                $item = [
                    'minute_idx' => (int) ($r['minute_idx'] ?? 0),
                    'time'       => self::timeOf($r['ts'] ?? null),
                    'value'      => (int) round((float) ($r['value'] ?? 0)),
                    'prominence' => round((float) ($r['prominence'] ?? 0), 4),
                ];
                if ((string) ($r['type'] ?? 'peak') === 'valley') {
                    $valleys[] = $item;
                } else {
                    $peaks[] = $item;
                }
            }
        } catch (\Throwable $e) {
            Log::warn('读取峰谷失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
        }

        if ($peaks !== [] || $valleys !== []) {
            return ['peaks' => $peaks, 'valleys' => $valleys, 'source' => 'analytics'];
        }

        // 内置检测：局部极值 + prominence ≥ 15%，峰之间至少间隔 5 分钟
        $found = ['peaks' => [], 'valleys' => []];
        $n = count($series);
        $lastPeakMinute = -99;
        $lastValleyMinute = -99;
        for ($i = 1; $i < $n - 1; $i++) {
            $v = (int) $series[$i]['online'];
            $prev = (int) $series[$i - 1]['online'];
            $next = (int) $series[$i + 1]['online'];
            $m = (int) $series[$i]['minute_idx'];
            $lo = max(0, $i - 3);
            $hi = min($n - 1, $i + 3);
            $neighborMin = PHP_INT_MAX;
            $neighborMax = PHP_INT_MIN;
            for ($j = $lo; $j <= $hi; $j++) {
                $nv = (int) $series[$j]['online'];
                $neighborMin = min($neighborMin, $nv);
                $neighborMax = max($neighborMax, $nv);
            }
            $prominence = $v > 0 ? ($v - $neighborMin) / $v : 0.0;

            if ($v >= $prev && $v > $next && $prominence >= 0.15 && ($m - $lastPeakMinute) >= 5) {
                $found['peaks'][] = [
                    'minute_idx' => $m,
                    'time'       => (string) $series[$i]['time'],
                    'value'      => $v,
                    'prominence' => round($prominence, 4),
                ];
                $lastPeakMinute = $m;
            }
            $valleyProminence = $neighborMax > 0 ? ($neighborMax - $v) / $neighborMax : 0.0;
            if ($m >= 3 && $v <= $prev && $v < $next && $valleyProminence >= 0.15 && ($m - $lastValleyMinute) >= 5) {
                $found['valleys'][] = [
                    'minute_idx' => $m,
                    'time'       => (string) $series[$i]['time'],
                    'value'      => $v,
                    'prominence' => round($valleyProminence, 4),
                ];
                $lastValleyMinute = $m;
            }
        }

        // 兜底：把全场最高/最低点作为峰谷（保证结论里一定有时间点可引用）
        if ($found['peaks'] === [] && (int) $derived['peak_online'] > 0) {
            $found['peaks'][] = [
                'minute_idx' => (int) $derived['peak_minute'],
                'time'       => (string) $derived['peak_time'],
                'value'      => (int) $derived['peak_online'],
                'prominence' => 0.15,
            ];
        }
        if ($found['valleys'] === [] && (int) $derived['valley_online'] > 0) {
            $found['valleys'][] = [
                'minute_idx' => (int) $derived['valley_minute'],
                'time'       => (string) $derived['valley_time'],
                'value'      => (int) $derived['valley_online'],
                'prominence' => 0.15,
            ];
        }

        usort($found['peaks'], static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        usort($found['valleys'], static fn (array $a, array $b): int => $a['value'] <=> $b['value']);
        return [
            'peaks'   => array_slice($found['peaks'], 0, 5),
            'valleys' => array_slice($found['valleys'], 0, 5),
            'source'  => 'builtin',
        ];
    }

    /**
     * 内置异常检测：滚动窗口 20、σ=2.5、3 连击抑制，在线人数与成交额双序列。
     * 只用于「表里没有异常记录时」的兜底，不写库（避免污染分析模块的正式结果）。
     */
    private static function detectAnomalies(array $series): array
    {
        $n = count($series);
        if ($n < 8) {
            return [];
        }
        $events = [];
        foreach (['online' => 'online_viewers', 'gmv' => 'gmv'] as $field => $metric) {
            $lastHit = -99;
            for ($i = 0; $i < $n; $i++) {
                $from = max(0, $i - 20);
                $window = [];
                for ($j = $from; $j < $i; $j++) {
                    $window[] = (float) $series[$j][$field];
                }
                if (count($window) < 6) {
                    continue;
                }
                $mean = array_sum($window) / count($window);
                $var = 0.0;
                foreach ($window as $v) {
                    $var += ($v - $mean) * ($v - $mean);
                }
                $std = sqrt($var / count($window));
                if ($std < 1e-6) {
                    continue;
                }
                $value = (float) $series[$i][$field];
                $z = ($value - $mean) / $std;
                if (abs($z) < 2.5) {
                    continue;
                }
                $m = (int) $series[$i]['minute_idx'];
                if (($m - $lastHit) < 3) {
                    continue; // 3 连击抑制：同一指标的连续抖动只报一次
                }
                $lastHit = $m;
                $events[] = [
                    'id'           => 0,
                    'minute_idx'   => $m,
                    'time'         => (string) $series[$i]['time'],
                    'metric'       => $metric,
                    'metric_label' => self::METRIC_LABELS[$metric] ?? $metric,
                    'value'        => round($value, 2),
                    'baseline'     => round($mean, 2),
                    'z_score'      => round($z, 2),
                    'direction'    => $z >= 0 ? 'up' : 'down',
                    'level'        => abs($z) >= 4 ? 'critical' : 'warn',
                    'rule'         => 'roll20_sigma2.5',
                    'source'       => 'builtin',
                ];
            }
        }
        usort($events, static fn (array $a, array $b): int => abs($b['z_score']) <=> abs($a['z_score']));
        return array_slice($events, 0, 8);
    }

    /** 同直播间历史场次（时间升序，最多 12 场） */
    private static function loadHistory(array $session): array
    {
        $roomId = (int) ($session['room_id'] ?? 0);
        $sessionId = (int) ($session['id'] ?? 0);
        $started = (string) ($session['started_at'] ?? '');
        if ($roomId <= 0) {
            return [];
        }
        try {
            $sql = 'SELECT id, session_no, title, started_at, duration_sec, viewers_total, uv,
                           peak_online, avg_online, avg_stay_sec, order_count, gmv, click_count,
                           conversion_rate
                    FROM live_session WHERE room_id = ? AND id <> ?';
            $params = [$roomId, $sessionId];
            if ($started !== '') {
                $sql .= ' AND started_at < ?';
                $params[] = $started;
            }
            $sql .= ' ORDER BY started_at DESC LIMIT 12';
            $rows = Db::all($sql, $params);
        } catch (\Throwable $e) {
            Log::warn('读取历史场次失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            return [];
        }

        $out = [];
        foreach (array_reverse($rows) as $r) {
            $out[] = [
                'id'             => (int) ($r['id'] ?? 0),
                'session_no'     => (int) ($r['session_no'] ?? 0),
                'title'          => (string) ($r['title'] ?? ''),
                'started_at'     => (string) ($r['started_at'] ?? ''),
                'duration_sec'   => (int) ($r['duration_sec'] ?? 0),
                'viewers_total'  => (int) ($r['viewers_total'] ?? 0),
                'uv'             => (int) ($r['uv'] ?? 0),
                'peak_online'    => (int) ($r['peak_online'] ?? 0),
                'avg_online'     => (int) ($r['avg_online'] ?? 0),
                'avg_stay_sec'   => (int) ($r['avg_stay_sec'] ?? 0),
                'order_count'    => (int) ($r['order_count'] ?? 0),
                'gmv'            => round((float) ($r['gmv'] ?? 0), 2),
                'click_count'    => (int) ($r['click_count'] ?? 0),
                'conversion_rate'=> round((float) ($r['conversion_rate'] ?? 0), 4),
            ];
        }
        return $out;
    }

    /** 与上一场的环比（供 KPI 卡的 delta） */
    private static function compare(array $session, array $history, array $derived): array
    {
        if ($history === []) {
            return ['prev' => null, 'delta' => [], 'history_count' => 0];
        }
        $prev = $history[count($history) - 1];
        $cur = [
            'peak_online'     => (int) $derived['peak_online'],
            'avg_online'      => (int) $derived['avg_online'],
            'gmv'             => (float) $derived['gmv_total'],
            'order_count'     => (int) $derived['orders_total'],
            'conversion_rate' => (float) $derived['conversion_rate'],
            'avg_stay_sec'    => (int) ($session['avg_stay_sec'] ?? 0),
            'viewers_total'   => (int) ($session['viewers_total'] ?? 0),
        ];
        $delta = [];
        foreach ($cur as $k => $now) {
            $old = (float) ($prev[$k] ?? 0);
            $delta[$k] = $old > 0 ? round(($now - $old) / $old, 4) : null;
        }
        return ['prev' => $prev, 'delta' => $delta, 'history_count' => count($history)];
    }

    /** 下一场在线人数预判：forecast_result 优先，否则历史线性趋势（样本不足时明确降级） */
    private static function loadForecast(array $session, array $history, array $derived): array
    {
        $roomId = (int) ($session['room_id'] ?? 0);
        $currentAvg = (int) $derived['avg_online'];

        if ($roomId > 0) {
            try {
                $row = Db::one(
                    'SELECT pred_value, lower_bound, upper_bound, mae, rmse, mape, model
                     FROM forecast_result WHERE room_id = ? AND target = \'next_session\'
                     ORDER BY id DESC LIMIT 1',
                    [$roomId]
                );
            } catch (\Throwable $e) {
                $row = null;
            }
            if ($row !== null && (float) ($row['pred_value'] ?? 0) > 0) {
                $mape = (float) ($row['mape'] ?? 0);
                return [
                    'pred_online' => (int) round((float) $row['pred_value']),
                    'lower'       => (int) round((float) ($row['lower_bound'] ?? 0)),
                    'upper'       => (int) round((float) ($row['upper_bound'] ?? 0)),
                    'confidence'  => $mape > 0 && $mape <= 15 ? '高' : ($mape > 0 && $mape <= 25 ? '中' : '低'),
                    'model'       => (string) ($row['model'] ?? 'forecast_result'),
                    'mape'        => $mape,
                    'samples'     => count($history),
                    'source'      => 'forecast_result',
                    'note'        => '',
                ];
            }
        }

        // 历史 avg_online 序列 + 本场，做一元线性趋势
        $seq = [];
        foreach ($history as $h) {
            if ((int) $h['avg_online'] > 0) {
                $seq[] = (int) $h['avg_online'];
            }
        }
        if ($currentAvg > 0) {
            $seq[] = $currentAvg;
        }
        $count = count($seq);
        if ($count === 0) {
            return [
                'pred_online' => 0, 'lower' => 0, 'upper' => 0, 'confidence' => '低',
                'model' => 'none', 'mape' => 0.0, 'samples' => 0, 'source' => 'none',
                'note' => '缺少在线人数样本，数据不足，无法预判下一场。',
            ];
        }
        if ($count === 1) {
            return [
                'pred_online' => $currentAvg, 'lower' => (int) round($currentAvg * 0.85),
                'upper' => (int) round($currentAvg * 1.15), 'confidence' => '低', 'model' => 'current_only',
                'mape' => 0.0, 'samples' => 1, 'source' => 'current_session',
                'note' => '仅有一场数据，按本场平均在线人数原样外推，置信度低。',
            ];
        }

        $slope = self::slope($seq);
        $last = $seq[$count - 1];
        $pred = $last + $slope;
        // 边界保护：趋势外推不脱离本场量级
        $pred = max($last * 0.6, min($last * 1.6, $pred));
        $pred = max(0.0, $pred);
        $spread = $count >= 3 ? 0.12 : 0.18;
        $confidence = $count >= 6 ? '高' : ($count >= 3 ? '中' : '低');
        return [
            'pred_online' => (int) round($pred),
            'lower'       => (int) round($pred * (1 - $spread)),
            'upper'       => (int) round($pred * (1 + $spread)),
            'confidence'  => $confidence,
            'model'       => 'linear_trend',
            'mape'        => 0.0,
            'samples'     => $count,
            'source'      => 'history_trend',
            'note'        => sprintf(
                '基于近 %d 场平均在线人数（%s）的线性趋势，斜率 %s 人/场。',
                $count,
                implode(' / ', $seq),
                ($slope >= 0 ? '+' : '') . (string) round($slope)
            ),
        ];
    }

    /** 最小二乘斜率 */
    private static function slope(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $sumX = 0.0;
        $sumY = 0.0;
        foreach ($values as $i => $y) {
            $sumX += $i;
            $sumY += (float) $y;
        }
        $meanX = $sumX / $n;
        $meanY = $sumY / $n;
        $num = 0.0;
        $den = 0.0;
        foreach ($values as $i => $y) {
            $dx = $i - $meanX;
            $num += $dx * ((float) $y - $meanY);
            $den += $dx * $dx;
        }
        return $den > 0 ? $num / $den : 0.0;
    }

    /** 时段价值分层（分析模块写入的 segment_result，可能为空） */
    private static function loadSegments(int $sessionId): array
    {
        try {
            $rows = Db::all(
                'SELECT bucket, segment_no, minute_from, minute_to, share, avg_online, avg_gmv, label
                 FROM segment_result WHERE session_id = ? ORDER BY segment_no ASC LIMIT 12',
                [$sessionId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'bucket'      => (string) ($r['bucket'] ?? ''),
                'segment_no'  => (int) ($r['segment_no'] ?? 0),
                'minute_from' => (int) ($r['minute_from'] ?? 0),
                'minute_to'   => (int) ($r['minute_to'] ?? 0),
                'share'       => round((float) ($r['share'] ?? 0), 4),
                'avg_online'  => (int) round((float) ($r['avg_online'] ?? 0)),
                'avg_gmv'     => round((float) ($r['avg_gmv'] ?? 0), 2),
                'label'       => (string) ($r['label'] ?? ''),
            ];
        }
        return $out;
    }

    /** 相关性：优先 analysis_run(type=correlation)，否则内置 Pearson */
    private static function loadCorrelation(int $sessionId, array $series): array
    {
        try {
            $row = Db::one(
                'SELECT result FROM analysis_run WHERE session_id = ? AND type = \'correlation\'
                 ORDER BY id DESC LIMIT 1',
                [$sessionId]
            );
        } catch (\Throwable $e) {
            $row = null;
        }
        if ($row !== null && !empty($row['result'])) {
            $decoded = json_decode((string) $row['result'], true);
            if (is_array($decoded) && isset($decoded['labels'], $decoded['matrix'])) {
                $labels = array_values((array) $decoded['labels']);
                $matrix = (array) $decoded['matrix'];
                $strong = [];
                $n = count($labels);
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        $r = (float) ($matrix[$i][$j] ?? 0);
                        if (abs($r) >= 0.6) {
                            $strong[] = ['a' => (string) $labels[$i], 'b' => (string) $labels[$j], 'r' => round($r, 3)];
                        }
                    }
                }
                usort($strong, static fn (array $x, array $y): int => abs($y['r']) <=> abs($x['r']));
                return ['strong' => array_slice($strong, 0, 6), 'source' => 'analytics'];
            }
        }
        return self::computeCorrelation($series);
    }

    /** 内置 Pearson：跨字段两两相关，只保留 |r| ≥ 0.6 的强相关 */
    private static function computeCorrelation(array $series): array
    {
        $n = count($series);
        if ($n < 8) {
            return ['strong' => [], 'source' => 'insufficient'];
        }
        $fields = [
            'online'   => '在线人数',
            'gmv'      => '成交额',
            'clicks'   => '商品点击',
            'orders'   => '订单数',
            'comments' => '评论',
            'likes'    => '点赞',
            'shares'   => '分享',
        ];
        $strong = [];
        $keys = array_keys($fields);
        $count = count($keys);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $r = self::pearson($series, $keys[$i], $keys[$j]);
                if ($r !== null && abs($r) >= 0.6) {
                    $strong[] = ['a' => $fields[$keys[$i]], 'b' => $fields[$keys[$j]], 'r' => round($r, 3)];
                }
            }
        }
        usort($strong, static fn (array $x, array $y): int => abs($y['r']) <=> abs($x['r']));
        return ['strong' => array_slice($strong, 0, 6), 'source' => 'builtin'];
    }

    /** 两列 Pearson 相关系数；任一列无波动时返回 null */
    private static function pearson(array $series, string $a, string $b): ?float
    {
        $xs = [];
        $ys = [];
        foreach ($series as $row) {
            $xs[] = (float) ($row[$a] ?? 0);
            $ys[] = (float) ($row[$b] ?? 0);
        }
        $n = count($xs);
        if ($n < 5) {
            return null;
        }
        $mx = array_sum($xs) / $n;
        $my = array_sum($ys) / $n;
        $sxy = 0.0;
        $sxx = 0.0;
        $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $xs[$i] - $mx;
            $dy = $ys[$i] - $my;
            $sxy += $dx * $dy;
            $sxx += $dx * $dx;
            $syy += $dy * $dy;
        }
        if ($sxx <= 1e-9 || $syy <= 1e-9) {
            return null;
        }
        return $sxy / sqrt($sxx * $syy);
    }

    /**
     * 若分析模块已就绪则取用 Summary::metrics()，否则返回 null。
     * 三重保护（文件存在 + 类存在 + 异常捕获），避免并行开发期间互相拖垮。
     */
    private static function analyticsMetrics(int $sessionId): ?array
    {
        $class = '\\App\\Services\\Analytics\\Summary';
        try {
            if (!self::classFileExists($class)) {
                return null;
            }
            if (!class_exists($class) || !method_exists($class, 'metrics')) {
                return null;
            }
            $result = $class::metrics($sessionId);
            return is_array($result) ? $result : null;
        } catch (\Throwable $e) {
            Log::warn('调用 Analytics\\Summary::metrics 失败，改用内置查询', [
                'session_id' => $sessionId,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 分析模块的序列能否替代直查结果。
     * 判定标准（保守）：
     *  1) 自带序列为空时，只要对方非空就采纳（有总比没有好）；
     *  2) 自带序列非空时，对方的原始行必须带「点赞」「分享」字段——否则互动率会失真；
     *  3) 对方行数不得少于自带行数的一半（对方会按 ≤180 点降采样，行数略少可接受）。
     */
    private static function analyticsSeriesUsable(array $rawRows, array $alt, array $own): bool
    {
        if ($alt === []) {
            return false;
        }
        if ($own === []) {
            return true;
        }
        $first = isset($rawRows[0]) && is_array($rawRows[0]) ? $rawRows[0] : [];
        if (!array_key_exists('likes', $first) || !array_key_exists('shares', $first)) {
            return false;
        }
        return count($alt) >= (int) ceil(count($own) * 0.5);
    }

    /** App\Xxx\Yyy → app/Xxx/Yyy.php 是否存在 */
    private static function classFileExists(string $class): bool
    {
        $path = ltrim(str_replace('\\', '/', $class), '/');
        if (strpos($path, 'App/') !== 0) {
            return false;
        }
        $file = APP_PATH . '/' . substr($path, 4) . '.php';
        return is_file($file);
    }

    /** DATE/DATETIME → HH:MM */
    private static function timeOf($ts): string
    {
        $s = is_string($ts) ? trim($ts) : '';
        if ($s === '' || $s === '0000-00-00 00:00:00') {
            return '';
        }
        $t = strtotime($s);
        return $t ? date('H:i', $t) : '';
    }
}

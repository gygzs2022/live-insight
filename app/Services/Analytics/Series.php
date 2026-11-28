<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Series —— 分钟级序列读取器 + 分析层共用的数值工具 + analysis_run 落库
 *
 * 算法口径：
 *  - 原始事实表 metric_fact 只读；清洗/平滑结果写 metric_processed（由 Cleaner 负责）。
 *  - 所有算法优先读 metric_processed；若该场次尚未清洗，则用 signal() 在内存里现算
 *    5 点平滑后使用，**不回写数据库**（Summary 只读，不允许产生副作用）。
 *  - 5 点滑动平均统一为「居中窗口、边缘截断（用窗口内可用点的均值）」，与 Cleaner 口径一致。
 *
 * 边界条件（全部由本类兜底，调用方不必再判空）：
 *  - sessionId <= 0、表不存在、查询异常、无数据 → 返回 [] 或 0，绝不抛未捕获异常；
 *  - 数值列统一 float/int，字符串时间列保持 'Y-m-d H:i:s'；
 *  - 非有限数（INF/NAN）在 r() 中一律归 0，避免污染 JSON / DECIMAL 写入。
 */
final class Series
{
    /** metric_fact 需要转 int 的列 */
    private const FACT_INT = [
        'minute_idx', 'online_viewers', 'entering', 'leaving', 'product_clicks',
        'orders', 'comments', 'likes', 'shares', 'followers_added', 'is_filled',
    ];

    /** metric_fact 需要转 float 的列 */
    private const FACT_FLOAT = ['gmv'];

    /** metric_processed 需要转 int 的列 */
    private const PROC_INT = ['minute_idx', 'online_raw', 'is_filled', 'is_clipped'];

    /** metric_processed 需要转 float 的列 */
    private const PROC_FLOAT = [
        'online_sm', 'momentum', 'accel', 'engage_score', 'participation_index',
        'gmv_per_capita', 'lag1', 'lag3', 'ma5', 'ma15', 'hour_sin', 'hour_cos',
    ];

    // ------------------------------------------------------------------ 读取

    /**
     * 读取某场次的分钟级事实（按 minute_idx 升序）。
     *
     * @return array<int,array<string,mixed>> 每行含 minute_idx/ts/online_viewers/entering/leaving/
     *         product_clicks/orders/gmv/comments/likes/shares/followers_added/is_filled
     */
    public static function load(int $sessionId): array
    {
        if ($sessionId <= 0) {
            return [];
        }
        try {
            $rows = Db::all(
                'SELECT minute_idx, ts, online_viewers, entering, leaving, product_clicks, orders, gmv,'
                . ' comments, likes, shares, followers_added, is_filled'
                . ' FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC',
                [$sessionId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        return array_map(static function (array $r): array {
            foreach (self::FACT_INT as $f) {
                $r[$f] = isset($r[$f]) ? (int) $r[$f] : 0;
            }
            foreach (self::FACT_FLOAT as $f) {
                $r[$f] = isset($r[$f]) && is_numeric($r[$f]) ? (float) $r[$f] : 0.0;
            }
            $r['ts'] = isset($r['ts']) ? (string) $r['ts'] : '';
            return $r;
        }, $rows);
    }

    /** 读取 metric_processed（按 minute_idx 升序），未清洗时返回 [] */
    public static function loadProcessed(int $sessionId): array
    {
        if ($sessionId <= 0) {
            return [];
        }
        try {
            $rows = Db::all(
                'SELECT minute_idx, ts, online_raw, online_sm, is_filled, is_clipped, quality_flag,'
                . ' momentum, accel, engage_score, participation_index, gmv_per_capita,'
                . ' lag1, lag3, ma5, ma15, hour_sin, hour_cos'
                . ' FROM metric_processed WHERE session_id = ? ORDER BY minute_idx ASC',
                [$sessionId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        return array_map(static function (array $r): array {
            foreach (self::PROC_INT as $f) {
                $r[$f] = isset($r[$f]) ? (int) $r[$f] : 0;
            }
            foreach (self::PROC_FLOAT as $f) {
                $r[$f] = isset($r[$f]) && is_numeric($r[$f]) ? (float) $r[$f] : 0.0;
            }
            $r['quality_flag'] = (string) ($r['quality_flag'] ?? '');
            $r['ts'] = isset($r['ts']) ? (string) $r['ts'] : '';
            return $r;
        }, $rows);
    }

    /** 场次 + 直播间信息（无则 null） */
    public static function session(int $sessionId): ?array
    {
        if ($sessionId <= 0) {
            return null;
        }
        try {
            $row = Db::one(
                'SELECT s.*, r.platform, r.room_id AS platform_room_id, r.room_name, r.anchor_name, r.category'
                . ' FROM live_session s LEFT JOIN live_room r ON r.id = s.room_id WHERE s.id = ? LIMIT 1',
                [$sessionId]
            );
        } catch (\Throwable $e) {
            return null;
        }
        return $row ?: null;
    }

    /** 同直播间历史场次（含场次聚合值），按开播时间升序 */
    public static function roomSessions(int $roomId): array
    {
        if ($roomId <= 0) {
            return [];
        }
        try {
            $rows = Db::all(
                'SELECT id, room_id, session_no, title, started_at, ended_at, duration_sec, viewers_total, uv,'
                . ' peak_online, avg_online, avg_stay_sec, new_followers, likes, comments, shares,'
                . ' gift_value, order_count, gmv, click_count, conversion_rate, click_rate, quality_score,'
                . ' source, status'
                . ' FROM live_session WHERE room_id = ? ORDER BY started_at ASC, id ASC',
                [$roomId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        return array_map(static function (array $r): array {
            foreach (['id', 'room_id', 'session_no', 'duration_sec', 'viewers_total', 'uv', 'peak_online',
                         'avg_online', 'avg_stay_sec', 'new_followers', 'likes', 'comments', 'shares',
                         'order_count', 'click_count'] as $f) {
                $r[$f] = isset($r[$f]) ? (int) $r[$f] : 0;
            }
            foreach (['gift_value', 'gmv', 'conversion_rate', 'click_rate', 'quality_score'] as $f) {
                $r[$f] = isset($r[$f]) && is_numeric($r[$f]) ? (float) $r[$f] : 0.0;
            }
            return $r;
        }, $rows);
    }

    /**
     * 分析信号（只读，不写库）：优先用 metric_processed.online_sm，否则在内存里现算 5 点平滑。
     *
     * @return array<int,array<string,mixed>> 每行：minute_idx, ts, online_raw, online_sm, gmv,
     *         entering, leaving, product_clicks, orders, comments, likes, shares, followers_added
     */
    public static function signal(int $sessionId): array
    {
        $facts = self::load($sessionId);
        if ($facts === []) {
            return [];
        }
        $sm = [];
        foreach (self::loadProcessed($sessionId) as $p) {
            $sm[(int) $p['minute_idx']] = (float) $p['online_sm'];
        }
        $raw = [];
        foreach ($facts as $f) {
            $raw[] = (float) $f['online_viewers'];
        }
        $fallback = self::sma($raw, 5, true);

        $out = [];
        foreach ($facts as $i => $f) {
            $idx = (int) $f['minute_idx'];
            $out[] = [
                'minute_idx'      => $idx,
                'ts'              => (string) $f['ts'],
                'online_raw'      => (float) $f['online_viewers'],
                'online_sm'       => $sm[$idx] ?? (float) ($fallback[$i] ?? $f['online_viewers']),
                'gmv'             => (float) $f['gmv'],
                'entering'        => (float) $f['entering'],
                'leaving'         => (float) $f['leaving'],
                'product_clicks'  => (float) $f['product_clicks'],
                'orders'          => (float) $f['orders'],
                'comments'        => (float) $f['comments'],
                'likes'           => (float) $f['likes'],
                'shares'          => (float) $f['shares'],
                'followers_added' => (float) $f['followers_added'],
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------- 运行记录

    /**
     * 写 analysis_run，返回 run_id（失败返回 0，不抛异常）。
     * result 只保留可复算的必要字段，超长时截断，避免 MEDIUMTEXT 溢出。
     */
    public static function runLog(
        string $type,
        int $sessionId,
        array $params,
        array $result,
        string $summary = '',
        int $durationMs = 0
    ): int {
        try {
            $paramsJson = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $resultJson = (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (strlen($resultJson) > 120000) {
                $resultJson = substr($resultJson, 0, 120000) . '...{truncated}';
            }
            return Db::insert('analysis_run', [
                'session_id'  => max(0, $sessionId),
                'type'        => $type,
                'params'      => $paramsJson,
                'status'      => 'done',
                'result'      => $resultJson,
                'summary'     => mb_substr($summary, 0, 1000),
                'duration_ms' => max(0, $durationMs),
                'user_id'     => 0,
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------- 数值工具

    /** 安全取值：非数字 → 0.0 */
    public static function num($v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }

    /** 安全四舍五入：非有限数归 0，默认 4 位小数 */
    public static function r($v, int $p = 4): float
    {
        $f = (float) $v;
        if (!is_finite($f)) {
            return 0.0;
        }
        return round($f, $p);
    }

    public static function safeDiv($a, $b, float $default = 0.0): float
    {
        $x = (float) $a;
        $y = (float) $b;
        if (abs($y) < 1e-12) {
            return $default;
        }
        $v = $x / $y;
        return is_finite($v) ? $v : $default;
    }

    public static function mean(array $xs): float
    {
        $n = count($xs);
        if ($n === 0) {
            return 0.0;
        }
        return array_sum($xs) / $n;
    }

    /** 标准差；$sample=true 用 n-1 */
    public static function sd(array $xs, bool $sample = true): float
    {
        $n = count($xs);
        if ($n < 2) {
            return 0.0;
        }
        $m = self::mean($xs);
        $ss = 0.0;
        foreach ($xs as $x) {
            $d = (float) $x - $m;
            $ss += $d * $d;
        }
        $den = $sample ? ($n - 1) : $n;
        $v = sqrt($ss / $den);
        return is_finite($v) ? $v : 0.0;
    }

    public static function median(array $xs): float
    {
        return self::quantile($xs, 0.5);
    }

    /** 分位数（线性插值，与 numpy 默认口径一致） */
    public static function quantile(array $xs, float $q): float
    {
        $n = count($xs);
        if ($n === 0) {
            return 0.0;
        }
        $v = array_map('floatval', array_values($xs));
        sort($v);
        if ($n === 1) {
            return $v[0];
        }
        $q = max(0.0, min(1.0, $q));
        $pos = ($n - 1) * $q;
        $lo = (int) floor($pos);
        $hi = (int) ceil($pos);
        if ($lo === $hi) {
            return $v[$lo];
        }
        return $v[$lo] + ($v[$hi] - $v[$lo]) * ($pos - $lo);
    }

    /** IQR 四分位距 */
    public static function iqr(array $xs): float
    {
        if (count($xs) < 2) {
            return 0.0;
        }
        return self::quantile($xs, 0.75) - self::quantile($xs, 0.25);
    }

    /** min-max 归一化到 0~1；全等值时返回 0.5 */
    public static function minmax(array $xs): array
    {
        if ($xs === []) {
            return [];
        }
        $min = min($xs);
        $max = max($xs);
        if ($max - $min < 1e-12) {
            return array_fill(0, count($xs), 0.5);
        }
        $out = [];
        foreach ($xs as $x) {
            $out[] = ((float) $x - $min) / ($max - $min);
        }
        return $out;
    }

    /** 单值 min-max 映射，越界截断 */
    public static function minmaxOne(float $v, float $min, float $max): float
    {
        if ($max - $min < 1e-12) {
            return 0.5;
        }
        return max(0.0, min(1.0, ($v - $min) / ($max - $min)));
    }

    /** z-score 标准化；标准差为 0 时返回全 0 */
    public static function zscore(array $xs): array
    {
        $n = count($xs);
        if ($n === 0) {
            return [];
        }
        $m = self::mean($xs);
        $s = self::sd($xs);
        $out = [];
        foreach ($xs as $x) {
            $out[] = $s > 1e-12 ? ((float) $x - $m) / $s : 0.0;
        }
        return $out;
    }

    /**
     * 滑动平均。
     * @param bool $center true=居中窗口（Cleaner 的 5 点平滑），false=尾部窗口（ma5/ma15 特征）
     * 边缘用窗口内可用点均值（截断），不做首值复制。
     */
    public static function sma(array $xs, int $window, bool $center = true): array
    {
        $n = count($xs);
        $w = max(1, $window);
        if ($n === 0 || $w === 1) {
            return array_map('floatval', array_values($xs));
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            if ($center) {
                $from = $i - intdiv($w - 1, 2);
                $to = $from + $w - 1;
            } else {
                $from = $i - $w + 1;
                $to = $i;
            }
            $from = max(0, $from);
            $to = min($n - 1, $to);
            $sum = 0.0;
            $cnt = 0;
            for ($j = $from; $j <= $to; $j++) {
                $sum += (float) $xs[$j];
                $cnt++;
            }
            $out[] = $cnt > 0 ? $sum / $cnt : 0.0;
        }
        return $out;
    }

    // ------------------------------------------------------- 线性代数（自写）

    /**
     * 高斯消元（部分主元）解 Ax = b。奇异/非有限 → null。
     */
    public static function gaussSolve(array $a, array $b): ?array
    {
        $n = count($b);
        if ($n === 0 || count($a) !== $n) {
            return null;
        }
        $m = [];
        for ($i = 0; $i < $n; $i++) {
            $row = array_values($a[$i] ?? []);
            if (count($row) !== $n) {
                return null;
            }
            $m[$i] = array_map('floatval', $row);
        }
        $v = array_map('floatval', array_values($b));

        for ($col = 0; $col < $n; $col++) {
            $pivot = $col;
            $best = abs($m[$col][$col]);
            for ($row = $col + 1; $row < $n; $row++) {
                if (abs($m[$row][$col]) > $best) {
                    $best = abs($m[$row][$col]);
                    $pivot = $row;
                }
            }
            if ($best < 1e-12) {
                return null;
            }
            if ($pivot !== $col) {
                $tmp = $m[$pivot];
                $m[$pivot] = $m[$col];
                $m[$col] = $tmp;
                $tv = $v[$pivot];
                $v[$pivot] = $v[$col];
                $v[$col] = $tv;
            }
            $p = $m[$col][$col];
            for ($row = $col + 1; $row < $n; $row++) {
                $f = $m[$row][$col] / $p;
                if ($f == 0.0) {
                    continue;
                }
                for ($c = $col; $c < $n; $c++) {
                    $m[$row][$c] -= $f * $m[$col][$c];
                }
                $v[$row] -= $f * $v[$col];
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $s = $v[$i];
            for ($j = $i + 1; $j < $n; $j++) {
                $s -= $m[$i][$j] * $x[$j];
            }
            $diag = $m[$i][$i];
            if (abs($diag) < 1e-12) {
                return null;
            }
            $x[$i] = $s / $diag;
            if (!is_finite($x[$i])) {
                return null;
            }
        }
        return $x;
    }

    /**
     * 高斯-约当求逆（手写 (X'X)^-1）。奇异 → null。
     */
    public static function invert(array $mat): ?array
    {
        $n = count($mat);
        if ($n === 0) {
            return null;
        }
        $a = [];
        for ($i = 0; $i < $n; $i++) {
            $row = array_values($mat[$i] ?? []);
            if (count($row) !== $n) {
                return null;
            }
            $row = array_map('floatval', $row);
            $a[$i] = array_merge($row, array_fill(0, $n, 0.0));
            $a[$i][$n + $i] = 1.0;
        }
        $w = 2 * $n;
        for ($col = 0; $col < $n; $col++) {
            $pivot = $col;
            $best = abs($a[$col][$col]);
            for ($row = $col + 1; $row < $n; $row++) {
                if (abs($a[$row][$col]) > $best) {
                    $best = abs($a[$row][$col]);
                    $pivot = $row;
                }
            }
            if ($best < 1e-12) {
                return null;
            }
            if ($pivot !== $col) {
                $tmp = $a[$pivot];
                $a[$pivot] = $a[$col];
                $a[$col] = $tmp;
            }
            $p = $a[$col][$col];
            for ($c = 0; $c < $w; $c++) {
                $a[$col][$c] /= $p;
            }
            for ($row = 0; $row < $n; $row++) {
                if ($row === $col) {
                    continue;
                }
                $f = $a[$row][$col];
                if (abs($f) < 1e-15) {
                    continue;
                }
                for ($c = 0; $c < $w; $c++) {
                    $a[$row][$c] -= $f * $a[$col][$c];
                }
            }
        }
        $inv = [];
        for ($i = 0; $i < $n; $i++) {
            $row = array_slice($a[$i], $n, $n);
            foreach ($row as $x) {
                if (!is_finite($x)) {
                    return null;
                }
            }
            $inv[$i] = $row;
        }
        return $inv;
    }

    /** 矩阵 × 向量 */
    public static function matVec(array $mat, array $vec): array
    {
        $out = [];
        foreach ($mat as $i => $row) {
            $s = 0.0;
            foreach ($row as $j => $v) {
                $s += (float) $v * (float) ($vec[$j] ?? 0.0);
            }
            $out[$i] = $s;
        }
        return $out;
    }

    /** 本地时间字符串 → 小时（含分钟小数），失败返回 0 */
    public static function hourFloat(string $ts): float
    {
        $t = strtotime($ts);
        if ($t === false) {
            return 0.0;
        }
        return (float) date('G', $t) + (float) date('i', $t) / 60.0;
    }

    /** 分钟索引 → 时间字符串（基准时间 + idx 分钟），失败返回 '' */
    public static function tsAt(string $baseTs, int $minuteIdx): string
    {
        $t = strtotime($baseTs);
        if ($t === false) {
            return '';
        }
        return date('Y-m-d H:i:s', $t + $minuteIdx * 60);
    }
}

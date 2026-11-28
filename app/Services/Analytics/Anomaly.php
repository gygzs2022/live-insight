<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Anomaly —— 滚动 z-score 异常检测（P0 核心）
 *
 * 算法口径：
 *  - 对 online_sm（平滑在线人数）与 gmv（分钟成交额）两条序列分别检测；
 *  - 滚动窗口 20 分钟，**只使用当前点之前**的窗口（避免极值污染自身基线），
 *    窗口内样本数 <5 时不判定（无法估计波动）；
 *  - z = (value - 窗口均值) / 窗口标准差，|z| >= 2.5 记为异常；
 *  - 窗口标准差 ≈0（整段平稳）时用 max(1, |均值|×1% ) 作下限，避免 z 爆炸：
 *    完全相同的点 z=0 不误报，真实跳变仍能触发；
 *  - 3 连击抑制：连续同向超阈的点合并为 1 个事件（取 |z| 最大的那一分钟），
 *    且与已输出事件同向且间隔 <=3 分钟的事件被吞并，杜绝「一次抖动刷屏」；
 *  - level：|z| >= 4 critical，|z| >= 2.5 warn；
 *  - 结果写 anomaly_event（每次运行独立 run_id，不删除历史事件）。
 *
 * 边界：无数据/单条/全 0/恒定序列 → events=[]，count=0，结构合法。
 */
final class Anomaly
{
    public const WINDOW = 20;
    public const SIGMA = 2.5;
    private const MIN_SAMPLES = 5;
    private const MERGE_GAP = 3;
    private const METRICS = ['online_sm', 'gmv'];

    /** 契约方法：检测 + 落库，返回 ['run_id','threshold','window','events','count'] */
    public static function detect(int $sessionId, array $opts = []): array
    {
        $t0 = microtime(true);
        $res = self::compute($sessionId, $opts);
        $params = [
            'window'    => $res['window'],
            'threshold' => $res['threshold'],
            'metrics'   => $res['metrics'],
            'merge_gap' => self::MERGE_GAP,
        ];
        $byMetric = [];
        foreach ($res['events'] as $e) {
            $byMetric[$e['metric']] = ($byMetric[$e['metric']] ?? 0) + 1;
        }
        $summary = sprintf(
            '滚动 z 检测（窗口 %d、σ %.1f）：异常 %d 个%s',
            $res['window'],
            $res['threshold'],
            $res['count'],
            $byMetric === [] ? '（无异常）' : '（' . implode('、', array_map(
                static fn($k, $v) => $k . ' ' . $v,
                array_keys($byMetric),
                array_values($byMetric)
            )) . '）'
        );
        $runId = Series::runLog(
            'anomaly',
            $sessionId,
            $params,
            ['count' => $res['count'], 'events' => $res['events']],
            $summary,
            (int) round((microtime(true) - $t0) * 1000)
        );
        self::persist($sessionId, $runId, $res['events']);
        return array_merge(['run_id' => $runId], $res);
    }

    /**
     * 纯计算（不写库），供 Summary / 告警复用。
     * @return array{threshold:float,window:int,metrics:array,events:array,count:int}
     */
    public static function compute(int $sessionId, array $opts = []): array
    {
        $window = max(3, (int) ($opts['window'] ?? self::WINDOW));
        $sigma = (float) ($opts['sigma'] ?? self::SIGMA);
        $metrics = $opts['metrics'] ?? self::METRICS;
        $rows = Series::signal($sessionId);

        $base = ['threshold' => Series::r($sigma, 2), 'window' => $window, 'metrics' => $metrics];
        if ($rows === []) {
            return array_merge($base, ['events' => [], 'count' => 0]);
        }

        $events = [];
        foreach ($metrics as $metric) {
            if (!array_key_exists($metric, $rows[0])) {
                continue;
            }
            $vals = [];
            foreach ($rows as $r) {
                $vals[] = (float) $r[$metric];
            }
            foreach (self::scan($rows, $vals, (string) $metric, $window, $sigma) as $e) {
                $events[] = $e;
            }
        }
        usort($events, static function (array $a, array $b): int {
            return [$a['minute_idx'], $a['metric']] <=> [$b['minute_idx'], $b['metric']];
        });
        return array_merge($base, ['events' => $events, 'count' => count($events)]);
    }

    /** 单条序列扫描 + 连击合并 */
    private static function scan(array $rows, array $vals, string $metric, int $window, float $sigma): array
    {
        $n = count($vals);
        if ($n < self::MIN_SAMPLES + 1) {
            return [];
        }
        /** @var array<int,array{z:float,base:float}> $cand 候选点 */
        $cand = [];
        for ($i = 0; $i < $n; $i++) {
            $from = max(0, $i - $window);
            $win = array_slice($vals, $from, $i - $from);
            if (count($win) < self::MIN_SAMPLES) {
                continue;
            }
            $m = Series::mean($win);
            $s = Series::sd($win);
            if ($s < 1e-9) {
                $s = max(1.0, abs($m) * 0.01);
            }
            $z = ($vals[$i] - $m) / $s;
            if (!is_finite($z)) {
                continue;
            }
            if (abs($z) >= $sigma) {
                $cand[$i] = ['z' => $z, 'base' => $m];
            }
        }
        if ($cand === []) {
            return [];
        }

        // 连续同向合并（3 连击抑制）：取 |z| 最大的点代表整段
        $runs = [];
        $cur = null;
        $prevIdx = null;
        foreach ($cand as $i => $c) {
            $dir = $c['z'] > 0 ? 'up' : 'down';
            if ($cur !== null && $prevIdx !== null && $i === $prevIdx + 1 && $cur['direction'] === $dir) {
                $cur['len']++;
                $cur['to'] = $i;
                if (abs($c['z']) > abs($cur['z'])) {
                    $cur['z'] = $c['z'];
                    $cur['base'] = $c['base'];
                    $cur['idx'] = $i;
                }
            } else {
                if ($cur !== null) {
                    $runs[] = $cur;
                }
                $cur = [
                    'idx'       => $i,
                    'from'      => $i,
                    'to'        => $i,
                    'len'       => 1,
                    'z'         => $c['z'],
                    'base'      => $c['base'],
                    'direction' => $dir,
                ];
            }
            $prevIdx = $i;
        }
        if ($cur !== null) {
            $runs[] = $cur;
        }

        // 跨段抑制：同向且与上一事件间隔 <= MERGE_GAP 分钟的事件吞并（保留更强的一个）
        $out = [];
        foreach ($runs as $runItem) {
            $idx = (int) $runItem['idx'];
            $z = (float) $runItem['z'];
            $dir = (string) $runItem['direction'];
            if ($out !== []) {
                $last = $out[count($out) - 1];
                $sameDir = $last['direction'] === $dir;
                $close = abs($idx - (int) $last['minute_idx']) <= self::MERGE_GAP;
                if ($sameDir && $close) {
                    if (abs($z) > abs((float) $last['z_score'])) {
                        array_pop($out);
                        // 用更强者替换（继续走下面的插入逻辑）
                    } else {
                        continue;
                    }
                }
            }
            $level = abs($z) >= 4.0 ? 'critical' : 'warn';
            $out[] = [
                'minute_idx' => $idx,
                'ts'         => (string) ($rows[$idx]['ts'] ?? ''),
                'metric'     => $metric,
                'value'      => Series::r($vals[$idx], 2),
                'baseline'   => Series::r($runItem['base'], 2),
                'z_score'    => Series::r($z, 2),
                'direction'  => $dir,
                'level'      => $level,
                'rule'       => sprintf('rollz_w%d_s%.1f_run%d', $window, $sigma, (int) $runItem['len']),
            ];
        }
        return $out;
    }

    /** 写 anomaly_event（批量，失败不抛异常） */
    private static function persist(int $sessionId, int $runId, array $events): void
    {
        if ($events === []) {
            return;
        }
        try {
            Db::begin();
            foreach (array_chunk($events, 100) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?,?)'));
                $sql = 'INSERT INTO anomaly_event (session_id, run_id, minute_idx, ts, metric, value,'
                    . ' baseline, z_score, direction, level, rule, status) VALUES ' . $place;
                $params = [];
                foreach ($chunk as $e) {
                    $params[] = $sessionId;
                    $params[] = $runId;
                    $params[] = (int) $e['minute_idx'];
                    $params[] = $e['ts'] !== '' ? $e['ts'] : date('Y-m-d H:i:s');
                    $params[] = $e['metric'];
                    $params[] = $e['value'];
                    $params[] = $e['baseline'];
                    $params[] = $e['z_score'];
                    $params[] = $e['direction'];
                    $params[] = $e['level'];
                    $params[] = $e['rule'];
                    $params[] = 'open';
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
        }
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * PeakFinder —— 在线人数曲线的峰谷识别（P0 核心）
 *
 * 算法口径（对 online_sm 平滑序列）：
 *  1) 候选极值：局部极大/极小，平台段（连续等值）取平台中心为一个候选，
 *     两端点不判（端点没有右侧/左侧可比，避免把开场/收尾误判成峰）。
 *  2) prominence（显著度）：从候选向左右扩展，直到遇到「比候选更高（更低）」的点或序列边界，
 *     取左右两侧各自的最小（最大）值，prominence = 候选值 - max(左基, 右基)。
 *     这是标准 topographic prominence，能排除「整体上升趋势里的一个小回撤」这类伪峰。
 *  3) 过滤：prominence_ratio = prominence / 序列最大值（分母下限 1）>= 15%（可配 opts.min_prominence）。
 *     返回值里的 prominence 是**百分比**（如 23.45 表示 23.45%），与 peak_valley.prominence DECIMAL(12,2) 对齐；
 *     另给 prominence_ratio（0.2345）方便前端画高度。
 *  4) 间距抑制：同类型极值之间至少间隔 5 分钟（可配 opts.min_gap），
 *     冲突时保留 prominence 更大的一个；峰与谷分别独立约束（一次尖峰后的回落仍可单独记谷）。
 *  5) width：半显著度宽度（自峰顶向下到 peak - prom/2 的分钟数，左右合计）——描述这个峰「有多宽」。
 *
 * 边界：无数据 → peaks/valleys 为空数组；单条/恒定序列 → 无候选，返回空结构；
 * 峰数过多时按 prominence 排序截断（默认最多 50 个），避免前端刷屏。
 *
 * 落库：peak_valley（type='peak'|'valley'）；analysis_run type='peak'。
 */
final class PeakFinder
{
    private const MAX_ITEMS = 50;

    /** 契约方法：识别 + 落库 */
    public static function find(int $sessionId, array $opts = []): array
    {
        $t0 = microtime(true);
        $res = self::compute($sessionId, $opts);
        $runId = Series::runLog(
            'peak',
            $sessionId,
            ['min_prominence' => $res['min_prominence'], 'min_gap' => $res['min_gap'], 'metric' => 'online_sm'],
            [
                'peaks'  => count($res['peaks']),
                'valleys' => count($res['valleys']),
                'items'  => $res['peaks'],
            ],
            sprintf('峰谷识别：峰 %d 个、谷 %d 个（prominence≥%.0f%%、间距≥%d 分钟）',
                count($res['peaks']), count($res['valleys']),
                $res['min_prominence'] * 100, $res['min_gap']),
            (int) round((microtime(true) - $t0) * 1000)
        );
        self::persist($sessionId, $runId, $res['peaks'], $res['valleys']);
        return array_merge(['run_id' => $runId], $res);
    }

    /** 纯计算（不写库），供 Summary 复用 */
    public static function compute(int $sessionId, array $opts = []): array
    {
        $minProm = (float) ($opts['min_prominence'] ?? 0.15);
        if ($minProm > 1.0) {
            $minProm /= 100.0; // 允许调用方按百分数传 15
        }
        $minGap = max(1, (int) ($opts['min_gap'] ?? 5));
        $rows = Series::signal($sessionId);
        $base = ['min_prominence' => $minProm, 'min_gap' => $minGap];
        if (count($rows) < 3) {
            return array_merge($base, ['peaks' => [], 'valleys' => []]);
        }

        $vals = [];
        foreach ($rows as $r) {
            $vals[] = (float) $r['online_sm'];
        }
        $denom = max(1.0, max($vals));

        $peaks = self::extrema($rows, $vals, true, $minProm, $minGap, $denom);
        $valleys = self::extrema($rows, $vals, false, $minProm, $minGap, $denom);
        return array_merge($base, ['peaks' => $peaks, 'valleys' => $valleys]);
    }

    /** 提取一类极值（$wantMax=true 找峰，false 找谷） */
    private static function extrema(array $rows, array $vals, bool $wantMax, float $minProm, int $minGap, float $denom): array
    {
        $n = count($vals);
        $s = $wantMax ? 1.0 : -1.0; // 谷 = 取反后的峰
        $h = [];
        for ($i = 0; $i < $n; $i++) {
            $h[$i] = $s * $vals[$i];
        }

        // 1) 候选：平台段中心；端点不判
        $cand = [];
        $i = 1;
        while ($i < $n - 1) {
            $j = $i;
            while ($j + 1 < $n - 1 && abs($h[$j + 1] - $h[$i]) < 1e-9) {
                $j++;
            }
            $leftOk = $h[$i - 1] < $h[$i] - 1e-9;
            $rightOk = ($j + 1 < $n) ? $h[$j + 1] < $h[$i] - 1e-9 : false;
            if ($leftOk && $rightOk) {
                $cand[] = (int) floor(($i + $j) / 2);
            }
            $i = $j + 1;
        }
        if ($cand === []) {
            return [];
        }

        // 2) prominence
        $items = [];
        foreach ($cand as $p) {
            $peak = $h[$p];
            $leftMin = $peak;
            for ($k = $p - 1; $k >= 0; $k--) {
                if ($h[$k] > $peak + 1e-9) {
                    break;
                }
                if ($h[$k] < $leftMin) {
                    $leftMin = $h[$k];
                }
            }
            $rightMin = $peak;
            for ($k = $p + 1; $k < $n; $k++) {
                if ($h[$k] > $peak + 1e-9) {
                    break;
                }
                if ($h[$k] < $rightMin) {
                    $rightMin = $h[$k];
                }
            }
            $prom = $peak - max($leftMin, $rightMin);
            if (!is_finite($prom) || $prom <= 0) {
                continue;
            }
            $ratio = $prom / $denom;
            if ($ratio < $minProm) {
                continue;
            }
            // 3) 半显著度宽度
            $level = $peak - $prom / 2.0;
            $w = 1;
            for ($k = $p - 1; $k >= 0 && $h[$k] >= $level; $k--) {
                $w++;
            }
            for ($k = $p + 1; $k < $n && $h[$k] >= $level; $k++) {
                $w++;
            }
            $items[] = [
                'minute_idx'        => $p,
                'ts'                => (string) ($rows[$p]['ts'] ?? ''),
                'value'             => Series::r($vals[$p], 2),
                'prominence'        => Series::r($ratio * 100, 2),
                'prominence_ratio'  => Series::r($ratio, 4),
                'width'             => min(32767, $w),
            ];
        }
        if ($items === []) {
            return [];
        }

        // 4) 间距抑制：prominence 降序贪心
        usort($items, static fn(array $a, array $b): int => $b['prominence_ratio'] <=> $a['prominence_ratio']);
        $kept = [];
        foreach ($items as $it) {
            $ok = true;
            foreach ($kept as $k) {
                if (abs((int) $k['minute_idx'] - (int) $it['minute_idx']) < $minGap) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $kept[] = $it;
                if (count($kept) >= self::MAX_ITEMS) {
                    break;
                }
            }
        }
        usort($kept, static fn(array $a, array $b): int => $a['minute_idx'] <=> $b['minute_idx']);
        return $kept;
    }

    private static function persist(int $sessionId, int $runId, array $peaks, array $valleys): void
    {
        $all = [];
        foreach ($peaks as $p) {
            $all[] = ['peak', $p];
        }
        foreach ($valleys as $v) {
            $all[] = ['valley', $v];
        }
        if ($all === []) {
            return;
        }
        try {
            Db::begin();
            foreach (array_chunk($all, 100) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?)'));
                $sql = 'INSERT INTO peak_valley (session_id, run_id, type, minute_idx, ts, value, prominence, width)'
                    . ' VALUES ' . $place;
                $params = [];
                foreach ($chunk as [$type, $it]) {
                    $params[] = $sessionId;
                    $params[] = $runId;
                    $params[] = $type;
                    $params[] = (int) $it['minute_idx'];
                    $params[] = $it['ts'] !== '' ? $it['ts'] : date('Y-m-d H:i:s');
                    $params[] = $it['value'];
                    $params[] = $it['prominence'];
                    $params[] = (int) $it['width'];
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
        }
    }
}

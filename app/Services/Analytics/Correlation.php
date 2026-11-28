<?php
declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Correlation —— 指标间 Pearson 相关矩阵（P2）
 *
 * 指标（8 条分钟级序列）：在线人数(online)、进入(entering)、商品点击(clicks)、下单(orders)、
 * GMV(gmv)、评论(comments)、点赞(likes)、分享(shares)。
 *
 * 算法口径：
 *  r = Σ(x-x̄)(y-ȳ) / sqrt(Σ(x-x̄)²·Σ(y-ȳ)²)，样本级 Pearson，逐分钟配对（同一 minute_idx）；
 *  - 任一侧方差 ≈0（整段恒定，如无订单）时 r 无定义 → 记 0（并在 constant 字段标出，避免前端画成"强相关"）；
 *  - 对角线：该变量有方差记 1，方差为 0 记 0；
 *  - strong：|r| >= 0.6 的指标对，**每对只出现一次**（i<j），按 |r| 降序；
 *  - 只做描述性统计，不做显著性检验（分钟级数据自相关强，p 值会严重高估显著性，不展示以免误导）。
 *
 * 边界：无数据/单条 → labels 齐全、matrix 全 0（对角线也 0）、strong=[]，结构合法不抛异常。
 * 落库：analysis_run(type='corr')。
 */
final class Correlation
{
    /** 键 => 中文标签（顺序即矩阵行序） */
    private const LABELS = [
        'online'   => '在线人数',
        'entering' => '进入人数',
        'clicks'   => '商品点击',
        'orders'   => '下单数',
        'gmv'      => 'GMV',
        'comments' => '评论数',
        'likes'    => '点赞数',
        'shares'   => '分享数',
    ];

    /** 契约方法 */
    public static function run(int $sessionId): array
    {
        $t0 = microtime(true);
        $rows = Series::signal($sessionId);
        $keys = array_keys(self::LABELS);
        $d = count($keys);

        $cols = [];
        foreach ($keys as $k) {
            $cols[$k] = [];
        }
        // signal() 的字段名与 correlation 键名的映射
        $map = [
            'online'   => 'online_sm',
            'entering' => 'entering',
            'clicks'   => 'product_clicks',
            'orders'   => 'orders',
            'gmv'      => 'gmv',
            'comments' => 'comments',
            'likes'    => 'likes',
            'shares'   => 'shares',
        ];
        foreach ($rows as $r) {
            foreach ($keys as $k) {
                $v = (float) ($r[$map[$k]] ?? 0.0);
                $cols[$k][] = is_finite($v) ? $v : 0.0;
            }
        }
        $n = count($rows);

        $stats = [];
        $constant = [];
        foreach ($keys as $k) {
            $m = Series::mean($cols[$k]);
            $s = Series::sd($cols[$k]);
            $stats[$k] = ['mean' => $m, 'sd' => $s];
            $constant[$k] = $s < 1e-12;
        }

        $matrix = [];
        $strong = [];
        for ($i = 0; $i < $d; $i++) {
            $row = [];
            for ($j = 0; $j < $d; $j++) {
                $ki = $keys[$i];
                $kj = $keys[$j];
                if ($i === $j) {
                    $r = $constant[$ki] ? 0.0 : 1.0;
                } elseif ($n < 2 || $constant[$ki] || $constant[$kj]) {
                    $r = 0.0;
                } else {
                    $r = self::pearson($cols[$ki], $cols[$kj], $stats[$ki]['mean'], $stats[$kj]['mean'], $stats[$ki]['sd'], $stats[$kj]['sd'], $n);
                }
                $row[] = Series::r($r, 4);
                if ($j > $i && abs($r) >= 0.6 && !$constant[$ki] && !$constant[$kj]) {
                    $strong[] = [
                        'a'     => self::LABELS[$ki],
                        'b'     => self::LABELS[$kj],
                        'a_key' => $ki,
                        'b_key' => $kj,
                        'r'     => Series::r($r, 4),
                        'abs'   => Series::r(abs($r), 4),
                    ];
                }
            }
            $matrix[] = $row;
        }
        usort($strong, static fn(array $a, array $b): int => $b['abs'] <=> $a['abs']);
        foreach ($strong as &$s) {
            unset($s['abs']);
        }
        unset($s);

        $result = [
            'labels'   => array_values(self::LABELS),
            'keys'     => $keys,
            'matrix'   => $matrix,
            'strong'   => $strong,
            'samples'  => $n,
            'constant' => array_keys(array_filter($constant)),
        ];

        $runId = Series::runLog(
            'corr',
            $sessionId,
            ['method' => 'pearson', 'labels' => $keys, 'threshold' => 0.6, 'samples' => $n],
            $result,
            $n === 0
                ? '无分钟数据，相关矩阵为空'
                : sprintf(
                    'Pearson 相关矩阵（%d 个指标 × %d 分钟）：强相关 %d 对%s',
                    $d,
                    $n,
                    count($strong),
                    $strong === [] ? '' : '，最强「' . $strong[0]['a'] . '↔' . $strong[0]['b'] . '」r=' . $strong[0]['r']
                ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        return array_merge(['run_id' => $runId], $result);
    }

    private static function pearson(array $x, array $y, float $mx, float $my, float $sx, float $sy, int $n): float
    {
        if ($n < 2 || $sx < 1e-12 || $sy < 1e-12) {
            return 0.0;
        }
        $cov = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $cov += ((float) $x[$i] - $mx) * ((float) $y[$i] - $my);
        }
        $cov /= ($n - 1);
        $r = $cov / ($sx * $sy);
        if (!is_finite($r)) {
            return 0.0;
        }
        return max(-1.0, min(1.0, $r));
    }
}

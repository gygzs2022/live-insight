<?php
declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Clusterer —— 分钟形态聚类（P2，k-means + 轮廓系数）
 *
 * 特征（取自 Features 的四维，统一 z-score 标准化后聚类，避免量纲主导距离）：
 *   online_sm（平滑在线）、engage_score（互动热情 0~100）、gmv_per_capita（元/人）、momentum（人数动量）
 *
 * 算法口径：
 *  - 纯 PHP k-means（Lloyd）：初始中心按分钟索引**等距取点**（确定性，保证同一场次结果可复现，
 *    不用随机种子，避免「每次跑不一样」）；
 *  - 迭代上限 100 轮，中心位移 < 1e-6 提前收敛；空簇用「离自己中心最远的点」重新播种；
 *  - 轮廓系数 silhouette = mean((b-a)/max(a,b))，b=到最近其他簇的平均距离、a=簇内平均距离；
 *    分钟数 > 200 时对样本随机但不重复地抽样（固定步长），把 O(n²) 降到可控；
 *  - 标签：把簇中心还原到原始量纲，与全场中位数比较——
 *      在线高 & GMV 高 → 「高人气高转化」；在线高 & GMV 低 → 「高人气低转化」；
 *      在线低 & GMV 高 → 「低人气高转化」；否则「低人气低转化」；
 *      互动分 ≥ 全场中位数时标签追加「·活跃」。
 *
 * k 保护（契约要求 k∈[2,6] 自动收敛）：
 *  - k < 2 → 收敛到 2；k > 6 → 收敛到 6；k > 可聚类分钟数 → 收敛到分钟数；
 *  - 返回 requested_k / k_adjusted / note 说明收敛原因；
 *  - 分钟数 < 2 → 无法聚类，clusters=[]、k=0、silhouette=0，结构合法不抛异常。
 *
 * 落库：analysis_run(type='cluster')。
 */
final class Clusterer
{
    public const K_MIN = 2;
    public const K_MAX = 6;
    private const MAX_ITER = 100;
    private const SIL_SAMPLE = 200;

    /** 契约方法 */
    public static function run(int $sessionId, int $k = 4): array
    {
        $t0 = microtime(true);
        $feat = Features::compute($sessionId, false);
        $rows = $feat['rows'];
        $n = count($rows);
        $requested = $k;
        $note = '';

        if ($n < 2) {
            $result = [
                'k'          => 0,
                'requested_k' => $requested,
                'k_adjusted' => false,
                'clusters'   => [],
                'silhouette' => 0.0,
                'points'     => $n,
                'note'       => '分钟数不足 2，无法聚类',
            ];
            $runId = Series::runLog(
                'cluster',
                $sessionId,
                ['k' => $requested, 'k_min' => self::K_MIN, 'k_max' => self::K_MAX, 'features' => Features::FEATURE_NAMES],
                $result,
                '分钟数不足 2，聚类为空',
                (int) round((microtime(true) - $t0) * 1000)
            );
            return array_merge(['run_id' => $runId], $result);
        }

        $kUse = $k;
        if ($kUse < self::K_MIN) {
            $kUse = self::K_MIN;
            $note .= sprintf('k=%d 小于下限 %d，自动收敛为 %d；', $k, self::K_MIN, $kUse);
        } elseif ($kUse > self::K_MAX) {
            $kUse = self::K_MAX;
            $note .= sprintf('k=%d 超过上限 %d，自动收敛为 %d；', $k, self::K_MAX, $kUse);
        }
        if ($kUse > $n) {
            $kUse = $n;
            $note .= sprintf('k 大于可聚类分钟数 %d，收敛为 %d；', $n, $kUse);
        }

        // 特征矩阵（标准化）
        $cols = Features::FEATURE_NAMES;
        $rawMat = [];
        $minuteIdx = [];
        foreach ($rows as $r) {
            $vec = [];
            foreach ($cols as $c) {
                $vec[] = (float) ($r[$c] ?? 0.0);
            }
            $rawMat[] = $vec;
            $minuteIdx[] = (int) $r['minute_idx'];
        }
        $dim = count($cols);
        $means = array_fill(0, $dim, 0.0);
        $sds = array_fill(0, $dim, 1.0);
        for ($j = 0; $j < $dim; $j++) {
            $col = [];
            foreach ($rawMat as $vec) {
                $col[] = $vec[$j];
            }
            $means[$j] = Series::mean($col);
            $s = Series::sd($col);
            $sds[$j] = $s > 1e-9 ? $s : 1.0;
        }
        $x = [];
        foreach ($rawMat as $vec) {
            $z = [];
            foreach ($vec as $j => $v) {
                $z[] = ($v - $means[$j]) / $sds[$j];
            }
            $x[] = $z;
        }

        [$assign, $centers, $iter] = self::kmeans($x, $kUse);

        // 簇聚合（原始量纲中心 + 规模 + 分钟索引）
        $members = array_fill(0, $kUse, []);
        foreach ($assign as $i => $c) {
            $members[$c][] = $i;
        }
        $globalMed = [];
        for ($j = 0; $j < $dim; $j++) {
            $col = [];
            foreach ($rawMat as $vec) {
                $col[] = $vec[$j];
            }
            $globalMed[$j] = Series::median($col);
        }

        $clusters = [];
        foreach ($members as $c => $idxs) {
            $size = count($idxs);
            $center = [];
            for ($j = 0; $j < $dim; $j++) {
                $sum = 0.0;
                foreach ($idxs as $i) {
                    $sum += $rawMat[$i][$j];
                }
                $center[$cols[$j]] = $size > 0 ? Series::r($sum / $size, 2) : 0.0;
            }
            $mins = [];
            foreach ($idxs as $i) {
                $mins[] = $minuteIdx[$i];
            }
            sort($mins);
            $clusters[] = [
                'cluster' => $c,
                'size'    => $size,
                'share'   => Series::r($size / max(1, $n), 4),
                'center'  => $center,
                'label'   => self::label($center, $globalMed, $cols),
                'minutes' => array_slice($mins, 0, 20),
            ];
        }
        usort($clusters, static fn(array $a, array $b): int => $b['size'] <=> $a['size']);
        // 重排 cluster 序号为 0..k-1（按规模降序，前端图例更稳定）
        foreach ($clusters as $i => &$cl) {
            $cl['cluster'] = $i;
        }
        unset($cl);

        $sil = self::silhouette($x, $assign, $kUse);
        if ($kUse !== $k || $k > self::K_MAX || $k < self::K_MIN) {
            $note .= 'k_adjusted=true';
        }
        $result = [
            'k'           => $kUse,
            'requested_k' => $requested,
            'k_adjusted'  => $kUse !== $requested,
            'clusters'    => $clusters,
            'silhouette'  => Series::r($sil, 4),
            'points'      => $n,
            'iterations'  => $iter,
            'features'    => $cols,
            'note'        => trim($note, '；'),
        ];

        $runId = Series::runLog(
            'cluster',
            $sessionId,
            ['k' => $requested, 'k_used' => $kUse, 'k_min' => self::K_MIN, 'k_max' => self::K_MAX, 'features' => $cols],
            ['k' => $kUse, 'silhouette' => $result['silhouette'], 'clusters' => $clusters],
            sprintf(
                'k-means：请求 k=%d → 实际 k=%d（%d 个分钟点），轮廓系数 %.4f，最大簇 %d 点',
                $requested,
                $kUse,
                $n,
                $result['silhouette'],
                $clusters[0]['size'] ?? 0
            ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        return array_merge(['run_id' => $runId], $result);
    }

    /** Lloyd 迭代：确定性等距初始化；返回 [assign, centers, iterations] */
    private static function kmeans(array $x, int $k): array
    {
        $n = count($x);
        $dim = count($x[0]);
        $centers = [];
        for ($c = 0; $c < $k; $c++) {
            $idx = $k <= 1 ? 0 : (int) round($c * ($n - 1) / max(1, $k - 1));
            $idx = max(0, min($n - 1, $idx));
            $centers[$c] = $x[$idx];
        }
        $assign = array_fill(0, $n, 0);
        $iter = 0;
        for (; $iter < self::MAX_ITER; $iter++) {
            $changed = false;
            foreach ($x as $i => $vec) {
                $best = 0;
                $bestD = INF;
                foreach ($centers as $c => $ctr) {
                    $d = 0.0;
                    for ($j = 0; $j < $dim; $j++) {
                        $df = $vec[$j] - $ctr[$j];
                        $d += $df * $df;
                    }
                    if ($d < $bestD) {
                        $bestD = $d;
                        $best = $c;
                    }
                }
                if ($assign[$i] !== $best) {
                    $assign[$i] = $best;
                    $changed = true;
                }
            }
            // 重算中心
            $sum = array_fill(0, $k, array_fill(0, $dim, 0.0));
            $cnt = array_fill(0, $k, 0);
            foreach ($x as $i => $vec) {
                $c = $assign[$i];
                $cnt[$c]++;
                for ($j = 0; $j < $dim; $j++) {
                    $sum[$c][$j] += $vec[$j];
                }
            }
            $shift = 0.0;
            for ($c = 0; $c < $k; $c++) {
                if ($cnt[$c] === 0) {
                    // 空簇重播：取离自身中心最远的点
                    $far = 0;
                    $farD = -1.0;
                    foreach ($x as $i => $vec) {
                        $ctr = $centers[$assign[$i]];
                        $d = 0.0;
                        for ($j = 0; $j < $dim; $j++) {
                            $df = $vec[$j] - $ctr[$j];
                            $d += $df * $df;
                        }
                        if ($d > $farD) {
                            $farD = $d;
                            $far = $i;
                        }
                    }
                    $centers[$c] = $x[$far];
                    continue;
                }
                $new = [];
                for ($j = 0; $j < $dim; $j++) {
                    $new[$j] = $sum[$c][$j] / $cnt[$c];
                    $shift = max($shift, abs($new[$j] - $centers[$c][$j]));
                }
                $centers[$c] = $new;
            }
            if (!$changed || $shift < 1e-6) {
                break;
            }
        }
        return [$assign, $centers, $iter];
    }

    /** 轮廓系数（样本上限 SIL_SAMPLE，固定步长抽样，结果可复现） */
    private static function silhouette(array $x, array $assign, int $k): float
    {
        $n = count($x);
        if ($n < 3 || $k < 2) {
            return 0.0;
        }
        $step = max(1, (int) ceil($n / self::SIL_SAMPLE));
        $dim = count($x[0]);
        $total = 0.0;
        $cnt = 0;
        for ($i = 0; $i < $n; $i += $step) {
            $ci = $assign[$i];
            $sumSame = 0.0;
            $sameCnt = 0;
            $sumOther = array_fill(0, $k, 0.0);
            $otherCnt = array_fill(0, $k, 0);
            foreach ($x as $j => $vec) {
                if ($j === $i) {
                    continue;
                }
                $d = 0.0;
                for ($f = 0; $f < $dim; $f++) {
                    $df = $x[$i][$f] - $vec[$f];
                    $d += $df * $df;
                }
                $d = sqrt($d);
                $cj = $assign[$j];
                if ($cj === $ci) {
                    $sumSame += $d;
                    $sameCnt++;
                } else {
                    $sumOther[$cj] += $d;
                    $otherCnt[$cj]++;
                }
            }
            $a = $sameCnt > 0 ? $sumSame / $sameCnt : 0.0;
            $b = INF;
            for ($c = 0; $c < $k; $c++) {
                if ($c === $ci || $otherCnt[$c] === 0) {
                    continue;
                }
                $m = $sumOther[$c] / $otherCnt[$c];
                if ($m < $b) {
                    $b = $m;
                }
            }
            if (!is_finite($b)) {
                continue;
            }
            $den = max($a, $b);
            if ($den > 1e-12) {
                $total += ($b - $a) / $den;
                $cnt++;
            }
        }
        return $cnt > 0 ? $total / $cnt : 0.0;
    }

    /** 业务标签：与全场中位数比较 */
    private static function label(array $center, array $med, array $cols): string
    {
        $online = (float) ($center['online_sm'] ?? 0.0);
        $gmv = (float) ($center['gmv_per_capita'] ?? 0.0);
        $eng = (float) ($center['engage_score'] ?? 0.0);
        $highOnline = $online >= (float) $med[0];
        $highGmv = $gmv >= (float) $med[2];
        if ($highOnline && $highGmv) {
            $base = '高人气高转化';
        } elseif ($highOnline) {
            $base = '高人气低转化';
        } elseif ($highGmv) {
            $base = '低人气高转化';
        } else {
            $base = '低人气低转化';
        }
        if ($eng >= (float) $med[1]) {
            $base .= '·活跃';
        }
        return $base;
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Regression —— 场次 GMV 多元线性回归（P2）
 *
 * 口径：
 *  目标变量 y = 场次 GMV；自变量（5 个，跨场次可比、非泄漏的先验可得指标）：
 *    avg_online（平均在线）、avg_stay_sec（平均停留秒）、click_rate（点击率）、
 *    comments（评论数）、session_no（场次序号，捕捉账号成长趋势）。
 *
 *  解法（纯手写，不依赖外部库）：
 *   1) 自变量与因变量都做 z-score 标准化，避免量纲差异导致正规方程病态；
 *   2) β = (X'X + λI)^-1 X'y，λ 取 0.01；若 (X'X) 奇异（变量共线/样本过少）逐级放大 λ（0.01→1→100）重试，
 *      仍失败则退化为「只含截距」的均值模型（beta 全 0），并标 degraded；
 *   3) 系数反标准化回原始尺度：b_j = γ_j·sd_y/sd_xj，b0 = ȳ - Σ b_j·x̄_j，便于业务解读（每 +1 单位 x 带来的 GMV 变化）；
 *   4) 标准误：se_j = sqrt(σ²·[(X'X+λI)^-1]_jj)·sd_y/sd_xj，σ² = SSE/(n-k)（n<=k 时无法估计，se/t 记 0 并标 degraded）；
 *   5) r2 = 1 - SSE/SST；train_mape 单位百分比，分母取 max(|y|, 1)。
 *
 *  预测「下一场」：自变量取**最近 3 场的均值**（下一场尚未发生，只能用近期画像外推），
 *  区间 = pred ± 1.96·σ（σ = 训练残差标准差），下限截断 0。
 *
 *  降级（degraded=true，但**仍然返回结果**）：
 *   - 场次数 n < 8（契约要求：小样本也给结果，只是不可过度解读）；
 *   - n <= 参数个数（6）、正规方程奇异、残差方差无法估计；
 *   - n = 0：系数全 0、predict=0、r2=0。
 *
 * 落库：analysis_run(type='regression')。
 */
final class Regression
{
    private const RIDGE = 0.01;
    private const MIN_SAMPLES = 8;
    private const Z95 = 1.959964;

    /** 自变量（顺序即系数输出顺序） */
    private const FEATURES = [
        ['key' => 'avg_online',   'label' => '平均在线人数'],
        ['key' => 'avg_stay_sec', 'label' => '平均停留时长(秒)'],
        ['key' => 'click_rate',   'label' => '商品点击率'],
        ['key' => 'comments',     'label' => '评论数'],
        ['key' => 'session_no',   'label' => '场次序号'],
    ];

    /** 契约方法 */
    public static function fit(int $roomId, ?int $sessionId = null): array
    {
        $t0 = microtime(true);
        $sessions = Series::roomSessions($roomId);
        if ($sessionId !== null && $sessionId > 0) {
            $cutoff = null;
            foreach ($sessions as $s) {
                if ((int) $s['id'] === $sessionId) {
                    $cutoff = (string) $s['started_at'];
                    break;
                }
            }
            if ($cutoff !== null) {
                $sessions = array_values(array_filter(
                    $sessions,
                    static fn(array $s): bool => (string) $s['started_at'] <= $cutoff
                ));
            }
        }
        $targetId = $sessionId ?? ($sessions !== [] ? (int) $sessions[count($sessions) - 1]['id'] : 0);

        $n = count($sessions);
        $X = [];
        $y = [];
        $recent = [];
        foreach ($sessions as $s) {
            $row = [];
            foreach (self::FEATURES as $f) {
                $row[] = (float) Series::num($s[$f['key']] ?? 0);
            }
            $X[] = $row;
            $y[] = (float) Series::num($s['gmv'] ?? 0);
            $recent[] = $row;
        }

        $p = count(self::FEATURES);
        $degraded = false;
        $note = '';
        $r2 = 0.0;
        $trainMape = 0.0;
        $sigma = 0.0;
        $gamma = [];       // 标准化尺度系数：[截距, z1..zp]
        $invDiag = [];
        $sigma2 = 0.0;
        $meanY = $n > 0 ? Series::mean($y) : 0.0;
        $sdY = $n > 1 ? Series::sd($y) : 0.0;
        $meanX = array_fill(0, $p, 0.0);
        $sdX = array_fill(0, $p, 1.0);
        $pred = 0.0;

        if ($n === 0) {
            $degraded = true;
            $note = '该直播间无历史场次，返回空模型';
        } else {
            if ($n < self::MIN_SAMPLES) {
                $degraded = true;
                $note .= sprintf('样本仅 %d 场（< %d），系数不稳定，仅作参考；', $n, self::MIN_SAMPLES);
            }
            // 列标准化参数
            for ($j = 0; $j < $p; $j++) {
                $col = [];
                foreach ($X as $row) {
                    $col[] = $row[$j];
                }
                $meanX[$j] = Series::mean($col);
                $s = $n > 1 ? Series::sd($col) : 0.0;
                $sdX[$j] = $s > 1e-9 ? $s : 1.0;
            }
            $sdYUse = $sdY > 1e-9 ? $sdY : 1.0;

            // 转标准化设计矩阵 [1, z...]
            $Z = [];
            foreach ($X as $row) {
                $z = [1.0];
                for ($j = 0; $j < $p; $j++) {
                    $z[] = ((float) $row[$j] - $meanX[$j]) / $sdX[$j];
                }
                $Z[] = $z;
            }
            $yStd = [];
            foreach ($y as $v) {
                $yStd[] = ($v - $meanY) / $sdYUse;
            }

            $k = $p + 1;
            $fit = null;
            foreach ([self::RIDGE, 1.0, 100.0] as $lambda) {
                $fit = self::normalEquations($Z, $yStd, $lambda, $k);
                if ($fit !== null) {
                    break;
                }
                if ($lambda === self::RIDGE) {
                    $note .= '正规方程病态，放大岭参数重试；';
                }
            }

            if ($fit === null) {
                $degraded = true;
                $note .= '矩阵不可逆，退化为均值模型；';
                $gamma = array_fill(0, $k, 0.0);
                $invDiag = array_fill(0, $k, 0.0);
            } else {
                $gamma = $fit['b'];
                $invDiag = $fit['inv_diag'];
                $sse = 0.0;
                $sst = 0.0;
                foreach ($Z as $i => $z) {
                    $predStd = 0.0;
                    for ($j = 0; $j < $k; $j++) {
                        $predStd += $gamma[$j] * $z[$j];
                    }
                    $e = $yStd[$i] - $predStd;
                    $sse += $e * $e;
                    $sst += $yStd[$i] * $yStd[$i];
                }
                $df = $n - $k;
                if ($df > 0) {
                    $sigma2 = $sse / $df;
                } else {
                    $sigma2 = 0.0;
                    $degraded = true;
                    $note .= sprintf('自由度不足（n=%d <= 参数 %d），标准误不可估计；', $n, $k);
                }
                $r2 = $sst > 1e-12 ? max(0.0, 1.0 - $sse / $sst) : 0.0;
                // 原始尺度残差标准差
                $sigma = sqrt(max(0.0, $sigma2)) * $sdYUse;

                // 训练集 MAPE（原始尺度重建预测值）
                $apes = [];
                foreach ($Z as $i => $z) {
                    $predOrig = $meanY + $sdYUse * self::dot($gamma, $z);
                    $apes[] = abs($predOrig - $y[$i]) / max(abs($y[$i]), 1.0);
                }
                $trainMape = Series::mean($apes) * 100.0;
            }

            // 预测下一场：最近 3 场自变量均值
            $take = array_slice($recent, -3);
            $avgRow = array_fill(0, $p, 0.0);
            foreach ($take as $row) {
                for ($j = 0; $j < $p; $j++) {
                    $avgRow[$j] += (float) $row[$j];
                }
            }
            $m = max(1, count($take));
            for ($j = 0; $j < $p; $j++) {
                $avgRow[$j] /= $m;
            }
            $z = [1.0];
            for ($j = 0; $j < $p; $j++) {
                $z[] = ($avgRow[$j] - $meanX[$j]) / $sdX[$j];
            }
            $pred = $meanY + ($sdY > 1e-9 ? $sdY : 1.0) * self::dot($gamma, $z);
        }

        if (!is_finite($pred) || $pred < 0) {
            $pred = 0.0;
        }
        $half = self::Z95 * (is_finite($sigma) ? max(0.0, $sigma) : 0.0);
        $sdYUseFinal = $sdY > 1e-9 ? $sdY : 1.0;

        // 组装系数（反标准化到原始尺度）
        $coef = [];
        $b0 = $meanY;
        foreach (self::FEATURES as $j => $f) {
            $bStd = $gamma[$j + 1] ?? 0.0;
            $b = $bStd * $sdYUseFinal / $sdX[$j];
            $b0 -= $b * $meanX[$j];
            $seStd = $sigma2 > 0 && isset($invDiag[$j + 1]) ? sqrt(max(0.0, $sigma2 * $invDiag[$j + 1])) : 0.0;
            $se = $seStd * $sdYUseFinal / $sdX[$j];
            $coef[] = [
                'name'     => $f['key'],
                'label'    => $f['label'],
                'beta'     => Series::r($b, 4),
                'std_err'  => Series::r($se, 4),
                't_value'  => Series::r($se > 1e-12 ? $b / $se : 0.0, 4),
                'std_beta' => Series::r($bStd, 4),
            ];
        }

        $result = [
            'target'      => 'gmv',
            'coefficients' => $coef,
            'intercept'   => Series::r($b0, 4),
            'r2'          => Series::r($r2, 4),
            'n'           => $n,
            'train_mape'  => Series::r($trainMape, 2),
            'sigma'       => Series::r($sigma, 2),
            'predict'     => [
                'value' => Series::r($pred, 2),
                'lower' => Series::r(max(0.0, $pred - $half), 2),
                'upper' => Series::r($pred + $half, 2),
            ],
            'degraded'    => $degraded,
            'note'        => trim($note, '；'),
        ];

        $runId = Series::runLog(
            'regression',
            $targetId,
            ['room_id' => $roomId, 'features' => array_column(self::FEATURES, 'key'), 'target' => 'gmv',
             'ridge' => self::RIDGE, 'n' => $n],
            $result,
            sprintf(
                'GMV 多元回归：n=%d，R²=%.4f，训练 MAPE %.2f%%，预测下一场 GMV %.2f（%.2f~%.2f）%s',
                $n,
                $result['r2'],
                $result['train_mape'],
                $result['predict']['value'],
                $result['predict']['lower'],
                $result['predict']['upper'],
                $degraded ? '，已降级' : ''
            ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        return array_merge(['run_id' => $runId], $result);
    }

    /**
     * 正规方程：β = (X'X + λI)^-1 X'y，返回系数与逆矩阵对角元（用于标准误）。
     * 矩阵不可逆返回 null。
     */
    private static function normalEquations(array $Z, array $y, float $lambda, int $k): ?array
    {
        $xtx = array_fill(0, $k, array_fill(0, $k, 0.0));
        $xty = array_fill(0, $k, 0.0);
        foreach ($Z as $i => $z) {
            for ($a = 0; $a < $k; $a++) {
                $xty[$a] += $z[$a] * $y[$i];
                for ($b = 0; $b < $k; $b++) {
                    $xtx[$a][$b] += $z[$a] * $z[$b];
                }
            }
        }
        for ($j = 1; $j < $k; $j++) { // 截距不惩罚
            $xtx[$j][$j] += $lambda;
        }
        $inv = Series::invert($xtx);
        if ($inv === null) {
            return null;
        }
        $b = Series::matVec($inv, $xty);
        foreach ($b as $v) {
            if (!is_finite($v)) {
                return null;
            }
        }
        $diag = [];
        for ($j = 0; $j < $k; $j++) {
            $diag[$j] = (float) $inv[$j][$j];
        }
        return ['b' => $b, 'inv_diag' => $diag];
    }

    private static function dot(array $a, array $b): float
    {
        $s = 0.0;
        foreach ($a as $i => $v) {
            if (isset($b[$i])) {
                $s += (float) $v * (float) $b[$i];
            }
        }
        return $s;
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Forecaster —— 下一场次关键指标预测（P1）
 *
 * 算法口径（默认预测下一场「平均在线人数」avg_online，可用 opts['metric'] 换成 peak_online / gmv / viewers_total）：
 *  1) 取该直播间历史场次（按开播时间升序），序列 y = 每场的指标值；
 *  2) AR(p) 自回归（p 默认 5）：y_t = c + Σ φ_i·y_{t-i} + ε，普通最小二乘；
 *     - 设计矩阵按列标准化后再解正规方程 (X'X + λI)β = X'y，λ = 0.01（岭正则，防共线/小样本奇异）；
 *     - 求解用自写高斯消元（Series::gaussSolve，部分主元），不依赖外部库；
 *     - 小样本自动降阶：p_used = min(p, max(1, n-3))，保证「样本数 > 参数数」，避免 6 参数拟合 3 行；
 *  3) 误差评估优先做 walk-forward（滚动重拟合，只用 t 之前的数据预测 t 点）；折数不足 2 时
 *     退化为「样本内残差」（此时评估偏乐观，返回字段 eval='insample' 明示）；
 *     MAPE 的分母取 max(|实际值|, 1)，避免 0 值把百分比炸成 INF；返回单位是**百分比**；
 *  4) baseline_mape = 朴素法（下一场 = 上一场观测值）在同一评估集上的 MAPE，用来证明模型是否真的比「抄上一场」更好；
 *  5) 预测区间：pred ± 1.96·σ（σ = 残差标准差，样本内/滚动残差并集），下限截断到 0。
 *
 * 降级（degraded=true）：
 *  - 历史场次 < 6 场（不足以支撑 AR(5) 的 6 个参数）→ 加权移动平均 WMA（近 3 场，权重 1:2:3）；
 *  - 正规方程奇异（常数序列等）→ 同样回退 WMA；
 *  - 无任何历史场次 → pred=0、区间 [0,0]、samples=0、degraded=true，结构依然合法。
 *
 * 落库：analysis_run(type='forecast') + forecast_result(target='next_session', horizon=1)。
 */
final class Forecaster
{
    private const P = 5;
    private const RIDGE = 0.01;
    private const MIN_SAMPLES = 6;   // 少于 6 场无法支撑 AR(5)
    private const Z95 = 1.959964;
    private const METRICS = ['peak_online', 'avg_online', 'gmv', 'viewers_total'];

    /** 契约方法 */
    public static function nextSession(int $roomId, ?int $sessionId = null, array $opts = []): array
    {
        $t0 = microtime(true);
        // 契约默认序列是 avg_online（见 INTERFACES.md §2 Forecaster 说明），其余指标仅作为可选覆盖
        $metric = (string) ($opts['metric'] ?? 'avg_online');
        if (!in_array($metric, self::METRICS, true)) {
            $metric = 'avg_online';
        }
        $p = max(1, min(10, (int) ($opts['p'] ?? self::P)));

        $sessions = Series::roomSessions($roomId);
        // 若指定了场次，只用「开播时间不晚于该场」的历史（避免用未来数据预测过去场面）
        $cutoff = null;
        if ($sessionId !== null && $sessionId > 0) {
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

        $y = [];
        $hist = [];
        foreach ($sessions as $s) {
            $v = Series::num($s[$metric] ?? 0);
            if (!is_finite($v)) {
                $v = 0.0;
            }
            $y[] = $v;
            $hist[] = [
                'session_id' => (int) $s['id'],
                'session_no' => (int) $s['session_no'],
                'started_at' => (string) $s['started_at'],
                'value'      => Series::r($v, 2),
            ];
        }
        $n = count($y);

        $model = 'ar5';
        $degraded = false;
        $evalMode = 'insample';
        $note = '';
        $pUsed = $p;
        $mae = 0.0;
        $rmse = 0.0;
        $mape = 0.0;
        $baselineMape = 0.0;
        $sigma = 0.0;
        $pred = 0.0;

        if ($n === 0) {
            $degraded = true;
            $model = 'none';
            $note = '无历史场次，无法预测';
        } elseif ($n < self::MIN_SAMPLES) {
            // 降级：加权移动平均
            $degraded = true;
            $model = 'wma';
            $note = sprintf('历史仅 %d 场（< %d），AR 降级为加权移动平均', $n, self::MIN_SAMPLES);
            [$pred, $mae, $rmse, $mape, $baselineMape, $sigma] = self::wmaForecast($y);
        } else {
            $pUsed = min($p, max(1, $n - 3));
            $m = self::fitAr($y, $pUsed);
            if ($m === null) {
                $degraded = true;
                $model = 'wma';
                $note = 'AR 正规方程奇异（序列近似常数或无变化），降级为加权移动平均';
                [$pred, $mae, $rmse, $mape, $baselineMape, $sigma] = self::wmaForecast($y);
            } else {
                $pred = self::predictAr($m, $y);
                // walk-forward 评估
                [$ae, $se, $ape, $apeBase, $folds] = self::walkForward($y, $pUsed);
                if ($folds >= 2) {
                    $evalMode = 'walk_forward';
                } else {
                    $evalMode = 'insample';
                    [$ae, $se, $ape, $apeBase] = self::inSampleEval($y, $m, $pUsed);
                }
                $cnt = max(1, count($ae));
                $mae = array_sum($ae) / $cnt;
                $ss = 0.0;
                foreach ($se as $e) {
                    $ss += $e;
                }
                $rmse = sqrt($ss / $cnt);
                $mape = array_sum($ape) / $cnt;
                $baselineMape = array_sum($apeBase) / $cnt;
                $sigma = $rmse;
                $note = $pUsed === $p
                    ? 'AR(5) 最小二乘（标准化 + 岭 λ=0.01）'
                    : sprintf('AR(5) 小样本降阶为 AR(%d)（n=%d）', $pUsed, $n);
            }
        }

        if (!is_finite($pred) || $pred < 0) {
            $pred = 0.0;
        }
        if (!is_finite($sigma) || $sigma < 0) {
            $sigma = 0.0;
        }
        // 安全钳制：小样本 + 单点极值时 AR 可能外推出离谱量级（例如 8 场里有一场 50 万在线），
        // 超过历史最大值 5 倍的预测没有业务意义，钳制到上限并在 note/clamped 里标注。
        $maxY = $y === [] ? 0.0 : (float) max($y);
        $clamped = false;
        if ($maxY > 0 && $pred > $maxY * 5.0) {
            $pred = $maxY * 5.0;
            $clamped = true;
            $note = ($note !== '' ? $note . '；' : '') . '预测值超出历史最大值 5 倍，已钳制';
        }
        $half = self::Z95 * $sigma;
        if ($clamped) {
            // 被钳制说明点估计已不可信，残差区间会窄得离谱（模型对平滑序列过于自信）；
            // 钳制路径上至少给 ±15% 的保守区间，避免下游把 10448~10468 当成确定性结论。
            $half = max($half, $pred * 0.15);
            $note = ($note !== '' ? $note . '；' : '')
                . '区间按钳制路径的 ±15% 保守下限给出（点估计已被钳制）';
        }
        $lower = max(0.0, $pred - $half);
        $upper = $pred + $half;

        $result = [
            'room_id'       => $roomId,
            'session_id'    => $targetId,
            'metric'        => $metric,
            'pred'          => Series::r($pred, 2),
            'lower'         => Series::r($lower, 2),
            'upper'         => Series::r($upper, 2),
            'mae'           => Series::r($mae, 2),
            'rmse'          => Series::r($rmse, 2),
            'mape'          => Series::r($mape, 2),
            'baseline_mape' => Series::r($baselineMape, 2),
            'samples'       => $n,
            'model'         => $model,
            'degraded'      => $degraded,
            'series'        => $hist,
        ];
        // 附加信息（不改变契约字段，只增不减）
        $result['p_used'] = $pUsed;
        $result['eval'] = $evalMode;
        $result['note'] = $note;
        $result['clamped'] = $clamped;
        $result['interval'] = ['level' => 0.95, 'half_width' => Series::r($half, 2)];

        $runId = Series::runLog(
            'forecast',
            $targetId,
            ['room_id' => $roomId, 'metric' => $metric, 'p' => $p, 'ridge' => self::RIDGE, 'samples' => $n],
            $result,
            sprintf(
                '预测下一场%s = %.2f（区间 %.2f~%.2f，%s，样本 %d，MAPE %.2f%%，基线 %.2f%%%s）',
                self::metricLabel($metric),
                $result['pred'],
                $result['lower'],
                $result['upper'],
                $model,
                $n,
                $result['mape'],
                $result['baseline_mape'],
                $degraded ? '，已降级' : ''
            ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        self::persist($roomId, $targetId, $runId, $result, $metric);
        return array_merge(['run_id' => $runId], $result);
    }

    // ------------------------------------------------------------ AR(5) 内核

    /**
     * 拟合 AR(p)：返回 ['b'=>系数,'mean'=>列均值,'sd'=>列标准差,'p'=>阶数]，奇异返回 null。
     */
    private static function fitAr(array $y, int $p): ?array
    {
        $n = count($y);
        if ($n < $p + 1 || $p < 1) {
            return null;
        }
        $rows = [];
        $targets = [];
        for ($t = $p; $t < $n; $t++) {
            $x = [1.0];
            for ($i = 1; $i <= $p; $i++) {
                $x[] = $y[$t - $i];
            }
            $rows[] = $x;
            $targets[] = $y[$t];
        }
        $k = $p + 1;

        // 列标准化（截距列不动）
        $mean = array_fill(0, $k, 0.0);
        $sd = array_fill(0, $k, 1.0);
        for ($j = 1; $j < $k; $j++) {
            $col = [];
            foreach ($rows as $r) {
                $col[] = $r[$j];
            }
            $mean[$j] = Series::mean($col);
            $s = Series::sd($col, false);
            $sd[$j] = $s > 1e-9 ? $s : 1.0; // 常数滞后列不缩放
        }
        $z = [];
        foreach ($rows as $r) {
            $row = [1.0];
            for ($j = 1; $j < $k; $j++) {
                $row[] = ($r[$j] - $mean[$j]) / $sd[$j];
            }
            $z[] = $row;
        }

        // 正规方程 + 岭正则（截距不加惩罚）
        $xtx = array_fill(0, $k, array_fill(0, $k, 0.0));
        $xty = array_fill(0, $k, 0.0);
        foreach ($z as $ti => $row) {
            for ($a = 0; $a < $k; $a++) {
                $xty[$a] += $row[$a] * $targets[$ti];
                for ($b = 0; $b < $k; $b++) {
                    $xtx[$a][$b] += $row[$a] * $row[$b];
                }
            }
        }
        for ($j = 1; $j < $k; $j++) {
            $xtx[$j][$j] += self::RIDGE;
        }
        $b = Series::gaussSolve($xtx, $xty);
        if ($b === null) {
            return null;
        }
        foreach ($b as $v) {
            if (!is_finite($v)) {
                return null;
            }
        }
        return ['b' => $b, 'mean' => $mean, 'sd' => $sd, 'p' => $p];
    }

    /** 用拟合模型外推一步（hist 为完整历史序列，取末尾 p 个值） */
    private static function predictAr(array $m, array $hist): float
    {
        $p = (int) $m['p'];
        $n = count($hist);
        if ($n < $p) {
            return 0.0;
        }
        $v = (float) $m['b'][0];
        for ($i = 1; $i <= $p; $i++) {
            $xv = (float) $hist[$n - $i];
            $zz = ($xv - (float) $m['mean'][$i]) / (float) $m['sd'][$i];
            $v += (float) $m['b'][$i] * $zz;
        }
        return is_finite($v) ? $v : 0.0;
    }

    /**
     * 滚动重拟合评估：t 处只用 y[0..t-1] 重拟合再预测 y[t]，保证不偷看未来。
     * @return array{0:array,1:array,2:array,3:array,4:int} [绝对误差, 平方误差, AR MAPE%, 基线 MAPE%, 折数]
     */
    private static function walkForward(array $y, int $p): array
    {
        $n = count($y);
        $ae = $se = $ape = $apeBase = [];
        for ($t = 2 * $p + 1; $t < $n; $t++) {
            $train = array_slice($y, 0, $t);
            if (count($train) < $p + 1) {
                continue;
            }
            $m = self::fitAr($train, $p);
            if ($m === null) {
                continue;
            }
            $pred = self::predictAr($m, $train);
            $base = $y[$t - 1];
            $act = $y[$t];
            $e = $act - $pred;
            $ae[] = abs($e);
            $se[] = $e * $e;
            $den = max(abs($act), 1.0);
            $ape[] = abs($e) / $den;
            $apeBase[] = abs($act - $base) / $den;
        }
        $cnt = count($ae);
        $pct = static function (array $xs): array {
            return array_map(static fn($v): float => $v * 100.0, $xs);
        };
        return [$ae, $se, $pct($ape), $pct($apeBase), $cnt];
    }

    /** 样本内评估（walk-forward 折数不足时的退化口径） */
    private static function inSampleEval(array $y, array $m, int $p): array
    {
        $n = count($y);
        $ae = $se = $ape = $apeBase = [];
        for ($t = $p; $t < $n; $t++) {
            $hist = array_slice($y, 0, $t);
            $pred = self::predictAr($m, $hist);
            $base = $y[$t - 1];
            $act = $y[$t];
            $e = $act - $pred;
            $ae[] = abs($e);
            $se[] = $e * $e;
            $den = max(abs($act), 1.0);
            $ape[] = abs($e) / $den * 100.0;
            $apeBase[] = abs($act - $base) / $den * 100.0;
        }
        return [$ae, $se, $ape, $apeBase];
    }

    /**
     * 加权移动平均降级：近 k=3 场按 1:2:3 加权；误差指标用「逐点 WMA 回测」。
     * @return array{0:float,1:float,2:float,3:float,4:float,5:float} pred,mae,rmse,mape,baseMape,sigma
     */
    private static function wmaForecast(array $y): array
    {
        $n = count($y);
        if ($n === 0) {
            return [0.0, 0.0, 0.0, 0.0, 0.0, 0.0];
        }
        $pred = self::wmaGuess($y);
        $ae = $se = $ape = $apeBase = [];
        for ($t = 1; $t < $n; $t++) {
            $prev = array_slice($y, 0, $t);
            $g = self::wmaGuess($prev);
            $act = $y[$t];
            $e = $act - $g;
            $ae[] = abs($e);
            $se[] = $e * $e;
            $den = max(abs($act), 1.0);
            $ape[] = abs($e) / $den * 100.0;
            $apeBase[] = abs($act - $y[$t - 1]) / $den * 100.0;
        }
        $cnt = max(1, count($ae));
        $mae = array_sum($ae) / $cnt;
        $ss = 0.0;
        foreach ($se as $e) {
            $ss += $e;
        }
        $rmse = sqrt($ss / $cnt);
        return [
            $pred,
            $mae,
            $rmse,
            array_sum($ape) / $cnt,
            array_sum($apeBase) / $cnt,
            $rmse,
        ];
    }

    /** 近 3 个观测值加权（越近权重越大） */
    private static function wmaGuess(array $y): float
    {
        $n = count($y);
        if ($n === 0) {
            return 0.0;
        }
        $k = min(3, $n);
        $sum = 0.0;
        $wsum = 0.0;
        for ($i = 0; $i < $k; $i++) {
            $v = $y[$n - $k + $i];
            $w = $i + 1;
            $sum += $v * $w;
            $wsum += $w;
        }
        return $wsum > 0 ? $sum / $wsum : 0.0;
    }

    private static function metricLabel(string $metric): string
    {
        $map = [
            'peak_online'   => '峰值在线',
            'avg_online'    => '平均在线',
            'gmv'           => 'GMV',
            'viewers_total' => '累计观看',
        ];
        return $map[$metric] ?? $metric;
    }

    private static function persist(int $roomId, int $sessionId, int $runId, array $r, string $metric): void
    {
        try {
            Db::insert('forecast_result', [
                'session_id'   => $sessionId,
                'room_id'      => $roomId,
                'target'       => 'next_session',
                'horizon'      => 1,
                'pred_value'   => $r['pred'],
                'lower_bound'  => $r['lower'],
                'upper_bound'  => $r['upper'],
                'mae'          => $r['mae'],
                'rmse'         => $r['rmse'],
                'mape'         => $r['mape'],
                'baseline_mape' => $r['baseline_mape'],
                'model'        => $r['model'],
                'params'       => (string) json_encode(
                    ['metric' => $metric, 'p_used' => $r['p_used'], 'eval' => $r['eval'], 'samples' => $r['samples']],
                    JSON_UNESCAPED_UNICODE
                ),
                'run_id'       => $runId,
            ]);
        } catch (\Throwable $e) {
            // 落库失败不影响预测结果返回
        }
    }
}

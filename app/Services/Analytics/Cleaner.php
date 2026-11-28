<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Cleaner —— 分钟级序列清洗（质量评分 + 平滑），结果写 metric_processed
 *
 * 处理顺序（口径固定，不可调整顺序）：
 *  1) IQR(1.5 倍) 裁剪：以 q1-1.5*IQR / q3+1.5*IQR 为上下界，超界值截断到边界，
 *     下界不低于 0（人数不可能为负）；IQR=0 时不裁剪（整段平稳）。
 *  2) 缺失线性插值：缺失 = minute_idx 断档，或上游 is_filled=1 且值为 0 的占位行。
 *     - 中间缺失：按两侧最近有效点做**按分钟位置的线性插值**；
 *     - 头部缺失：用右侧最近有效值；尾部缺失：用左侧最近有效值（最近值，绝不整段复制首值）；
 *     - 全段无有效值：补 0。
 *  3) 5 点滑动平均（居中窗口、边缘截断）→ online_sm，用于后续异常/峰谷/预测，抑制单点噪声。
 *
 * quality 评分（满分 100，逐项扣分，写入代码注释即口径）：
 *  - 无分钟数据：0 分 / 警示；
 *  - 缺失率：-min(30, 缺失率*100*0.6)
 *  - 裁剪率：-min(20, 裁剪率*100*0.8)
 *  - 全 0（静默）占比：-min(15, 静默率*100*0.3)
 *  - 连续缺失最长段 >10 分钟 -10，>5 分钟 -5
 *  - 有效分钟数 <10：-10
 *  level：>=85 优、>=70 良、>=55 一般、其余 警示。
 *
 * 边界：空数据 / 单条 / 全 0 / 含极大值 / sessionId 非法 → 一律返回结构合法的结果，不抛异常。
 */
final class Cleaner
{
    /** 单场最长处理分钟数（防御异常数据） */
    private const MAX_MINUTES = 1440;

    public static function run(int $sessionId, array $opts = []): array
    {
        $t0 = microtime(true);
        $opts = array_merge(['iqr_k' => 1.5, 'window' => 5, 'clip' => true, 'fill' => true], $opts);
        $facts = Series::load($sessionId);
        $session = Series::session($sessionId);

        if ($facts === []) {
            $result = [
                'rows'    => 0,
                'filled'  => 0,
                'clipped' => 0,
                'quality' => [
                    'score' => 0.0,
                    'level' => '警示',
                    'flags' => [[
                        'code'   => 'no_data',
                        'label'  => '无分钟数据',
                        'detail' => '该场次没有 metric_fact 记录，无法清洗',
                        'count'  => 0,
                    ]],
                ],
                'series'  => [],
            ];
            $runId = Series::runLog('clean', $sessionId, $opts, $result, '无分钟级数据，返回空清洗结果', self::ms($t0));
            return array_merge(['run_id' => $runId], $result);
        }

        // ---------- 构造连续分钟网格（可容忍 minute_idx 不从 0 开始）
        $map = [];
        foreach ($facts as $f) {
            $map[(int) $f['minute_idx']] = $f;
        }
        $idxList = array_keys($map);
        sort($idxList);
        $start = (int) $idxList[0];
        $end = (int) $idxList[count($idxList) - 1];
        if ($end - $start + 1 > self::MAX_MINUTES) {
            $end = $start + self::MAX_MINUTES - 1;
        }
        $total = $end - $start + 1;

        $baseTs = (string) ($session['started_at'] ?? ($facts[0]['ts'] ?? ''));
        $firstFactTs = (string) ($facts[0]['ts'] ?? '');

        // ---------- 1) 提取原始值并标记缺失
        $raw = [];
        $isMissing = [];
        $tsList = [];
        for ($i = 0; $i < $total; $i++) {
            $idx = $start + $i;
            $f = $map[$idx] ?? null;
            if ($f === null) {
                $raw[$i] = null;
                $isMissing[$i] = true;
                $tsList[$i] = Series::tsAt($baseTs !== '' ? $baseTs : $firstFactTs, $idx);
                continue;
            }
            $v = (float) $f['online_viewers'];
            // 上游补位（is_filled=1 且为 0）视为缺失，重新插值
            if ((int) $f['is_filled'] === 1 && $v <= 0.0) {
                $raw[$i] = null;
                $isMissing[$i] = true;
            } else {
                $raw[$i] = $v;
                $isMissing[$i] = false;
            }
            $tsList[$i] = (string) $f['ts'] !== '' ? (string) $f['ts'] : Series::tsAt($baseTs, $idx);
        }

        // ---------- 2) IQR 裁剪
        $present = [];
        foreach ($raw as $v) {
            if ($v !== null) {
                $present[] = $v;
            }
        }
        $q1 = Series::quantile($present, 0.25);
        $q3 = Series::quantile($present, 0.75);
        $iqr = $q3 - $q1;
        $useClip = !empty($opts['clip']) && count($present) >= 5 && $iqr > 1e-9;
        $lo = max(0.0, $q1 - (float) $opts['iqr_k'] * $iqr);
        $hi = $q3 + (float) $opts['iqr_k'] * $iqr;

        $clipped = 0;
        $isClipped = array_fill(0, $total, false);
        if ($useClip) {
            for ($i = 0; $i < $total; $i++) {
                if ($raw[$i] === null) {
                    continue;
                }
                if ($raw[$i] > $hi) {
                    $raw[$i] = $hi;
                    $isClipped[$i] = true;
                    $clipped++;
                } elseif ($raw[$i] < $lo) {
                    $raw[$i] = $lo;
                    $isClipped[$i] = true;
                    $clipped++;
                }
            }
        }

        // ---------- 2.5) 先统计连续缺失（插值后会清零，必须在插值前算）
        $gapMax = 0;
        $gapRun = 0;
        foreach ($isMissing as $m) {
            if ($m) {
                $gapRun++;
                $gapMax = max($gapMax, $gapRun);
            } else {
                $gapRun = 0;
            }
        }

        // ---------- 3) 缺失插值
        $filledIdx = [];
        $filled = 0;
        if (!empty($opts['fill']) && in_array(true, $isMissing, true)) {
            // 有效点位置
            $validPos = [];
            for ($i = 0; $i < $total; $i++) {
                if (!$isMissing[$i] && $raw[$i] !== null) {
                    $validPos[] = $i;
                }
            }
            for ($i = 0; $i < $total; $i++) {
                if (!$isMissing[$i]) {
                    continue;
                }
                if ($validPos === []) {
                    $raw[$i] = 0.0;               // 全段无有效值 → 补 0
                } else {
                    $left = null;
                    $right = null;
                    foreach ($validPos as $p) {
                        if ($p < $i) {
                            $left = $p;
                        } elseif ($p > $i) {
                            $right = $p;
                            break;
                        }
                    }
                    if ($left !== null && $right !== null) {
                        // 线性插值（按位置比例，不用首值复制）
                        $lv = (float) $raw[$left];
                        $rv = (float) $raw[$right];
                        $ratio = ($i - $left) / ($right - $left);
                        $raw[$i] = $lv + ($rv - $lv) * $ratio;
                    } elseif ($right !== null) {
                        $raw[$i] = (float) $raw[$right];      // 头部 → 最近有效值
                    } elseif ($left !== null) {
                        $raw[$i] = (float) $raw[$left];       // 尾部 → 最近有效值
                    } else {
                        $raw[$i] = 0.0;
                    }
                }
                $isMissing[$i] = false;
                $filledIdx[$i] = true;
                $filled++;
            }
        }

        // 仍未填的（fill=false 或没有缺失）统一转 float
        $values = [];
        for ($i = 0; $i < $total; $i++) {
            $values[$i] = $raw[$i] === null ? 0.0 : (float) $raw[$i];
        }

        // ---------- 4) 5 点滑动平均
        $sm = Series::sma($values, max(1, (int) $opts['window']), true);

        // ---------- 5) 质量评分
        $zeroCnt = 0;
        foreach ($values as $v) {
            if (abs($v) < 1e-9) {
                $zeroCnt++;
            }
        }
        $fillRatio = $total > 0 ? $filled / $total : 0.0;
        $clipRatio = $total > 0 ? $clipped / $total : 0.0;
        $zeroRatio = $total > 0 ? $zeroCnt / $total : 0.0;

        $deduct = min(30.0, $fillRatio * 100 * 0.6)
            + min(20.0, $clipRatio * 100 * 0.8)
            + min(15.0, $zeroRatio * 100 * 0.3);
        if ($gapMax > 10) {
            $deduct += 10;
        } elseif ($gapMax > 5) {
            $deduct += 5;
        }
        if ($total < 10) {
            $deduct += 10;
        }
        $score = Series::r(max(0.0, min(100.0, 100.0 - $deduct)), 2);
        $level = $score >= 85 ? '优' : ($score >= 70 ? '良' : ($score >= 55 ? '一般' : '警示'));

        $flags = [];
        if ($filled > 0) {
            $flags[] = [
                'code'   => 'filled',
                'label'  => '缺失已插值',
                'detail' => sprintf('缺失 %d 分钟，占 %s，已用两侧有效值线性插值（首尾用最近值）', $filled, self::pct($fillRatio)),
                'count'  => $filled,
            ];
        }
        if ($clipped > 0) {
            $flags[] = [
                'code'   => 'clipped',
                'label'  => '极值已裁剪',
                'detail' => sprintf('IQR 上界 %s / 下界 %s，裁剪 %d 个点', number_format($hi, 0), number_format($lo, 0), $clipped),
                'count'  => $clipped,
            ];
        }
        if ($zeroRatio >= 0.15) {
            $flags[] = [
                'code'   => 'silence',
                'label'  => '静默时段偏多',
                'detail' => sprintf('在线人数为 0 的分钟占 %s，可能存在掉线或静默段', self::pct($zeroRatio)),
                'count'  => $zeroCnt,
            ];
        }
        if ($gapMax > 5) {
            $flags[] = [
                'code'   => 'gap',
                'label'  => '连续缺失过长',
                'detail' => sprintf('最长连续缺失 %d 分钟，插值可信度下降', $gapMax),
                'count'  => $gapMax,
            ];
        }
        if ($total < 10) {
            $flags[] = [
                'code'   => 'short',
                'label'  => '数据过短',
                'detail' => sprintf('仅 %d 分钟有效数据，趋势类结论仅供参考', $total),
                'count'  => $total,
            ];
        }
        if ($flags === []) {
            $flags[] = ['code' => 'ok', 'label' => '质量良好', 'detail' => '无缺失、无极端值', 'count' => 0];
        }

        $quality = ['score' => $score, 'level' => $level, 'flags' => $flags];

        // ---------- 6) 写 metric_processed（幂等 upsert）
        $series = [];
        $rows = [];
        for ($i = 0; $i < $total; $i++) {
            $idx = $start + $i;
            $qflag = [];
            if (isset($filledIdx[$i])) {
                $qflag[] = 'filled';
            }
            if ($isClipped[$i]) {
                $qflag[] = 'clipped';
            }
            $qstr = $qflag === [] ? 'ok' : implode(',', $qflag);
            $series[] = [
                'minute_idx' => $idx,
                'ts'         => $tsList[$i],
                'online_raw' => (int) round($values[$i]),
                'online_sm'  => Series::r($sm[$i], 2),
                'is_filled'  => isset($filledIdx[$i]) ? 1 : 0,
                'is_clipped' => $isClipped[$i] ? 1 : 0,
            ];
            $rows[] = [
                $sessionId,
                $idx,
                $tsList[$i],
                (int) round($values[$i]),
                Series::r($sm[$i], 2),
                isset($filledIdx[$i]) ? 1 : 0,
                $isClipped[$i] ? 1 : 0,
                $qstr,
            ];
        }
        self::persist($rows);

        $result = [
            'rows'    => $total,
            'filled'  => $filled,
            'clipped' => $clipped,
            'quality' => $quality,
            'series'  => $series,
        ];
        $summary = sprintf(
            '清洗 %d 分钟：插值 %d、裁剪 %d，质量 %s（%s）',
            $total,
            $filled,
            $clipped,
            $score,
            $level
        );
        $runId = Series::runLog('clean', $sessionId, $opts, $result, $summary, self::ms($t0));

        return array_merge(['run_id' => $runId], $result);
    }

    /** 批量 upsert metric_processed（只覆盖清洗相关列，保留 Features 写的特征列） */
    private static function persist(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        try {
            Db::begin();
            foreach (array_chunk($rows, 200) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?)'));
                $sql = 'INSERT INTO metric_processed'
                    . ' (session_id, minute_idx, ts, online_raw, online_sm, is_filled, is_clipped, quality_flag)'
                    . ' VALUES ' . $place
                    . ' ON DUPLICATE KEY UPDATE ts = VALUES(ts), online_raw = VALUES(online_raw),'
                    . ' online_sm = VALUES(online_sm), is_filled = VALUES(is_filled),'
                    . ' is_clipped = VALUES(is_clipped), quality_flag = VALUES(quality_flag)';
                $params = [];
                foreach ($chunk as $r) {
                    foreach ($r as $v) {
                        $params[] = $v;
                    }
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
        }
    }

    private static function pct(float $ratio): string
    {
        return number_format($ratio * 100, 2, '.', '') . '%';
    }

    private static function ms(float $t0): int
    {
        return (int) round((microtime(true) - $t0) * 1000);
    }
}

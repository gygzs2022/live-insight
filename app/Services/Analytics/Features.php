<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Features —— 分钟级派生特征构建（写回 metric_processed）
 *
 * 口径（全部基于 Cleaner 产出的 online_sm 平滑序列）：
 *  - momentum(Δ)      = online_sm[t] - online_sm[t-1]，首点 0（无前值，不臆造）
 *  - accel(Δ²)        = momentum[t] - momentum[t-1]，首点 0
 *  - participation_index = 每分钟互动量 / 在线人数，互动量 = comments + likes + shares
 *  - engage_score     = min-max 归一化(每分钟互动/在线) × 100，跨场次内可比，区间 0~100
 *  - gmv_per_capita   = 每分钟 GMV / 在线人数（元/人）
 *  - lag1 / lag3      = online_sm 的 1 分钟 / 3 分钟滞后值，不足时补 0
 *  - ma5 / ma15       = online_sm 的尾部 5 点 / 15 点滑动均值（边缘截断）
 *  - hour_sin/hour_cos= 2π×小时(含分钟小数)/24 的正弦余弦，给模型表达「时段」周期特征
 *
 * 分母口径：在线人数 <=0 时一律用 1 作分母（避免除零，且人数为 0 时这些比率无业务含义）。
 *
 * 边界：无数据 → rows=0 的合法结构；单条 → 动量/加速度/滞后补 0；全 0 → 各比率 0。
 */
final class Features
{
    public const FEATURE_NAMES = ['online_sm', 'engage_score', 'gmv_per_capita', 'momentum'];

    /** 计算特征行；$persist=true 时写回 metric_processed 并记 analysis_run */
    public static function compute(int $sessionId, bool $persist = false): array
    {
        $signal = Series::signal($sessionId);
        $n = count($signal);
        if ($n === 0) {
            return ['rows' => [], 'count' => 0];
        }

        $procMap = [];
        foreach (Series::loadProcessed($sessionId) as $p) {
            $procMap[(int) $p['minute_idx']] = $p;
        }

        $online = [];
        $interact = [];
        $gmvArr = [];
        foreach ($signal as $r) {
            $online[] = (float) $r['online_sm'];
            $interact[] = (float) $r['comments'] + (float) $r['likes'] + (float) $r['shares'];
            $gmvArr[] = (float) $r['gmv'];
        }

        // 每分钟「互动/在线」原始比率 → 再做跨分钟 min-max 归一化
        $rawEng = [];
        foreach ($online as $i => $v) {
            $rawEng[$i] = Series::safeDiv($interact[$i], max(1.0, $v));
        }
        $engScore = Series::minmax($rawEng);

        $momentum = [];
        for ($i = 0; $i < $n; $i++) {
            $momentum[$i] = $i === 0 ? 0.0 : $online[$i] - $online[$i - 1];
        }
        $accel = [];
        for ($i = 0; $i < $n; $i++) {
            $accel[$i] = $i === 0 ? 0.0 : $momentum[$i] - $momentum[$i - 1];
        }

        $ma5 = Series::sma($online, 5, false);
        $ma15 = Series::sma($online, 15, false);

        $rows = [];
        foreach ($signal as $i => $r) {
            $hour = Series::hourFloat((string) $r['ts']);
            $rows[] = [
                'minute_idx'          => (int) $r['minute_idx'],
                'ts'                  => (string) $r['ts'],
                'online_raw'          => (int) round((float) $r['online_raw']),
                'online_sm'           => Series::r($online[$i], 2),
                'momentum'            => Series::r($momentum[$i], 4),
                'accel'               => Series::r($accel[$i], 4),
                'engage_score'        => Series::r($engScore[$i] * 100, 4),
                'participation_index' => Series::r($rawEng[$i], 6),
                'gmv_per_capita'      => Series::r(Series::safeDiv($gmvArr[$i], max(1.0, $online[$i])), 4),
                'lag1'                => Series::r($i >= 1 ? $online[$i - 1] : 0.0, 2),
                'lag3'                => Series::r($i >= 3 ? $online[$i - 3] : 0.0, 2),
                'ma5'                 => Series::r($ma5[$i], 2),
                'ma15'                => Series::r($ma15[$i], 2),
                'hour_sin'            => Series::r(sin(2 * M_PI * $hour / 24.0), 6),
                'hour_cos'            => Series::r(cos(2 * M_PI * $hour / 24.0), 6),
            ];
        }

        if ($persist) {
            self::persist($sessionId, $rows, $procMap);
        }
        return ['rows' => $rows, 'count' => $n];
    }

    /** 契约方法：构建并落库，返回 ['run_id','rows','count'] */
    public static function build(int $sessionId): array
    {
        $t0 = microtime(true);
        $computed = self::compute($sessionId, true);
        $rows = $computed['rows'];
        $result = ['rows' => count($rows), 'count' => $computed['count']];
        $summary = sprintf(
            '构建 %d 分钟派生特征（momentum/accel/engage/participation/gmv_per_capita/lag/ma/hour）',
            count($rows)
        );
        $runId = Series::runLog(
            'feature',
            $sessionId,
            ['features' => self::FEATURE_NAMES, 'window_sma' => [5, 15]],
            $result,
            $summary,
            (int) round((microtime(true) - $t0) * 1000)
        );
        return ['run_id' => $runId, 'rows' => count($rows), 'count' => $computed['count']];
    }

    private static function persist(int $sessionId, array $rows, array $procMap): void
    {
        if ($rows === []) {
            return;
        }
        $cols = 19;
        try {
            Db::begin();
            foreach (array_chunk($rows, 200) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), '(' . implode(',', array_fill(0, $cols, '?')) . ')'));
                $sql = 'INSERT INTO metric_processed (session_id, minute_idx, ts, online_raw, online_sm,'
                    . ' is_filled, is_clipped, quality_flag, momentum, accel, engage_score,'
                    . ' participation_index, gmv_per_capita, lag1, lag3, ma5, ma15, hour_sin, hour_cos)'
                    . ' VALUES ' . $place
                    . ' ON DUPLICATE KEY UPDATE ts = VALUES(ts), online_raw = VALUES(online_raw),'
                    . ' online_sm = VALUES(online_sm), momentum = VALUES(momentum), accel = VALUES(accel),'
                    . ' engage_score = VALUES(engage_score), participation_index = VALUES(participation_index),'
                    . ' gmv_per_capita = VALUES(gmv_per_capita), lag1 = VALUES(lag1), lag3 = VALUES(lag3),'
                    . ' ma5 = VALUES(ma5), ma15 = VALUES(ma15), hour_sin = VALUES(hour_sin),'
                    . ' hour_cos = VALUES(hour_cos)';
                $params = [];
                foreach ($chunk as $r) {
                    $flags = $procMap[$r['minute_idx']] ?? null;
                    $params[] = $sessionId;
                    $params[] = $r['minute_idx'];
                    $params[] = $r['ts'];
                    $params[] = $r['online_raw'];
                    $params[] = $r['online_sm'];
                    $params[] = $flags !== null ? (int) $flags['is_filled'] : 0;
                    $params[] = $flags !== null ? (int) $flags['is_clipped'] : 0;
                    $params[] = $flags !== null ? (string) $flags['quality_flag'] : 'ok';
                    $params[] = $r['momentum'];
                    $params[] = $r['accel'];
                    $params[] = $r['engage_score'];
                    $params[] = $r['participation_index'];
                    $params[] = $r['gmv_per_capita'];
                    $params[] = $r['lag1'];
                    $params[] = $r['lag3'];
                    $params[] = $r['ma5'];
                    $params[] = $r['ma15'];
                    $params[] = $r['hour_sin'];
                    $params[] = $r['hour_cos'];
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
        }
    }
}

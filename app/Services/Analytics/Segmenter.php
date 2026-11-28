<?php
declare(strict_types=1);

namespace App\Services\Analytics;

use App\Core\Db;

/**
 * Segmenter —— 场次内时段价值分层（P1，RFM 参考模型）
 *
 * 切分口径：按开播后分钟数每 10 分钟一个桶（不足 10 分钟的最后一段照常成桶），
 * 每桶统计：平均在线、平均每分钟 GMV、GMV 占比。
 *
 * 打标口径（把「时段」当成一个被评估的对象，借用 RFM 三维）：
 *  - R（时间近因）= 距开播时长 → 越靠后的时段观众已沉淀、越接近转化窗口；
 *  - F（互动频度）= 桶内 (评论+点赞+分享) / 平均在线；
 *  - M（成交贡献）= 桶内 GMV。
 *  三个维度各自做**秩百分位**归一（(rank-1)/(n-1)×10，区间 0~10）—— 用秩而不是 min-max，
 *  是因为单分钟爆点 GMV 会把 min-max 压扁，导致其余时段全部≈0，失去区分度；秩打分对极端值稳健。
 *  归一值再按契约的 **12/9/6 三档**落位：百分位 >=6.67 → 12（高）、>=3.33 → 9（中）、其余 6（低）。
 *  合成分 = 0.3R + 0.3F + 0.4M（取值 6~12）：>=10.5 → 高价值、>=8.5 → 中价值、其余低价值。
 *  桶数 n=1 时秩无意义，统一给中性 9（中档）。
 *
 * 边界：无数据 → segments=[]；单桶 → 中价值；全 0 GMV → share 全 0，标签由 R/F 决定。
 * 落库：analysis_run(type='segment') + segment_result。
 */
final class Segmenter
{
    public const BUCKET = 10;

    /** 契约方法 */
    public static function run(int $sessionId): array
    {
        $t0 = microtime(true);
        $rows = Series::signal($sessionId);
        $segments = [];
        if ($rows !== []) {
            $totalGmv = 0.0;
            foreach ($rows as $r) {
                $totalGmv += (float) $r['gmv'];
            }
            $buckets = [];
            foreach ($rows as $r) {
                $idx = (int) $r['minute_idx'];
                $b = intdiv($idx, self::BUCKET);
                if (!isset($buckets[$b])) {
                    $buckets[$b] = ['from' => $idx, 'to' => $idx, 'online' => [], 'gmv' => 0.0, 'inter' => 0.0];
                }
                $buckets[$b]['to'] = $idx;
                $buckets[$b]['online'][] = (float) $r['online_sm'];
                $buckets[$b]['gmv'] += (float) $r['gmv'];
                $buckets[$b]['inter'] += (float) $r['comments'] + (float) $r['likes'] + (float) $r['shares'];
            }
            ksort($buckets);
            $n = count($buckets);
            $R = $F = $M = [];
            foreach ($buckets as $b => $data) {
                $cnt = max(1, count($data['online']));
                $avgOnline = Series::mean($data['online']);
                $R[] = (float) $data['from'];
                $F[] = Series::safeDiv($data['inter'], max(1.0, $avgOnline));
                $M[] = $data['gmv'];
            }
            $rScore = self::rankScore($R);
            $fScore = self::rankScore($F);
            $mScore = self::rankScore($M);

            $i = 0;
            foreach ($buckets as $b => $data) {
                $cnt = max(1, count($data['online']));
                $avgOnline = Series::mean($data['online']);
                // 契约口径：各维度按 12/9/6 分高/中/低，再合成 3 档
                $rTier = self::tier($rScore[$i]);
                $fTier = self::tier($fScore[$i]);
                $mTier = self::tier($mScore[$i]);
                $comp = 0.3 * $rTier + 0.3 * $fTier + 0.4 * $mTier; // 6~12
                if ($comp >= 10.5) {
                    $label = '高价值·黄金时段';
                } elseif ($comp >= 8.5) {
                    $label = '中价值·平稳时段';
                } else {
                    $label = '低价值·低谷时段';
                }
                $segments[] = [
                    'bucket'     => sprintf('%02d-%02d', $b * self::BUCKET, $b * self::BUCKET + self::BUCKET - 1),
                    'segment_no' => $i + 1,
                    'minute_from' => (int) $data['from'],
                    'minute_to'  => (int) $data['to'],
                    'share'      => Series::r(Series::safeDiv($data['gmv'], $totalGmv), 4),
                    'avg_online' => Series::r($avgOnline, 2),
                    'avg_gmv'    => Series::r($data['gmv'] / $cnt, 2),
                    'label'      => $label,
                    'score'      => Series::r($comp, 2),
                    'tier'       => [
                        'R' => self::tierLabel($rTier),
                        'F' => self::tierLabel($fTier),
                        'M' => self::tierLabel($mTier),
                    ],
                    'rank'       => ['R' => Series::r($rScore[$i], 2), 'F' => Series::r($fScore[$i], 2), 'M' => Series::r($mScore[$i], 2)],
                ];
                $i++;
            }
        }

        $high = 0;
        foreach ($segments as $s) {
            if ($s['label'] === '高价值·黄金时段') {
                $high++;
            }
        }
        $result = ['segments' => $segments, 'buckets' => count($segments), 'high_value' => $high];

        $runId = Series::runLog(
            'segment',
            $sessionId,
            ['bucket_minutes' => self::BUCKET, 'method' => 'rank_rfm'],
            ['buckets' => count($segments), 'high_value' => $high, 'segments' => $segments],
            $segments === []
                ? '无分钟数据，时段分层为空'
                : sprintf(
                    '按 %d 分钟切分为 %d 段，高价值 %d 段，GMV 占比最高 %.2f%%',
                    self::BUCKET,
                    count($segments),
                    $high,
                    max(array_map(static fn($s) => (float) $s['share'], $segments)) * 100
                ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        self::persist($sessionId, $runId, $segments);
        return array_merge(['run_id' => $runId], $result);
    }

    /** 秩百分位打分：(rank-1)/(n-1)×10；并列取平均秩；n=1 给中性 5 */
    private static function rankScore(array $xs): array
    {
        $n = count($xs);
        if ($n === 0) {
            return [];
        }
        if ($n === 1) {
            return [5.0];
        }
        $sorted = $xs;
        sort($sorted);
        $out = [];
        foreach ($xs as $x) {
            // 平均秩（并列同名次取平均）
            $first = null;
            $last = null;
            foreach ($sorted as $k => $v) {
                if ($v === $x) {
                    if ($first === null) {
                        $first = $k;
                    }
                    $last = $k;
                }
            }
            if ($first === null) {
                $out[] = 5.0;
                continue;
            }
            $rank = ($first + $last) / 2.0; // 0-based
            $out[] = $rank / ($n - 1) * 10.0;
        }
        return $out;
    }

    /**
     * 百分位（0~10）→ 契约的 12/9/6 三档分：
     * 后 1/3（>=6.67）=12 高、中间 1/3（>=3.33）=9 中、前 1/3=6 低。
     * 每个桶内部统计（rankScore）已含 n=1 的中性处理，这里只做分档。
     */
    private static function tier(float $pct): float
    {
        if ($pct >= 6.67) {
            return 12.0;
        }
        if ($pct >= 3.33) {
            return 9.0;
        }
        return 6.0;
    }

    private static function tierLabel(float $tier): string
    {
        return $tier >= 12.0 ? '高' : ($tier >= 9.0 ? '中' : '低');
    }

    private static function persist(int $sessionId, int $runId, array $segments): void
    {
        if ($segments === []) {
            return;
        }
        try {
            Db::begin();
            foreach (array_chunk($segments, 100) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?)'));
                $sql = 'INSERT INTO segment_result (session_id, run_id, bucket, segment_no, minute_from,'
                    . ' minute_to, share, avg_online, avg_gmv, label) VALUES ' . $place;
                $params = [];
                foreach ($chunk as $s) {
                    $params[] = $sessionId;
                    $params[] = $runId;
                    $params[] = $s['bucket'];
                    $params[] = $s['segment_no'];
                    $params[] = $s['minute_from'];
                    $params[] = $s['minute_to'];
                    $params[] = $s['share'];
                    $params[] = $s['avg_online'];
                    $params[] = $s['avg_gmv'];
                    $params[] = $s['label'];
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
        }
    }
}

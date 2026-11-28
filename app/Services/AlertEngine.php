<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\Log;

/**
 * 告警引擎（MVP 规则 + 事件落库）
 * 规则语义：
 *  - op=drop_pct：窗口内在线人数从窗口峰值回落 >= threshold% 触发（掉人预警）
 *  - op=gt / lt：场次级指标（GMV/转化率/峰值/停留）超过 / 低于阈值触发
 *  - window_min：drop_pct 的观察窗口（分钟）
 * 每个 (规则, 场次, 触发分钟) 生成唯一 dedupe_key，重复评估不会重复告警。
 */
final class AlertEngine
{
    public const METRICS = [
        'online_viewers' => '在线人数',
        'gmv' => 'GMV',
        'conversion_rate' => '转化率',
        'peak_online' => '峰值在线',
        'avg_stay_sec' => '人均停留',
    ];

    public const OPS = [
        'drop_pct' => '窗口内回落 %',
        'gt' => '高于阈值',
        'lt' => '低于阈值',
    ];

    /** 对单场执行全部启用规则，返回新产生的告警数 */
    public static function evaluate(int $sessionId): int
    {
        if ($sessionId <= 0) {
            return 0;
        }
        $rules = Db::all('SELECT * FROM alert_rule WHERE enabled = 1');
        if (!$rules) {
            return 0;
        }
        $session = Db::one('SELECT s.*, r.platform, r.room_name FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE s.id = ?', [$sessionId]);
        if (!$session) {
            return 0;
        }
        $facts = Db::all('SELECT minute_idx, ts, online_viewers, gmv FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC', [$sessionId]);
        $byMinute = [];
        foreach ($facts as $f) {
            $byMinute[(int) $f['minute_idx']] = $f;
        }
        $created = 0;

        foreach ($rules as $rule) {
            $metric = (string) $rule['metric'];
            $op = (string) $rule['op'];
            $threshold = (float) $rule['threshold'];
            $window = max(1, (int) $rule['window_min']);

            if ($op === 'drop_pct') {
                if (!$byMinute) {
                    continue;
                }
                $maxIdx = max(array_keys($byMinute));
                for ($i = $window; $i <= $maxIdx; $i++) {
                    if (!isset($byMinute[$i])) {
                        continue;
                    }
                    $slice = [];
                    for ($j = $i - $window; $j <= $i; $j++) {
                        if (isset($byMinute[$j])) {
                            $slice[] = (float) $byMinute[$j]['online_viewers'];
                        }
                    }
                    if (!$slice) {
                        continue;
                    }
                    $peak = max($slice);
                    $cur = (float) $byMinute[$i]['online_viewers'];
                    if ($peak <= 0) {
                        continue;
                    }
                    $dropPct = ($peak - $cur) / $peak * 100.0;
                    if ($dropPct + 1e-9 < $threshold) {
                        continue;
                    }
                    $key = 'r' . $rule['id'] . ':s' . $sessionId . ':m' . $i;
                    $created += self::emit($rule, $sessionId, (int) ($session['room_id'] ?? 0), $metric, $cur, $key, sprintf(
                        '「%s」%s 在线人数较窗口峰值 %.0f 人回落 %.1f%%（当前 %.0f 人），阈值 %.0f%%',
                        (string) $rule['name'],
                        (string) $byMinute[$i]['ts'],
                        $peak,
                        $dropPct,
                        $cur,
                        $threshold
                    ));
                }
                continue;
            }

            // 场次级阈值
            $value = match ($metric) {
                'gmv' => (float) $session['gmv'],
                'conversion_rate' => (float) $session['conversion_rate'] * 100.0,
                'peak_online' => (float) $session['peak_online'],
                'avg_stay_sec' => (float) $session['avg_stay_sec'],
                default => (float) ($session['avg_online'] ?? 0),
            };
            $hit = $op === 'gt' ? ($value > $threshold) : ($value < $threshold);
            if (!$hit) {
                continue;
            }
            $key = 'r' . $rule['id'] . ':s' . $sessionId;
            $fmt = $metric === 'gmv' ? '¥' . number_format($value, 2) : ($metric === 'conversion_rate' ? number_format($value, 2) . '%' : (string) round($value));
            $created += self::emit($rule, $sessionId, (int) ($session['room_id'] ?? 0), $metric, $value, $key, sprintf(
                '「%s」触发：%s = %s（阈值 %s %s）',
                (string) $rule['name'],
                self::METRICS[$metric] ?? $metric,
                $fmt,
                $op === 'gt' ? '>' : '<',
                (string) $threshold
            ));
        }

        if ($created > 0) {
            Log::info('alert engine emitted', ['session' => $sessionId, 'count' => $created]);
        }
        return $created;
    }

    /** 写入告警事件（dedupe_key 唯一索引保证幂等） */
    private static function emit(array $rule, int $sessionId, int $roomId, string $metric, float $value, string $key, string $message): int
    {
        try {
            $stmt = Db::query(
                'INSERT IGNORE INTO alert_event (rule_id, session_id, metric, value, level, message, dedupe_key, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, "open")',
                [(int) $rule['id'], $sessionId, $metric, $value, (string) $rule['level'], mb_substr($message, 0, 250), $key]
            );
            return $stmt->rowCount() > 0 ? 1 : 0;
        } catch (\Throwable $e) {
            Log::warn('alert emit failed: ' . $e->getMessage());
            return 0;
        }
    }

    /** 为最近 N 场补算（初始化/规则变更后使用） */
    public static function backfill(int $limit = 20): int
    {
        $ids = Db::all('SELECT id FROM live_session ORDER BY started_at DESC LIMIT ' . max(1, $limit));
        $total = 0;
        foreach ($ids as $row) {
            $total += self::evaluate((int) $row['id']);
        }
        return $total;
    }
}

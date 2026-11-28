<?php
declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Summary —— 单场次研判摘要（给「AI 解读」准备上下文，**纯只读、绝不写库**）
 *
 * 组合口径：
 *  - session：场次基础信息 + 直播间/平台/主播（来自 Series::session 的 join 结果）；
 *  - series：供前端画图的分钟序列，按等距步长降采样到 ≤180 点（原始分钟数据量可能上千条，
 *    直接全量塞给图表/提示词都很浪费；降采样保留首尾与形状，minute_idx 仍是真实分钟号）；
 *  - compare.prev：同直播间「上一场」的聚合指标与环比（gmv/峰值在线/下单数），首场时 has_prev=false；
 *  - alerts：复用 Anomaly::compute 的滚动 z 异常（不落库）转成告警条目，含 level/label/detail；
 *  - peaks：复用 PeakFinder::compute（不落库），只取前 5 个峰；
 *  - ai_ready=true 表示结构已可直接投喂大模型；ai_context 给出压缩后的事实清单与一句话摘要。
 *
 * 为什么只读：Summary 会被控制器在列表/详情页高频调用，任何写库都会污染 analysis_run 与
 * anomaly_event（导致「打开页面就跑出新的分析记录」），因此本类只调用各算法的 compute 纯函数。
 *
 * 边界：sessionId 不存在/无分钟数据 → 返回结构齐全的空摘要（series=[]、alerts=[]、peaks=[]），
 * ai_ready 仍为 true，绝不抛异常。
 */
final class Summary
{
    private const MAX_POINTS = 180;
    private const MAX_ALERTS = 20;
    private const MAX_PEAKS = 5;

    /** 契约方法：不写库 */
    public static function metrics(int $sessionId): array
    {
        $sess = Series::session($sessionId);
        $rows = Series::signal($sessionId);
        $feat = Features::compute($sessionId, false)['rows'];

        $session = [];
        if ($sess !== null) {
            $session = [
                'id'              => (int) $sess['id'],
                'room_id'         => (int) $sess['room_id'],
                'session_no'      => (int) Series::num($sess['session_no'] ?? 0),
                'title'           => (string) ($sess['title'] ?? ''),
                'started_at'      => (string) ($sess['started_at'] ?? ''),
                'ended_at'        => (string) ($sess['ended_at'] ?? ''),
                'duration_sec'    => (int) Series::num($sess['duration_sec'] ?? 0),
                'platform'        => (string) ($sess['platform'] ?? ''),
                'room_name'       => (string) ($sess['room_name'] ?? ''),
                'anchor_name'     => (string) ($sess['anchor_name'] ?? ''),
                'category'        => (string) ($sess['category'] ?? ''),
                'viewers_total'   => (int) Series::num($sess['viewers_total'] ?? 0),
                'uv'              => (int) Series::num($sess['uv'] ?? 0),
                'peak_online'     => (int) Series::num($sess['peak_online'] ?? 0),
                'avg_online'      => (int) Series::num($sess['avg_online'] ?? 0),
                'avg_stay_sec'    => (int) Series::num($sess['avg_stay_sec'] ?? 0),
                'new_followers'   => (int) Series::num($sess['new_followers'] ?? 0),
                'likes'           => (int) Series::num($sess['likes'] ?? 0),
                'comments'        => (int) Series::num($sess['comments'] ?? 0),
                'shares'          => (int) Series::num($sess['shares'] ?? 0),
                'order_count'     => (int) Series::num($sess['order_count'] ?? 0),
                'gmv'             => Series::r(Series::num($sess['gmv'] ?? 0), 2),
                'click_count'     => (int) Series::num($sess['click_count'] ?? 0),
                'conversion_rate' => Series::r(Series::num($sess['conversion_rate'] ?? 0), 4),
                'click_rate'      => Series::r(Series::num($sess['click_rate'] ?? 0), 4),
                'quality_score'   => Series::r(Series::num($sess['quality_score'] ?? 0), 2),
                'status'          => (string) ($sess['status'] ?? ''),
            ];
        }

        // 图表序列（等距降采样）
        $series = self::downsample($rows);

        // 环比
        $compare = ['prev' => [], 'has_prev' => false, 'delta' => []];
        if ($sess !== null) {
            $all = Series::roomSessions((int) $sess['room_id']);
            $prev = null;
            foreach ($all as $s) {
                if ((string) $s['started_at'] < (string) $sess['started_at']) {
                    $prev = $s;
                }
            }
            if ($prev !== null) {
                $compare['has_prev'] = true;
                $compare['prev'] = [
                    'id'          => (int) $prev['id'],
                    'title'       => (string) $prev['title'],
                    'started_at'  => (string) $prev['started_at'],
                    'peak_online' => (int) $prev['peak_online'],
                    'avg_online'  => (int) $prev['avg_online'],
                    'gmv'         => Series::r((float) $prev['gmv'], 2),
                    'order_count' => (int) $prev['order_count'],
                    'click_rate'  => Series::r((float) $prev['click_rate'], 4),
                ];
                $compare['delta'] = [
                    'peak_online' => self::delta((float) $prev['peak_online'], (float) Series::num($sess['peak_online'] ?? 0)),
                    'avg_online'  => self::delta((float) $prev['avg_online'], (float) Series::num($sess['avg_online'] ?? 0)),
                    'gmv'         => self::delta((float) $prev['gmv'], (float) Series::num($sess['gmv'] ?? 0)),
                    'order_count' => self::delta((float) $prev['order_count'], (float) Series::num($sess['order_count'] ?? 0)),
                ];
            }
        }

        // 告警（滚动 z 异常，只读）
        $alerts = [];
        if ($rows !== []) {
            $anom = Anomaly::compute($sessionId);
            foreach (array_slice($anom['events'], 0, self::MAX_ALERTS) as $e) {
                $isUp = $e['direction'] === 'up';
                $alerts[] = [
                    'code'       => 'anomaly_' . $e['metric'],
                    'level'      => $e['level'],
                    'label'      => ($isUp ? '突增' : '骤降') . ($e['metric'] === 'gmv' ? '成交额' : '在线人数'),
                    'detail'     => sprintf(
                        '第 %d 分钟 %s%s至 %.2f（基线 %.2f，z=%.2f）',
                        $e['minute_idx'],
                        $e['metric'] === 'gmv' ? '分钟 GMV' : '在线人数',
                        $isUp ? '升' : '降',
                        $e['value'],
                        $e['baseline'],
                        $e['z_score']
                    ),
                    'minute_idx' => $e['minute_idx'],
                    'ts'         => $e['ts'],
                    'metric'     => $e['metric'],
                    'z_score'    => $e['z_score'],
                    'direction'  => $e['direction'],
                ];
            }
        }

        // 峰（只读）
        $peaks = [];
        if (count($rows) >= 3) {
            $pk = PeakFinder::compute($sessionId);
            foreach (array_slice($pk['peaks'], 0, self::MAX_PEAKS) as $p) {
                $peaks[] = [
                    'minute_idx' => $p['minute_idx'],
                    'ts'         => $p['ts'],
                    'value'      => $p['value'],
                    'prominence' => $p['prominence'],
                    'width'      => $p['width'],
                ];
            }
        }

        $ai = null;
        if ($session !== []) {
            $online = [];
            $gmv = [];
            foreach ($rows as $r) {
                $online[] = (float) $r['online_sm'];
                $gmv[] = (float) $r['gmv'];
            }
            $ai = [
                'headline' => sprintf(
                    '%s 场《%s》直播 %d 分钟：峰值在线 %d、平均在线 %d、GMV %.2f 元、下单 %d 单%s',
                    $session['anchor_name'] !== '' ? $session['anchor_name'] : '主播',
                    $session['title'] !== '' ? $session['title'] : '未命名场次',
                    (int) ($session['duration_sec'] / 60),
                    $session['peak_online'],
                    $session['avg_online'],
                    $session['gmv'],
                    $session['order_count'],
                    $compare['has_prev'] && isset($compare['delta']['gmv'])
                        ? sprintf('，GMV 环比 %+.2f%%', (float) $compare['delta']['gmv']['pct'] * 100)
                        : ''
                ),
                'facts' => [
                    '分钟样本数'   => count($rows),
                    '在线均值'     => Series::r(Series::mean($online), 2),
                    '在线中位数'   => Series::r(Series::median($online), 2),
                    'GMV 分钟均值' => Series::r(Series::mean($gmv), 2),
                    'GMV 分钟峰值' => Series::r($gmv === [] ? 0 : max($gmv), 2),
                    '异常事件数'   => count($alerts),
                    '识别峰数'     => count($peaks),
                    '特征行数'     => count($feat),
                ],
            ];
        }

        return [
            'session' => $session,
            'series'  => $series,
            'compare' => $compare,
            'alerts'  => $alerts,
            'peaks'   => $peaks,
            'ai_ready' => true,
            'ai_context' => $ai,
        ];
    }

    /** 等距降采样到 ≤MAX_POINTS，保留首尾。单点数据原样返回。 */
    private static function downsample(array $rows): array
    {
        $n = count($rows);
        if ($n === 0) {
            return [];
        }
        $step = $n <= self::MAX_POINTS ? 1 : (int) ceil($n / self::MAX_POINTS);
        $out = [];
        for ($i = 0; $i < $n; $i += $step) {
            $r = $rows[$i];
            $out[] = [
                'minute_idx' => (int) $r['minute_idx'],
                'ts'         => (string) $r['ts'],
                'online'     => Series::r($r['online_sm'], 2),
                'gmv'        => Series::r($r['gmv'], 2),
                'clicks'     => (int) round($r['product_clicks']),
                'orders'     => (int) round($r['orders']),
                'comments'   => (int) round($r['comments']),
            ];
        }
        $last = $rows[$n - 1];
        if ($out !== [] && (int) end($out)['minute_idx'] !== (int) $last['minute_idx']) {
            $out[] = [
                'minute_idx' => (int) $last['minute_idx'],
                'ts'         => (string) $last['ts'],
                'online'     => Series::r($last['online_sm'], 2),
                'gmv'        => Series::r($last['gmv'], 2),
                'clicks'     => (int) round($last['product_clicks']),
                'orders'     => (int) round($last['orders']),
                'comments'   => (int) round($last['comments']),
            ];
        }
        return $out;
    }

    /** 环比：返回绝对值与百分比（基数为 0 时百分比记 0，避免 INF） */
    private static function delta(float $prev, float $cur): array
    {
        $diff = $cur - $prev;
        $pct = abs($prev) > 1e-12 ? $diff / abs($prev) : 0.0;
        return [
            'prev'  => Series::r($prev, 2),
            'cur'   => Series::r($cur, 2),
            'diff'  => Series::r($diff, 2),
            'pct'   => Series::r($pct, 4),
        ];
    }
}

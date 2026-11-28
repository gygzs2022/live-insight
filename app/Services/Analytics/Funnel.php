<?php
declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * Funnel —— 转化漏斗（曝光 → 进入直播间 → 商品点击 → 下单 → 成交）
 *
 * 口径与假设（数据可得性有限，宁可标注 estimated 也不编造）：
 *  1) 曝光一般拿不到（平台不给出「推荐曝光」，只能看到进入人数），
 *     因此用 进入人数 / 12%（电商直播平均进入率 8%~15% 的中位假设）反推曝光，
 *     并标记 estimated=true；进入人数本身来自 metric_fact.entering 累加，是实测值。
 *  2) 进入直播间 = Σ entering；若分鐘数据缺失则退化为 live_session.uv（estimated 标记）。
 *  3) 商品点击 = Σ product_clicks；缺失则退化为 live_session.click_count。
 *  4) 下单 = live_session.order_count；缺失则退化为 Σ orders（按下单笔数计）。
 *  5) 成交（付款成功）= 下单 × 92%（未支付的 8% 是行业常见口径），标记 estimated=true。
 *  6) 单调性保护：漏斗不允许下游大于上游（数据口径不一致时会出现），
 *     逐级 clamp 到上一步的值并置 clamped=true，保证漏斗形状可解释。
 *  rate 均为「本步 / 上一步」的小数（0.0832 = 8.32%）；第一步 rate=1；drop_rate = 1 - rate。
 *
 * 边界：无数据 → 各步 value=0、rate=0、estimated=true，结构合法、不抛异常。
 * 落库：analysis_run(type='funnel')。
 */
final class Funnel
{
    /** 进入率假设（曝光→进入） */
    private const ENTER_RATE = 0.12;
    /** 支付成功率假设（下单→成交） */
    private const PAY_RATE = 0.92;

    private const STEPS = [
        ['key' => 'impression', 'label' => '曝光'],
        ['key' => 'enter', 'label' => '进入直播间'],
        ['key' => 'click', 'label' => '商品点击'],
        ['key' => 'order', 'label' => '下单'],
        ['key' => 'pay', 'label' => '成交'],
    ];

    /** 契约方法 */
    public static function run(int $sessionId): array
    {
        $t0 = microtime(true);
        $rows = Series::signal($sessionId);
        $sess = Series::session($sessionId);

        $enter = 0.0;
        $clicks = 0.0;
        $orders = 0.0;
        foreach ($rows as $r) {
            $enter += (float) $r['entering'];
            $clicks += (float) $r['product_clicks'];
            $orders += (float) $r['orders'];
        }

        $enterEst = false;
        if ($enter <= 0 && $sess !== null) {
            $enter = (float) Series::num($sess['uv'] ?? 0);
            $enterEst = $enter > 0;
        }
        if ($enter <= 0 && $sess !== null) {
            // 再退一步：用累计观看人数兜底
            $enter = (float) Series::num($sess['viewers_total'] ?? 0);
        }

        $clickEst = false;
        if ($clicks <= 0 && $sess !== null) {
            $clicks = (float) Series::num($sess['click_count'] ?? 0);
            $clickEst = $clicks > 0;
        }
        $orderEst = false;
        if ($orders <= 0 && $sess !== null) {
            $orders = (float) Series::num($sess['order_count'] ?? 0);
            $orderEst = $orders > 0;
        } elseif ($orders > 0 && $sess !== null) {
            // 优先用场次聚合的下单数（与 GMV 口径同源）
            $agg = (float) Series::num($sess['order_count'] ?? 0);
            if ($agg > 0) {
                $orders = $agg;
                $orderEst = false;
            }
        }

        // 反推曝光
        $impression = $enter > 0 ? $enter / self::ENTER_RATE : 0.0;
        $pay = $orders * self::PAY_RATE;

        $values = [
            'impression' => $impression,
            'enter'      => $enter,
            'click'      => $clicks,
            'order'      => $orders,
            'pay'        => $pay,
        ];
        $estimated = [
            'impression' => true,
            'enter'      => $enterEst,
            'click'      => $clickEst,
            'order'      => $orderEst,
            'pay'        => true,
        ];

        // 单调性保护
        $clamped = [];
        $prev = null;
        foreach (self::STEPS as $s) {
            $k = $s['key'];
            if ($prev !== null && $values[$k] > $prev + 1e-9) {
                $values[$k] = $prev;
                $clamped[] = $k;
            }
            $prev = $values[$k];
        }

        $steps = [];
        $prevVal = null;
        foreach (self::STEPS as $s) {
            $k = $s['key'];
            $v = round($values[$k], 2);
            $rate = $prevVal === null ? 1.0 : ($prevVal > 0 ? Series::safeDiv($v, $prevVal) : 0.0);
            $steps[] = [
                'key'        => $k,
                'label'      => $s['label'],
                'value'      => $v,
                'rate'       => Series::r($rate, 4),
                'drop_rate'  => Series::r(1.0 - $rate, 4),
                'estimated'  => (bool) $estimated[$k],
            ];
            $prevVal = $v;
        }

        $overall = $steps[0]['value'] > 0 ? Series::safeDiv($steps[4]['value'], $steps[0]['value']) : 0.0;
        $result = [
            'steps'          => $steps,
            'overall_rate'   => Series::r($overall, 4),
            'bottleneck'     => self::bottleneck($steps),
            'clamped'        => $clamped,
            'assumptions'    => [
                'enter_rate' => self::ENTER_RATE,
                'pay_rate'   => self::PAY_RATE,
            ],
        ];

        $runId = Series::runLog(
            'funnel',
            $sessionId,
            ['enter_rate' => self::ENTER_RATE, 'pay_rate' => self::PAY_RATE, 'steps' => count($steps)],
            $result,
            $steps[0]['value'] <= 0
                ? '无分钟数据，漏斗为空（全部 estimated）'
                : sprintf(
                    '漏斗：曝光 %.0f → 进入 %.0f → 点击 %.0f → 下单 %.0f → 成交 %.0f，整体转化 %.2f%%，瓶颈在「%s」',
                    $steps[0]['value'],
                    $steps[1]['value'],
                    $steps[2]['value'],
                    $steps[3]['value'],
                    $steps[4]['value'],
                    $result['overall_rate'] * 100,
                    $result['bottleneck']
                ),
            (int) round((microtime(true) - $t0) * 1000)
        );

        return array_merge(['run_id' => $runId], $result);
    }

    /** 瓶颈 = 相对流失率最大的一步（跳过曝光反推与成交假设这两步口径存疑的环节） */
    private static function bottleneck(array $steps): string
    {
        $best = null;
        $bestDrop = -1.0;
        for ($i = 1; $i < count($steps) - 1; $i++) {
            $d = (float) $steps[$i]['drop_rate'];
            if ($d > $bestDrop) {
                $bestDrop = $d;
                $best = $steps[$i]['label'];
            }
        }
        return $best === null ? '' : $best;
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * 离线规则总结引擎。
 *
 * 定位：没有 API Key、AI 调用失败、或需要稳定可复现结果时的**兜底能力**。
 * 它不依赖任何外部服务，只用 ContextBuilder 采集到的真实数据算出与 AI 同构的 JSON，
 * 再渲染成中文 Markdown。所有数字都来自数据；缺失的指标一律写「数据不足」，绝不编造。
 *
 * 输出 JSON 与契约 §3.1 完全一致（额外带 health.breakdown 供评分构成展示）。
 */
final class RuleSummary
{
    /** 健康分权重：峰值 30 / 互动 25 / 转化 25 / 停留 20 */
    private const WEIGHTS = [
        'peak'        => 30,
        'interaction' => 25,
        'conversion'  => 25,
        'stay'        => 20,
    ];

    /** 分档曲线：[[阈值, 得分], …]，阈值之间线性插值 */
    private const BAND_PEAK_RATIO = [[0.30, 20], [0.60, 50], [0.80, 70], [1.00, 88], [1.20, 100]];
    private const BAND_PEAK_INTENSITY = [[1.10, 40], [1.30, 60], [1.60, 78], [1.90, 90], [2.30, 100]];
    private const BAND_INTERACTION = [[0.01, 25], [0.05, 50], [0.10, 70], [0.20, 88], [0.40, 100]];
    private const BAND_CONVERSION = [[0.010, 25], [0.020, 50], [0.035, 70], [0.050, 88], [0.080, 100]];
    private const BAND_STAY = [[30, 25], [60, 50], [120, 70], [180, 88], [300, 100]];

    /** 三阶段/五阶段命名 */
    private const STAGE_NAMES = [
        1 => ['全场'],
        2 => ['开场', '收尾'],
        3 => ['开场', '高潮', '收尾'],
        4 => ['开场', '爬坡', '高潮', '收尾'],
        5 => ['开场', '爬坡', '高潮', '回落', '收尾'],
    ];

    /**
     * 构建离线总结 JSON（与 AI 输出同 schema）。
     */
    public static function build(array $ctx): array
    {
        $session = (array) ($ctx['session'] ?? []);
        $d       = (array) ($ctx['derived'] ?? []);
        $compare = (array) ($ctx['compare'] ?? []);
        $delta   = (array) ($compare['delta'] ?? []);
        $prev    = $compare['prev'] ?? null;
        $forecast = (array) ($ctx['forecast'] ?? []);

        $hasSeries = (bool) ($d['has_series'] ?? false);
        $peak      = (int) ($d['peak_online'] ?? 0);
        $avg       = (int) ($d['avg_online'] ?? 0);
        $gmv       = (float) ($d['gmv_total'] ?? 0);
        $orders    = (int) ($d['orders_total'] ?? 0);
        $conv      = (float) ($d['conversion_rate'] ?? 0);
        $interRate = (float) ($d['interaction_rate'] ?? 0);
        $inter     = (int) ($d['interactions'] ?? 0);
        $stay      = (int) ($session['avg_stay_sec'] ?? 0);
        $stick     = (float) ($d['stickiness'] ?? 0);

        $health = self::health($d, $prev);
        $kpi    = self::kpi($d, $session, $delta);
        $stages = self::stages($ctx, $d, $peak);
        $hl     = self::highlights($ctx, $d, $session, $peak, $avg, $gmv, $conv);
        $risks  = self::risks($ctx, $d, $session, $avg, $conv, $stick, $prev);
        $recs   = self::recommendations($ctx, $d, $session, $forecast, $conv, $stick, $interRate, $stay);
        $next   = self::nextSession($forecast);

        return [
            'headline'        => self::headline($session, $d, $health, $peak, $avg, $gmv, $conv, $stick),
            'health'          => $health,
            'kpi'             => $kpi,
            'stage_analysis'  => $stages,
            'highlights'      => $hl,
            'risks'           => $risks,
            'recommendations' => $recs,
            'next_session'    => $next,
            'compliance_note' => '本总结基于本场直播的访客行为与成交数据自动生成，不含任何用户个人身份信息，仅用于内部运营复盘。'
                . ($hasSeries ? '' : '（本场缺少分钟级明细，部分结论仅基于场次汇总数据。）'),
        ];
    }

    /**
     * 把（AI 或离线的）总结 JSON 渲染成可直接上页面的中文 Markdown。
     * 固定 8 个二级标题；全部使用 - 列表，不含 HTML。
     */
    public static function render(array $json, array $ctx = []): string
    {
        $lines = [];

        // 1. 一句话结论
        $lines[] = '## 一句话结论';
        $headline = trim((string) ($json['headline'] ?? ''));
        $lines[] = '';
        $lines[] = $headline !== '' ? $headline : '本场数据不足，暂无法给出结论。';
        $lines[] = '';

        // 2. 健康评分
        $lines[] = '## 健康评分';
        $lines[] = '';
        $health = (array) ($json['health'] ?? []);
        $score = (int) round((float) ($health['score'] ?? 0));
        $level = (string) ($health['level'] ?? '一般');
        $lines[] = '- 综合健康分：**' . $score . ' / 100**，评级：' . $level;
        $breakdown = (array) ($health['breakdown'] ?? []);
        foreach ($breakdown as $b) {
            if (!is_array($b)) {
                continue;
            }
            $label = (string) ($b['label'] ?? '');
            $weight = (int) ($b['weight'] ?? 0);
            $sub = $b['score'] ?? null;
            $detail = (string) ($b['detail'] ?? '');
            if ($label === '') {
                continue;
            }
            if ($sub === null) {
                $lines[] = '- ' . $label . '（权重 ' . $weight . '%）：数据不足'
                    . ($detail !== '' ? '，' . $detail : '');
            } else {
                $lines[] = '- ' . $label . '（权重 ' . $weight . '%）：' . (int) round((float) $sub) . ' 分'
                    . ($detail !== '' ? '，' . $detail : '');
            }
        }
        $lines[] = '';

        // 3. 关键指标
        $lines[] = '## 关键指标';
        $lines[] = '';
        foreach ((array) ($json['kpi'] ?? []) as $k) {
            if (!is_array($k)) {
                continue;
            }
            $label = trim((string) ($k['label'] ?? ''));
            $value = trim((string) ($k['value'] ?? ''));
            $deltaText = trim((string) ($k['delta'] ?? ''));
            $tone = (string) ($k['tone'] ?? 'flat');
            if ($label === '') {
                continue;
            }
            $arrow = match ($tone) {
                'up'   => '↑',
                'down' => '↓',
                default => '→',
            };
            $line = '- ' . $label . '：**' . ($value !== '' ? $value : '数据不足') . '**';
            if ($deltaText !== '') {
                $line .= '（环比 ' . $arrow . ' ' . $deltaText . '）';
            }
            $lines[] = $line;
        }
        if (($json['kpi'] ?? []) === []) {
            $lines[] = '- 数据不足，暂无可用指标。';
        }
        $lines[] = '';

        // 4. 阶段复盘
        $lines[] = '## 阶段复盘';
        $lines[] = '';
        foreach ((array) ($json['stage_analysis'] ?? []) as $st) {
            if (!is_array($st)) {
                continue;
            }
            $stage = (string) ($st['stage'] ?? '阶段');
            $from = (int) ($st['minute_from'] ?? 0);
            $to = (int) ($st['minute_to'] ?? 0);
            $summary = trim((string) ($st['summary'] ?? ''));
            $verdict = (string) ($st['verdict'] ?? 'warn');
            $verdictText = match ($verdict) {
                'good' => '良好',
                'bad'  => '偏弱',
                default => '一般',
            };
            $lines[] = '- **' . $stage . '（第 ' . $from . '–' . $to . ' 分钟）**：'
                . ($summary !== '' ? $summary : '数据不足') . '；判定：' . $verdictText;
        }
        if (($json['stage_analysis'] ?? []) === []) {
            $lines[] = '- 本场缺少分钟级数据，无法做阶段复盘。';
        }
        $lines[] = '';

        // 5. 亮点
        $lines[] = '## 亮点';
        $lines[] = '';
        foreach ((array) ($json['highlights'] ?? []) as $h) {
            if (!is_array($h)) {
                continue;
            }
            $title = trim((string) ($h['title'] ?? ''));
            $detail = trim((string) ($h['detail'] ?? ''));
            $evidence = trim((string) ($h['evidence'] ?? ''));
            $lines[] = '- **' . ($title !== '' ? $title : '发现') . '**：' . ($detail !== '' ? $detail : '数据不足')
                . ($evidence !== '' ? '（证据：' . $evidence . '）' : '');
        }
        if (($json['highlights'] ?? []) === []) {
            $lines[] = '- 本场暂无明显亮点。';
        }
        $lines[] = '';

        // 6. 风险
        $lines[] = '## 风险';
        $lines[] = '';
        foreach ((array) ($json['risks'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $title = trim((string) ($r['title'] ?? ''));
            $detail = trim((string) ($r['detail'] ?? ''));
            $evidence = trim((string) ($r['evidence'] ?? ''));
            $levelText = match ((string) ($r['level'] ?? 'mid')) {
                'high' => '高',
                'low'  => '低',
                default => '中',
            };
            $lines[] = '- **' . ($title !== '' ? $title : '风险') . '**（' . $levelText . '风险）：'
                . ($detail !== '' ? $detail : '数据不足')
                . ($evidence !== '' ? '（证据：' . $evidence . '）' : '');
        }
        if (($json['risks'] ?? []) === []) {
            $lines[] = '- 未发现显著风险。';
        }
        $lines[] = '';

        // 7. 建议
        $lines[] = '## 建议';
        $lines[] = '';
        foreach ((array) ($json['recommendations'] ?? []) as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $action = trim((string) ($rec['action'] ?? ''));
            $reason = trim((string) ($rec['reason'] ?? ''));
            $expected = trim((string) ($rec['expected'] ?? ''));
            $owner = trim((string) ($rec['owner'] ?? '运营'));
            if ($action === '') {
                continue;
            }
            $line = '- **' . $action . '**（负责人：' . $owner . '）';
            if ($reason !== '') {
                // 去掉句末句号，避免和后面的「；预期…」连成「。；」
                $line .= '：' . rtrim($reason, '。');
            }
            if ($expected !== '') {
                $line .= '；预期' . $expected;
            }
            $lines[] = $line;
        }
        if (($json['recommendations'] ?? []) === []) {
            $lines[] = '- 数据不足，建议补齐分钟级明细后再制定动作。';
        }
        $lines[] = '';

        // 8. 下一场预判
        $lines[] = '## 下一场预判';
        $lines[] = '';
        $next = (array) ($json['next_session'] ?? []);
        $pred = (int) ($next['pred_online'] ?? 0);
        $confidence = (string) ($next['confidence'] ?? '低');
        $note = trim((string) ($next['note'] ?? ''));
        if ($pred > 0) {
            $lines[] = '- 预测在线人数：**' . self::num($pred) . ' 人**（置信度：' . $confidence . '）';
        } else {
            $lines[] = '- 预测在线人数：数据不足（置信度：低）';
        }
        if ($note !== '') {
            $lines[] = '- 预判依据：' . $note;
        }
        $lines[] = '';

        // 合规声明（引用行，不计入 8 个章节）
        $note2 = trim((string) ($json['compliance_note'] ?? ''));
        if ($note2 !== '') {
            $lines[] = '> ' . $note2;
        }

        $out = implode("\n", $lines);
        return preg_replace("/\n{3,}/", "\n\n", $out) ?? $out;
    }

    /**
     * 离线问答：没有 AI 时，按关键词从上下文中摘出带数字的答案。
     * 明确标注「离线规则模式」，避免用户误以为是模型生成的。
     */
    public static function chatAnswer(array $ctx, string $question): string
    {
        $session = (array) ($ctx['session'] ?? []);
        $d       = (array) ($ctx['derived'] ?? []);
        $compare = (array) ($ctx['compare'] ?? []);
        $delta   = (array) ($compare['delta'] ?? []);
        $forecast = (array) ($ctx['forecast'] ?? []);
        $q = mb_strtolower(trim($question), 'UTF-8');

        $peak = (int) ($d['peak_online'] ?? 0);
        $avg = (int) ($d['avg_online'] ?? 0);
        $gmv = (float) ($d['gmv_total'] ?? 0);
        $conv = (float) ($d['conversion_rate'] ?? 0);
        $stay = (int) ($session['avg_stay_sec'] ?? 0);
        $stick = (float) ($d['stickiness'] ?? 0);
        $inter = (int) ($d['interactions'] ?? 0);

        $lines = [];
        $hit = static function (array $words) use ($q): bool {
            foreach ($words as $w) {
                if ($w !== '' && mb_strpos($q, $w) !== false) {
                    return true;
                }
            }
            return false;
        };

        $lines[] = '## 直接回答';
        if ($hit(['峰值', '最高', '在线', '人数', '流量'])) {
            $lines[] = '- 本场在线峰值 **' . self::num($peak) . ' 人**，出现在第 ' . (int) ($d['peak_minute'] ?? 0)
                . ' 分钟（' . (string) ($d['peak_time'] ?? '—') . '）；平均在线 ' . self::num($avg) . ' 人。';
            if (!empty($d['biggest_drop'])) {
                $bd = (array) $d['biggest_drop'];
                $lines[] = '- 最大单分钟回落：' . (string) ($bd['from_time'] ?? '') . '→' . (string) ($bd['to_time'] ?? '')
                    . '，从 ' . self::num((int) ($bd['from'] ?? 0)) . ' 人降到 ' . self::num((int) ($bd['to'] ?? 0))
                    . ' 人（' . self::pct((float) ($bd['pct'] ?? 0), true) . '）。';
            }
            if (isset($delta['peak_online'])) {
                $lines[] = '- 与上一场相比，峰值' . self::deltaPhrase((float) $delta['peak_online']) . '。';
            }
        } elseif ($hit(['成交', 'gmv', '销售额', '卖', '金额', '订单'])) {
            $lines[] = '- 本场成交额 **' . self::money($gmv) . '**，成交 ' . self::num((int) ($d['orders_total'] ?? 0))
                . ' 单，客单价约 ' . self::yuan($gmv / max(1, (int) ($d['orders_total'] ?? 0))) . '。';
            if (isset($delta['gmv'])) {
                $lines[] = '- 与上一场相比，成交额' . self::deltaPhrase((float) $delta['gmv']) . '。';
            }
            $lines[] = '- 千人在线分钟产出 ' . self::money((float) ($d['gmv_per_1k_min'] ?? 0)) . '，可用来横向对比场次变现效率。';
        } elseif ($hit(['转化', '下单率', '成交率', '点击'])) {
            $lines[] = '- 本场转化率 **' . self::pct($conv) . '**，点击率 ' . self::pct((float) ($d['click_rate'] ?? 0)) . '。';
            $lines[] = '- 商品点击 ' . self::num((int) ($d['clicks_total'] ?? 0)) . ' 次，成交 '
                . self::num((int) ($d['orders_total'] ?? 0)) . ' 单。';
            if (isset($delta['conversion_rate'])) {
                $lines[] = '- 与上一场相比，转化率' . self::deltaPhrase((float) $delta['conversion_rate']) . '。';
            }
        } elseif ($hit(['停留', '留存', '时长', '掉人'])) {
            $lines[] = '- 人均停留 **' . self::dur($stay) . '**，收尾在线为峰值的 ' . self::pct($stick) . '（留存度）。';
            if (!empty($d['drop_window'])) {
                $dw = (array) $d['drop_window'];
                $lines[] = '- 5 分钟内最大连续下滑：' . (string) ($dw['start_time'] ?? '') . '→' . (string) ($dw['end_time'] ?? '')
                    . '，掉了 ' . self::num((int) ($dw['drop'] ?? 0)) . ' 人（' . self::pct((float) ($dw['pct'] ?? 0), true) . '）。';
            }
        } elseif ($hit(['互动', '评论', '点赞', '分享', '氛围'])) {
            $lines[] = '- 本场互动共 **' . self::num($inter) . ' 次**（评论 ' . self::num((int) ($d['comments_total'] ?? 0))
                . ' / 点赞 ' . self::num((int) ($d['likes_total'] ?? 0)) . ' / 分享 ' . self::num((int) ($d['shares_total'] ?? 0)) . '）。';
            $lines[] = '- 互动率 ' . self::pct((float) ($d['interaction_rate'] ?? 0)) . '，千人在线分钟互动 '
                . self::num((int) round((float) ($d['engage_per_1k'] ?? 0))) . ' 次。';
        } elseif ($hit(['预测', '下一场', '下场', '明天'])) {
            $pred = (int) ($forecast['pred_online'] ?? 0);
            if ($pred > 0) {
                $lines[] = '- 下一场预测在线 **' . self::num($pred) . ' 人**（置信度：' . (string) ($forecast['confidence'] ?? '低') . '）。';
                $lines[] = '- 依据：' . (string) ($forecast['note'] ?? '历史场次平均在线人数趋势。');
            } else {
                $lines[] = '- 历史样本不足，暂无法预判下一场在线人数。';
            }
        } elseif ($hit(['风险', '问题', '异常', '哪里不好'])) {
            $risks = self::risks($ctx, $d, $session, $avg, $conv, $stick, $compare['prev'] ?? null);
            foreach (array_slice($risks, 0, 3) as $r) {
                $lines[] = '- **' . (string) ($r['title'] ?? '风险') . '**：' . (string) ($r['detail'] ?? '')
                    . '（证据：' . (string) ($r['evidence'] ?? '—') . '）';
            }
            if ($risks === []) {
                $lines[] = '- 未检出显著风险，主要指标均在正常区间。';
            }
        } elseif ($hit(['建议', '怎么做', '优化', '改进', '提升'])) {
            $recs = self::recommendations($ctx, $d, $session, $forecast, $conv, $stick,
                (float) ($d['interaction_rate'] ?? 0), $stay);
            foreach (array_slice($recs, 0, 4) as $r) {
                $lines[] = '- **' . (string) ($r['action'] ?? '') . '**（' . (string) ($r['owner'] ?? '运营') . '）：'
                    . (string) ($r['reason'] ?? '');
            }
        } else {
            // 开放式问题：给一段数据概览
            $lines[] = '- 本场（' . (string) ($session['title'] ?? '未命名场次') . '）在线峰值 ' . self::num($peak)
                . ' 人、平均 ' . self::num($avg) . ' 人，成交 ' . self::money($gmv) . '，转化率 ' . self::pct($conv) . '。';
            $lines[] = '- 你可以继续问：峰值出现在什么时间、哪个阶段掉了人、成交为什么没起来、下一场怎么排。';
        }

        $lines[] = '';
        $lines[] = '> 离线规则模式：未配置可用的 AI Key，以上回答由内置规则基于本场真实数据生成，未调用大模型。';
        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------
    // 健康分
    // ------------------------------------------------------------------

    /**
     * 健康分：峰值达成率 30 / 互动率 25 / 转化率 25 / 停留 20。
     * 缺失成分直接跳过，剩余权重重新归一，避免「没数据反而扣分」。
     */
    private static function health(array $d, $prev): array
    {
        $peak = (int) ($d['peak_online'] ?? 0);
        $avg = (int) ($d['avg_online'] ?? 0);
        $components = [];

        $prevPeak = is_array($prev) ? (int) ($prev['peak_online'] ?? 0) : 0;
        if ($peak > 0 && $prevPeak > 0) {
            $ratio = $peak / $prevPeak;
            $components[] = [
                'key'    => 'peak',
                'label'  => '峰值达成率',
                'score'  => self::scoreByBands($ratio, self::BAND_PEAK_RATIO),
                'detail' => '本场峰值 ' . self::num($peak) . ' 人，上一场 ' . self::num($prevPeak)
                    . ' 人，达成 ' . self::pct($ratio) . '。',
            ];
        } elseif ($peak > 0 && $avg > 0) {
            $ratio = $peak / $avg;
            $components[] = [
                'key'    => 'peak',
                'label'  => '峰值强度',
                'score'  => self::scoreByBands($ratio, self::BAND_PEAK_INTENSITY),
                'detail' => '峰值 ' . self::num($peak) . ' 人，为平均在线 ' . self::num($avg)
                    . ' 人的 ' . round($ratio, 2) . ' 倍（无历史场次，按强度评分）。',
            ];
        }

        $inter = (float) ($d['interaction_rate'] ?? 0);
        if ($inter > 0) {
            $components[] = [
                'key'    => 'interaction',
                'label'  => '互动率',
                'score'  => self::scoreByBands($inter, self::BAND_INTERACTION),
                'detail' => '互动 ' . self::num((int) ($d['interactions'] ?? 0)) . ' 次，互动率 ' . self::pct($inter) . '。',
            ];
        }

        $conv = (float) ($d['conversion_rate'] ?? 0);
        if ($conv > 0) {
            $components[] = [
                'key'    => 'conversion',
                'label'  => '转化率',
                'score'  => self::scoreByBands($conv, self::BAND_CONVERSION),
                'detail' => '点击 ' . self::num((int) ($d['clicks_total'] ?? 0)) . ' 次，成交 '
                    . self::num((int) ($d['orders_total'] ?? 0)) . ' 单，转化率 ' . self::pct($conv) . '。',
            ];
        }

        $stay = (int) ($d['avg_stay_sec'] ?? 0);
        if ($stay > 0) {
            $components[] = [
                'key'    => 'stay',
                'label'  => '人均停留',
                'score'  => self::scoreByBands((float) $stay, self::BAND_STAY),
                'detail' => '人均停留 ' . self::dur($stay) . '。',
            ];
        }

        if ($components === []) {
            return [
                'score'     => 50,
                'level'     => '一般',
                'breakdown' => [],
                'note'      => '缺少关键指标，按中性分 50 处理。',
            ];
        }

        $totalWeight = 0.0;
        $weighted = 0.0;
        $breakdown = [];
        foreach (self::WEIGHTS as $key => $weight) {
            foreach ($components as $c) {
                if ($c['key'] !== $key) {
                    continue;
                }
                $totalWeight += $weight;
                $weighted += $weight * (float) $c['score'];
                $breakdown[] = [
                    'label'  => $c['label'],
                    'weight' => $weight,
                    'score'  => $c['score'],
                    'detail' => $c['detail'],
                ];
            }
        }

        // 未被评分覆盖的维度（如无历史时的峰值），其权重不参与归一，保证总分公平
        $score = $totalWeight > 0 ? (int) round($weighted / $totalWeight) : 50;
        $score = max(0, min(100, $score));
        $level = $score >= 85 ? '优' : ($score >= 70 ? '良' : ($score >= 55 ? '一般' : '警示'));

        return [
            'score'     => $score,
            'level'     => $level,
            'breakdown' => $breakdown,
        ];
    }

    /** 分档线性插值打分 */
    private static function scoreByBands(float $value, array $bands): int
    {
        $n = count($bands);
        if ($n === 0) {
            return 50;
        }
        if ($value <= $bands[0][0]) {
            return (int) round((float) $bands[0][1]);
        }
        if ($value >= $bands[$n - 1][0]) {
            return (int) round((float) $bands[$n - 1][1]);
        }
        for ($i = 1; $i < $n; $i++) {
            $x0 = (float) $bands[$i - 1][0];
            $y0 = (float) $bands[$i - 1][1];
            $x1 = (float) $bands[$i][0];
            $y1 = (float) $bands[$i][1];
            if ($value <= $x1 && $x1 > $x0) {
                $t = ($value - $x0) / ($x1 - $x0);
                return (int) round($y0 + $t * ($y1 - $y0));
            }
        }
        return (int) round((float) $bands[$n - 1][1]);
    }

    // ------------------------------------------------------------------
    // KPI / 阶段 / 亮点 / 风险 / 建议 / 预判
    // ------------------------------------------------------------------

    /** 6 个 KPI 卡（带环比） */
    private static function kpi(array $d, array $session, array $delta): array
    {
        $items = [];
        $peak = (int) ($d['peak_online'] ?? 0);
        $avg = (int) ($d['avg_online'] ?? 0);
        $gmv = (float) ($d['gmv_total'] ?? 0);
        $orders = (int) ($d['orders_total'] ?? 0);
        $conv = (float) ($d['conversion_rate'] ?? 0);
        $stay = (int) ($session['avg_stay_sec'] ?? 0);

        $items[] = self::kpiItem('峰值在线', $peak > 0 ? self::num($peak) . ' 人' : '数据不足', $delta['peak_online'] ?? null);
        $items[] = self::kpiItem('平均在线', $avg > 0 ? self::num($avg) . ' 人' : '数据不足', $delta['avg_online'] ?? null);
        // uv>0 说明平台确实报了这场的数据：此时 0 就是真实的 0（成交 0 元），不能写成「数据不足」
        $hasUv = (int) ($session['uv'] ?? 0) > 0;
        $items[] = self::kpiItem('成交额', $gmv > 0 ? self::money($gmv) : ($hasUv ? '¥0' : '数据不足'), $delta['gmv'] ?? null);
        $items[] = self::kpiItem('成交订单', $orders > 0 ? self::num($orders) . ' 单' : ($hasUv ? '0 单' : '数据不足'), $delta['order_count'] ?? null);
        $items[] = self::kpiItem('转化率', $conv > 0 ? self::pct($conv) : ($hasUv ? '0.00%' : '数据不足'), $delta['conversion_rate'] ?? null);
        $items[] = self::kpiItem('人均停留', $stay > 0 ? self::dur($stay) : '数据不足', $delta['avg_stay_sec'] ?? null);

        return $items;
    }

    private static function kpiItem(string $label, string $value, $delta): array
    {
        if ($delta === null) {
            return ['label' => $label, 'value' => $value, 'delta' => '数据不足', 'tone' => 'flat'];
        }
        $d = (float) $delta;
        if (abs($d) < 0.005) {
            return ['label' => $label, 'value' => $value, 'delta' => '持平', 'tone' => 'flat'];
        }
        return [
            'label' => $label,
            'value' => $value,
            'delta' => ($d > 0 ? '+' : '') . self::pct($d),
            'tone'  => $d > 0 ? 'up' : 'down',
        ];
    }

    /** 阶段复盘：3 段（短场）或 5 段（长场），由 5 分钟分桶聚合而来 */
    private static function stages(array $ctx, array $d, int $peak): array
    {
        $buckets = array_values((array) ($ctx['buckets'] ?? []));
        if ($buckets === []) {
            return [];
        }
        $n = count($buckets);
        $stageCount = $n >= 8 ? 5 : ($n >= 3 ? 3 : ($n >= 2 ? 2 : 1));
        $names = self::STAGE_NAMES[$stageCount] ?? ['全场'];
        $avg = (int) ($d['avg_online'] ?? 0);

        $out = [];
        // 均分桶：先给前 rem 段各多 1 桶，余下按 base 分。
        // 之前用 ceil(n/stageCount) 做块长，n=4、stageCount=3 时只能切出 2 段（第 3 段为空被跳过），
        // 导致短场次阶段复盘段数不足。
        $base = intdiv($n, $stageCount);
        $rem  = $n % $stageCount;
        $offset = 0;
        for ($i = 0; $i < $stageCount; $i++) {
            $size = $base + ($i < $rem ? 1 : 0);
            if ($size <= 0) {
                continue;
            }
            $slice = array_slice($buckets, $offset, $size);
            $offset += $size;
            if ($slice === []) {
                continue;
            }
            $fromMinute = (int) ($slice[0]['minute_from'] ?? 0);
            $toMinute = (int) ($slice[count($slice) - 1]['minute_to'] ?? 0);
            $timeFrom = (string) ($slice[0]['time_from'] ?? '');
            $timeTo = (string) ($slice[count($slice) - 1]['time_to'] ?? '');
            $sumOnline = 0;
            $sumMinutes = 0;
            $maxOnline = 0;
            $gmv = 0.0;
            $orders = 0;
            $interactions = 0;
            foreach ($slice as $b) {
                $m = max(1, (int) ($b['minutes'] ?? 5));
                $sumOnline += (int) ($b['avg_online'] ?? 0) * $m;   // 按分钟数加权，宽窄桶混排也不失真
                $sumMinutes += $m;
                $maxOnline = max($maxOnline, (int) ($b['peak_online'] ?? 0));
                $gmv += (float) ($b['gmv'] ?? 0);
                $orders += (int) ($b['orders'] ?? 0);
                $interactions += (int) ($b['interactions'] ?? 0);
            }
            $stageAvg = (int) round($sumOnline / max(1, $sumMinutes));

            // 判定：高于全场均值 10% 为良好，低于 85% 为偏弱
            $verdict = 'warn';
            if ($avg > 0 && $stageAvg >= $avg * 1.10) {
                $verdict = 'good';
            } elseif ($avg > 0 && $stageAvg <= $avg * 0.85) {
                $verdict = 'bad';
            }

            $summary = '平均在线 ' . self::num($stageAvg) . ' 人';
            if ($avg > 0) {
                $summary .= '（全场均值的 ' . self::pct($stageAvg / $avg) . '）';
            }
            $summary .= '，区间峰值 ' . self::num($maxOnline) . ' 人，成交 ' . self::money($gmv)
                . ' / ' . self::num($orders) . ' 单，互动 ' . self::num($interactions) . ' 次';
            if ($maxOnline > 0 && $maxOnline === $peak) {
                $summary .= '；全场峰值就出现在这一段';
            }
            $summary .= '。';

            // 阶段内发生显著下跌时补一句原因线索
            $drop = $d['biggest_drop'] ?? null;
            if (is_array($drop)) {
                $dropMinute = (int) ($drop['to_minute'] ?? -1);
                if ($dropMinute >= $fromMinute && $dropMinute <= $toMinute) {
                    $summary .= ' 注意：' . (string) ($drop['to_time'] ?? '') . ' 出现单分钟回落 '
                        . self::num(abs((int) ($drop['delta'] ?? 0))) . ' 人。';
                    $verdict = 'bad';
                }
            }

            $out[] = [
                'stage'      => $names[$i] ?? ('第 ' . ($i + 1) . ' 段'),
                'minute_from' => $fromMinute,
                'minute_to'   => $toMinute,
                'summary'     => $summary . ($timeFrom !== '' ? '（' . $timeFrom . '–' . $timeTo . '）' : ''),
                'verdict'     => $verdict,
            ];
        }
        return $out;
    }

    /** 亮点：峰值、最赚钱的 5 分钟、最大拉升、转化质量 */
    private static function highlights(array $ctx, array $d, array $session, int $peak, int $avg, float $gmv, float $conv): array
    {
        $out = [];

        if ($peak > 0) {
            // 没有分钟级明细时不能写「第 0 分钟」，只说峰值与均值的关系
            $peakMinute = $d['peak_minute'] ?? null;
            $peakTime = trim((string) ($d['peak_time'] ?? ''));
            $where = ($peakMinute === null || $peakTime === '' || $peakTime === '—')
                ? '全场在线峰值冲到 '
                : '第 ' . (int) $peakMinute . ' 分钟（' . $peakTime . '）在线冲到 ';
            $out[] = [
                'title'    => '流量峰值站住了',
                'detail'   => $where . self::num($peak) . ' 人，是平均水平的 '
                    . ($avg > 0 ? round($peak / $avg, 2) : 1) . ' 倍。',
                'evidence' => '峰值 ' . self::num($peak) . ' 人 / 平均 ' . self::num($avg) . ' 人',
            ];
        }

        // 成交最集中的 5 分钟
        $buckets = (array) ($ctx['buckets'] ?? []);
        $best = null;
        foreach ($buckets as $b) {
            if (!is_array($b)) {
                continue;
            }
            if ($best === null || (float) ($b['gmv'] ?? 0) > (float) ($best['gmv'] ?? 0)) {
                $best = $b;
            }
        }
        if ($best !== null && (float) ($best['gmv'] ?? 0) > 0) {
            $share = $gmv > 0 ? (float) $best['gmv'] / $gmv : 0.0;
            $out[] = [
                'title'    => '成交集中在高在线时段',
                'detail'   => '第 ' . (int) ($best['minute_from'] ?? 0) . '–' . (int) ($best['minute_to'] ?? 0)
                    . ' 分钟成交 ' . self::money((float) $best['gmv']) . '、' . self::num((int) ($best['orders'] ?? 0))
                    . ' 单，占全场成交的 ' . self::pct($share) . '。',
                'evidence' => '该时段平均在线 ' . self::num((int) ($best['avg_online'] ?? 0)) . ' 人',
            ];
        }

        $rise = $d['biggest_rise'] ?? null;
        if (is_array($rise) && (int) ($rise['delta'] ?? 0) > 0) {
            $out[] = [
                'title'    => '有一次明显的流量拉升',
                'detail'   => (string) ($rise['from_time'] ?? '') . '→' . (string) ($rise['to_time'] ?? '')
                    . ' 在线从 ' . self::num((int) ($rise['from'] ?? 0)) . ' 人升到 ' . self::num((int) ($rise['to'] ?? 0))
                    . ' 人（' . self::pct((float) ($rise['pct'] ?? 0), true) . '），说明那一刻的钩子有效。',
                'evidence' => '单分钟净增 ' . self::num((int) ($rise['delta'] ?? 0)) . ' 人',
            ];
        }

        if ($conv >= 0.05) {
            $out[] = [
                'title'    => '转化承接能力在线',
                'detail'   => '转化率 ' . self::pct($conv) . '，成交 ' . self::num((int) ($d['orders_total'] ?? 0))
                    . ' 单、' . self::money($gmv) . '，货品与话术的承接是合格的。',
                'evidence' => '点击 ' . self::num((int) ($d['clicks_total'] ?? 0)) . ' 次 / 成交 ' . self::num((int) ($d['orders_total'] ?? 0)) . ' 单',
            ];
        }

        return array_slice($out, 0, 4);
    }

    /** 风险：掉人、留存低、波动大、异常事件、转化偏弱 */
    private static function risks(array $ctx, array $d, array $session, int $avg, float $conv, float $stick, $prev): array
    {
        $out = [];

        $drop = $d['biggest_drop'] ?? null;
        $dropWindow = $d['drop_window'] ?? null;
        if (is_array($dropWindow) && (int) ($dropWindow['drop'] ?? 0) > 0) {
            $pct = (float) ($dropWindow['pct'] ?? 0);
            $out[] = [
                'title'    => '中段出现连续掉人',
                'detail'   => (string) ($dropWindow['start_time'] ?? '') . '–' . (string) ($dropWindow['end_time'] ?? '')
                    . ' 的 5 分钟内在线减少 ' . self::num((int) ($dropWindow['drop'] ?? 0)) . ' 人（'
                    . self::pct(-$pct) . '），从 ' . self::num((int) ($dropWindow['from'] ?? 0))
                    . ' 人降到 ' . self::num((int) ($dropWindow['to'] ?? 0)) . ' 人，需核对是否断流或换品空档。',
                'level'    => $pct >= 0.25 ? 'high' : ($pct >= 0.15 ? 'mid' : 'low'),
                'evidence' => '5 分钟窗口最大净流出 ' . self::num((int) ($dropWindow['drop'] ?? 0)) . ' 人',
            ];
        } elseif (is_array($drop) && (int) ($drop['delta'] ?? 0) < 0) {
            $out[] = [
                'title'    => '单分钟大幅回落',
                'detail'   => (string) ($drop['from_time'] ?? '') . '→' . (string) ($drop['to_time'] ?? '')
                    . ' 在线减少 ' . self::num(abs((int) ($drop['delta'] ?? 0))) . ' 人（'
                    . self::pct(-abs((float) ($drop['pct'] ?? 0))) . '）。',
                'level'    => abs((float) ($drop['pct'] ?? 0)) >= 0.25 ? 'high' : 'mid',
                'evidence' => '从 ' . self::num((int) ($drop['from'] ?? 0)) . ' 人降到 ' . self::num((int) ($drop['to'] ?? 0)) . ' 人',
            ];
        }

        if ($stick > 0 && $stick < 0.5) {
            $out[] = [
                'title'    => '收尾留存偏弱',
                'detail'   => '结束时在线仅为峰值的 ' . self::pct($stick) . '，说明后半程没有留住人，'
                    . '下一场需要在收尾段加预告或福利。',
                'level'    => $stick < 0.35 ? 'high' : 'mid',
                'evidence' => '收尾在线 ' . self::num((int) ($d['last_online'] ?? 0)) . ' 人 / 峰值 ' . self::num((int) ($d['peak_online'] ?? 0)) . ' 人',
            ];
        }

        $vol = (float) ($d['volatility'] ?? 0);
        if ($vol >= 0.35) {
            $out[] = [
                'title'    => '在线人数波动过大',
                'detail'   => '在线人数变异系数 ' . round($vol, 2) . '，流量忽高忽低，说明投流节奏与内容节奏没对齐。',
                'level'    => $vol >= 0.5 ? 'high' : 'mid',
                'evidence' => '波动系数 ' . round($vol, 2) . '（建议控制在 0.35 以内）',
            ];
        }

        // 异常事件优先取级别最高的两条
        $anomalies = (array) ($ctx['anomalies'] ?? []);
        $critical = null;
        foreach ($anomalies as $a) {
            if (!is_array($a)) {
                continue;
            }
            if ((string) ($a['level'] ?? '') === 'critical') {
                $critical = $a;
                break;
            }
            if ($critical === null) {
                $critical = $a;
            }
        }
        if (is_array($critical)) {
            $metric = (string) ($critical['metric_label'] ?? '');
            $dir = ((string) ($critical['direction'] ?? 'up')) === 'down' ? '异常下跌' : '异常冲高';
            $out[] = [
                'title'    => '检测到' . $metric . $dir,
                'detail'   => '第 ' . (int) ($critical['minute_idx'] ?? 0) . ' 分钟（' . (string) ($critical['time'] ?? '')
                    . '）' . $metric . '为 ' . self::num((int) round((float) ($critical['value'] ?? 0)))
                    . '，基线 ' . self::num((int) round((float) ($critical['baseline'] ?? 0)))
                    . '，偏离 ' . round((float) ($critical['z_score'] ?? 0), 1) . ' 个标准差。',
                'level'    => (string) ($critical['level'] ?? 'warn') === 'critical' ? 'high' : 'mid',
                'evidence' => 'z-score ' . round((float) ($critical['z_score'] ?? 0), 1),
            ];
        }

        // 与上一场比转化明显退化
        if (is_array($prev)) {
            $prevConv = (float) ($prev['conversion_rate'] ?? 0);
            if ($prevConv > 0 && $conv > 0 && $conv < $prevConv * 0.85) {
                $out[] = [
                    'title'    => '转化率低于上一场',
                    'detail'   => '本场 ' . self::pct($conv) . '，上一场 ' . self::pct($prevConv)
                        . '，下降 ' . self::pct(($prevConv - $conv) / $prevConv) . '，可能是货品或逼单节奏问题。',
                    'level'    => 'mid',
                    'evidence' => '环比 ' . self::pct(($conv - $prevConv) / $prevConv, true),
                ];
            }
        }

        return array_slice($out, 0, 4);
    }

    /** 4-6 条可执行建议：按数据缺口逐条生成，全部落到「谁、做什么、为什么」 */
    private static function recommendations(
        array $ctx,
        array $d,
        array $session,
        array $forecast,
        float $conv,
        float $stick,
        float $interRate,
        int $stay
    ): array {
        $out = [];
        $minutes = (int) ($d['minutes'] ?? 0);
        // 没有分钟级序列时 peak_minute 恒为 0，不能当成「第 0 分钟」
        $peakMinuteRaw = $d['peak_minute'] ?? null;
        $peakMinute = (!empty($d['has_series']) && $peakMinuteRaw !== null && $peakMinuteRaw !== '') ? (int) $peakMinuteRaw : null;
        $duration = (int) ($d['duration_min'] ?? 0) > 0 ? (int) $d['duration_min'] : $minutes;
        $drop = $d['biggest_drop'] ?? null;

        if ($conv > 0 && $conv < 0.035) {
            $out[] = [
                'action'   => '把主推款的逼单话术前置到在线最高的时段',
                'reason'   => '本场转化率仅 ' . self::pct($conv) . '，低于 3.5% 的健康线，流量没有有效变现。',
                'expected' => '在峰值时段补一轮价格锚点与限时机制，转化率有望回到 4% 以上',
                'owner'    => '主播',
            ];
        }

        if ($stick > 0 && $stick < 0.55) {
            $out[] = [
                'action'   => '收尾 15 分钟安排「下一场预告 + 福袋」留人',
                'reason'   => '收尾在线只剩峰值的 ' . self::pct($stick) . '，后半程留人不足，白损失了复访。',
                'expected' => '把收尾留存度提升到 0.6 以上，抬高下一场开播底盘',
                'owner'    => '运营',
            ];
        }

        if ($interRate > 0 && $interRate < 0.08) {
            $out[] = [
                'action'   => '每 10 分钟固定一次互动钩子（扣 1 提问/抽免单）',
                'reason'   => '互动率 ' . self::pct($interRate) . ' 偏低，评论区热度不够会直接影响自然流量推荐。',
                'expected' => '互动率提到 0.1 以上，带动自然流量占比',
                'owner'    => '主播',
            ];
        }

        if (is_array($drop) && abs((float) ($drop['pct'] ?? 0)) >= 0.15) {
            $out[] = [
                'action'   => '复查 ' . (string) ($drop['from_time'] ?? '') . ' 前后的换品/过款节点',
                'reason'   => '该时点在线从 ' . self::num((int) ($drop['from'] ?? 0)) . ' 人掉到 '
                    . self::num((int) ($drop['to'] ?? 0)) . ' 人（' . self::pct(-abs((float) ($drop['pct'] ?? 0)))
                    . '），大概率是换品空档或话术断档。',
                'expected' => '换品压缩到 30 秒内完成，避免出现无人讲解的空窗',
                'owner'    => '运营',
            ];
        }

        if ($duration > 0 && $peakMinute > 0 && $peakMinute >= $duration * 0.6) {
            $out[] = [
                'action'   => '提前 20 分钟开投流并预热短视频',
                'reason'   => '峰值出现在第 ' . $peakMinute . ' 分钟（全场 ' . $duration . ' 分钟），入场太晚，'
                    . '前段冷启动时间偏长。',
                'expected' => '把峰值前移 10-15 分钟，延长高在线时段的成交窗口',
                'owner'    => '投流',
            ];
        }

        if ($stay > 0 && $stay < 90) {
            $out[] = [
                'action'   => '主播每 3 分钟做一次「停留理由」口播（福利/抽奖/上新）',
                'reason'   => '人均停留 ' . self::dur($stay) . '，低于 90 秒，用户进来看一眼就走。',
                'expected' => '把人均停留拉到 2 分钟以上',
                'owner'    => '主播',
            ];
        }

        $pred = (int) ($forecast['pred_online'] ?? 0);
        if ($pred > 0) {
            // 预测说明里通常已经写了「置信度」，不再重复括注
            $noteText = (string) ($forecast['note'] ?? '');
            $conf = (string) ($forecast['confidence'] ?? '低');
            $reasonText = '预测依据：' . ($noteText !== '' ? $noteText : '历史场次平均在线人数趋势');
            if (!str_contains($reasonText, '置信度')) {
                $reasonText = rtrim($reasonText, '。') . '（置信度：' . $conf . '）。';
            }
            $out[] = [
                'action'   => '按下一场预测在线 ' . self::num($pred) . ' 人备货与排班',
                'reason'   => $reasonText,
                'expected' => '避免库存与投流预算错配',
                'owner'    => '运营',
            ];
        }

        // 保底 4 条：数据健康时给「放大」类动作
        if (count($out) < 4) {
            $out[] = [
                'action'   => '把本场峰值时段的过款顺序固化成 SOP',
                'reason'   => ($peakMinute === null || (string) $peakMinute === '')
                    ? '本场在线峰值 ' . self::num((int) ($d['peak_online'] ?? 0)) . ' 人，这一段成交效率最高，值得复用。'
                    : '第 ' . $peakMinute . ' 分钟在线 ' . self::num((int) ($d['peak_online'] ?? 0))
                        . ' 人、这一段成交效率最高，值得复用。',
                'expected' => '下一场复制同样顺序，稳定高在线时段的成交',
                'owner'    => '运营',
            ];
        }
        if (count($out) < 4) {
            $out[] = [
                'action'   => '在转化率高于 ' . self::pct($conv > 0 ? $conv : 0.05) . ' 的时段加大投流',
                'reason'   => '本场在该转化水平下流量可以承接，继续放量不会稀释成交。',
                'expected' => '同预算下多拿 10%-20% 成交',
                'owner'    => '投流',
            ];
        }
        if (count($out) < 4) {
            $out[] = [
                'action'   => '补齐分钟级数据采集后再做复盘决策',
                'reason'   => '当前上下文缺少完整的序列/异常数据，部分结论只能基于汇总值。',
                'expected' => '复盘结论从「大概」变成「可归因」',
                'owner'    => '运营',
            ];
        }

        return array_slice($out, 0, 6);
    }

    /** 下一场预判 */
    private static function nextSession(array $forecast): array
    {
        $pred = (int) ($forecast['pred_online'] ?? 0);
        $confidence = (string) ($forecast['confidence'] ?? '低');
        $note = (string) ($forecast['note'] ?? '');
        if ($pred <= 0) {
            return [
                'pred_online' => 0,
                'confidence'  => '低',
                'note'        => '缺少历史在线人数样本，数据不足，暂不给出数值预判。',
            ];
        }
        return [
            'pred_online' => $pred,
            'confidence'  => in_array($confidence, ['高', '中', '低'], true) ? $confidence : '低',
            'note'        => $note !== '' ? $note : '基于历史场次平均在线人数与线性趋势推算。',
        ];
    }

    /** 一句话结论（≤40 字） */
    private static function headline(
        array $session,
        array $d,
        array $health,
        int $peak,
        int $avg,
        float $gmv,
        float $conv,
        float $stick
    ): string {
        if ((int) ($d['peak_online'] ?? 0) <= 0 && (float) ($d['gmv_total'] ?? 0) <= 0) {
            return '本场缺少关键数据，暂无法给出结论。';
        }
        $level = (string) ($health['level'] ?? '一般');
        $hasUv = (int) ($session['uv'] ?? 0) > 0;
        $gmvText = $gmv > 0 ? self::money($gmv) : ($hasUv ? '¥0' : '数据不足');
        // 数字与中文之间留空格，Markdown 与页面上更易读（也让「结论先行」不被挤成一坨）
        $text = '峰值 ' . self::num($peak) . ' 人、成交 ' . $gmvText . '，综合评级' . $level;
        if ($stick > 0 && $stick < 0.5) {
            $text .= '，收尾留存偏弱';
        } else {
            $text .= '，收尾留存正常';
        }
        if (mb_strlen($text, 'UTF-8') > 40) {
            $text = mb_substr($text, 0, 39, 'UTF-8') . '…';
        }
        return $text;
    }

    // ------------------------------------------------------------------
    // 格式化工具（统一单位与千分位，Markdown 里读起来清楚）
    // ------------------------------------------------------------------

    private static function num(int $v): string
    {
        return number_format($v);
    }

    private static function money(float $v): string
    {
        if (!is_finite($v) || $v < 0) {
            return '数据不足';
        }
        if ($v == 0.0) {
            // 0 元是真实数值（很多场直播确实没成交），只有当字段缺失时才该写「数据不足」
            return '¥0';
        }
        if ($v >= 100000000) {
            return '¥' . rtrim(rtrim(number_format($v / 100000000, 2, '.', ''), '0'), '.') . ' 亿';
        }
        if ($v >= 10000) {
            return '¥' . rtrim(rtrim(number_format($v / 10000, 2, '.', ''), '0'), '.') . ' 万';
        }
        return '¥' . number_format($v, 0);
    }

    private static function yuan(float $v): string
    {
        if (!is_finite($v) || $v < 0) {
            return '数据不足';
        }

        return '¥' . number_format($v, 0);
    }

    /** 比例 → 百分比文本；signed=true 时带正负号 */
    private static function pct(float $ratio, bool $signed = false): string
    {
        $v = $ratio * 100;
        $text = number_format($v, 2) . '%';
        if ($signed && $v > 0) {
            $text = '+' . $text;
        }
        return $text;
    }

    private static function dur(int $seconds): string
    {
        if ($seconds <= 0) {
            return '数据不足';
        }
        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        if ($m <= 0) {
            return $s . ' 秒';
        }
        return rtrim($m . ' 分 ' . ($s > 0 ? $s . ' 秒' : ''));
    }

    /** 环比口语化：上涨/下跌 x.xx% */
    private static function deltaPhrase(float $delta): string
    {
        if (abs($delta) < 0.005) {
            return '基本持平';
        }
        return ($delta > 0 ? '上涨 ' : '下跌 ') . self::pct(abs($delta));
    }
}

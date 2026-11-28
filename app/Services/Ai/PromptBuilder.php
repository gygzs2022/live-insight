<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * 提示词构建器。
 *
 * 三套 Prompt：
 *  summarize()  生成「直播总结」严格 JSON（契约 §3.1）
 *  chat()       基于一场直播上下文回答问题
 *  anomalies()  把异常事件翻译成「原因假设 + 应对动作」
 *
 * 共同约束：结论先行、每个结论必须带具体数字或时间点、不编造上下文之外的数据、
 * 不做用户级画像、输出里带合规声明。上下文一律转成 JSON 文本，模型最容易稳定解析。
 */
final class PromptBuilder
{
    /** derived 里真正对结论有用的字段（其余不塞进提示词，省 token） */
    private const DERIVED_KEEP = [
        'has_series', 'minutes', 'duration_min',
        'peak_online', 'peak_minute', 'peak_time',
        'avg_online', 'valley_online', 'valley_minute', 'valley_time',
        'first_online', 'last_online',
        'gmv_total', 'orders_total', 'clicks_total',
        'comments_total', 'likes_total', 'shares_total', 'interactions',
        'entering_total', 'leaving_total', 'followers_total',
        'biggest_drop', 'biggest_rise', 'drop_window',
        'engage_per_1k', 'interaction_rate', 'conversion_rate', 'click_rate',
        'gmv_per_1k_min', 'stickiness', 'volatility',
    ];

    /** summarize 的 JSON 输出说明（同时也是校验依据） */
    private const OUTPUT_SCHEMA = <<<'TXT'
严格输出一个 JSON 对象（不要 Markdown 代码块、不要任何解释文字），字段必须齐全：
{
  "headline": "一句话结论，不超过 40 个字，结论先行、带关键数字",
  "health": {"score": 0-100 的整数, "level": "优|良|一般|警示"},
  "kpi": [{"label": "指标名", "value": "带单位的展示值", "delta": "环比或趋势，如 +12.4% 或 数据不足", "tone": "up|down|flat"}],
  "stage_analysis": [{"stage": "阶段名", "minute_from": 起分钟整数, "minute_to": 止分钟整数, "summary": "该阶段发生了什么、为什么", "verdict": "good|warn|bad"}],
  "highlights": [{"title": "亮点标题", "detail": "具体到什么时间点做了什么", "evidence": "支撑数据"}],
  "risks": [{"title": "风险标题", "detail": "风险描述", "level": "high|mid|low", "evidence": "支撑数据"}],
  "recommendations": [{"action": "可执行动作", "reason": "为什么", "expected": "预期效果", "owner": "运营|主播|投流"}],
  "next_session": {"pred_online": 整数, "confidence": "高|中|低", "note": "预判依据"},
  "compliance_note": "合规声明"
}
要求：
- kpi 给 6 条，覆盖在线人数、峰值、成交额、转化率、互动、停留时长。
- stage_analysis 给 3 到 5 段，分钟区间要与数据一致。
- highlights 给 2 到 4 条，risks 给 2 到 4 条，recommendations 给 4 到 6 条。
- 所有数字只能来自给定上下文；上下文没有的指标写「数据不足」，禁止估算或编造。
- 禁止输出任何用户个人身份相关的描述或画像。
TXT;

    /**
     * 直播总结 Prompt。
     *
     * @param array  $ctx   上下文（ContextBuilder::compact 的结果）
     * @param string $style standard | brief | detail
     * @return array{system:string,user:string}
     */
    public static function summarize(array $ctx, string $style = 'standard'): array
    {
        $styleHint = self::styleHint($style);
        $system = self::analystSystem()
            . "\n\n你的任务：为一场电商直播写运营复盘总结，并输出可供系统渲染的结构化 JSON。\n"
            . "写作要求：\n"
            . "1. 结论先行：headline 必须一句话讲清「这场直播打得怎么样」，并且包含至少一个数字。\n"
            . "2. 每个结论都要落到具体数字或时间点（例如「21:52 在线冲到 2986 人」），不允许「表现良好」这类空话。\n"
            . "3. 只使用给定上下文中的数据；没有的指标写「数据不足」，禁止编造、禁止拿行业经验值替代。\n"
            . "4. 不做用户级画像，不描述具体用户身份；只讨论场次、时段、流量与货品层面的结论。\n"
            . "5. 全部使用简体中文，口语化但专业，数字用阿拉伯数字。\n"
            . "6. compliance_note 必须给出合规声明（不含用户个人信息、数据仅用于运营复盘）。\n"
            . $styleHint . "\n\n"
            . self::OUTPUT_SCHEMA;

        $context = self::render($ctx, 6000);
        $user = "下面是这场直播的上下文数据（JSON），字段含义：session=场次信息，derived=派生指标，"
            . "buckets=5 分钟分桶，anomalies=异常事件，peaks=峰谷，history=同直播间历史场次，"
            . "compare=与上一场环比，forecast=下一场预判，segments=时段分层，correlation=强相关。\n\n"
            . $context . "\n\n"
            . "现在请按前面的 JSON 结构输出这场直播的总结。";

        return ['system' => $system, 'user' => $user];
    }

    /**
     * 追问式对话 Prompt。
     *
     * @param array  $ctx      上下文（可已 compact）
     * @param string $question 用户问题
     * @param array  $history  历史消息 [{role,content}, …]
     * @return array{system:string,user:string}
     */
    public static function chat(array $ctx, string $question, array $history = []): array
    {
        $system = self::analystSystem()
            . "\n\n你的任务：结合这场直播的真实数据回答运营人员的追问。\n"
            . "回答要求：\n"
            . "1. 直接回答，第一句就给结论，不要复述问题、不要客套。\n"
            . "2. 每个判断都要引用具体数字或时间点；上下文里没有的数据明确说「数据不足」。\n"
            . "3. 用 Markdown 组织：小标题用 ##，条目用 -，单条不超过 2 行；禁止 HTML。\n"
            . "4. 不做用户级画像，不推测具体用户身份。\n"
            . "5. 回答控制在 400 字以内，必要时给 1 到 3 条可执行建议。";

        $context = self::render($ctx, 4500);
        $conversation = '';
        if ($history !== []) {
            $lines = [];
            $count = 0;
            // 只带最近 10 轮，且单条限长，防止历史把上下文挤爆
            $recent = array_slice($history, -10);
            foreach ($recent as $msg) {
                if (!is_array($msg)) {
                    continue;
                }
                $role = ((string) ($msg['role'] ?? 'user')) === 'assistant' ? '助手' : '运营';
                $content = self::clip((string) ($msg['content'] ?? ''), 600);
                if ($content === '') {
                    continue;
                }
                $lines[] = $role . '：' . $content;
                $count++;
            }
            if ($count > 0) {
                $conversation = "\n\n【历史对话（最近 " . $count . " 条）】\n" . implode("\n", $lines);
            }
        }

        $user = "【这场直播的上下文数据（JSON）】\n" . $context . $conversation
            . "\n\n【当前问题】\n" . self::clip($question, 500)
            . "\n\n请基于上面的真实数据回答，不要编造数据。";

        return ['system' => $system, 'user' => $user];
    }

    /**
     * 异常诊断 Prompt：把异常事件变成「原因假设 + 应对动作」清单。
     *
     * @return array{system:string,user:string}
     */
    public static function anomalies(array $ctx): array
    {
        $system = self::analystSystem()
            . "\n\n你的任务：给直播过程中检测到的异常事件做归因，并给出可执行的应对动作。\n"
            . "要求：\n"
            . "1. 每条异常给定一个最可能的原因假设（要结合该时段的在线人数、成交额等前后数据）。\n"
            . "2. 原因假设只能基于上下文；数据不足以判断时，明确写「数据不足，需人工核对」。\n"
            . "3. 应对动作必须是运营当晚或下一场就能执行的具体操作，不要「加强运营」这类空话。\n"
            . "4. 严格输出 JSON，不要 Markdown 代码块，结构如下：\n"
            . '{"items":[{"event_id":整数,"title":"异常标题","cause":"原因假设","action":"应对动作"}]}'
            . "\n5. 事件数量与输入一致，按异常严重程度排序；不做用户级画像；全部中文。";

        $context = self::render($ctx, 5000);
        $events = self::anomalyLines((array) ($ctx['anomalies'] ?? []));
        $user = "【这场直播的上下文数据（JSON）】\n" . $context . "\n\n"
            . "【待归因的异常事件】\n" . ($events !== '' ? $events : "（未检出显著异常）")
            . "\n\n请对上述事件逐一给出原因假设与应对动作，严格按 JSON 输出。";

        return ['system' => $system, 'user' => $user];
    }

    /** 分析师人设（三套 prompt 共用） */
    private static function analystSystem(): string
    {
        return '你是一位有 8 年经验的资深直播运营分析师，长期负责抖音、快手电商直播间的复盘与投放优化。'
            . '你擅长从在线人数曲线、成交额节奏、互动与转化数据里找出「哪一分钟发生了什么」，'
            . '并把发现翻译成主播和运营当晚就能执行的动作。'
            . '你说话克制、结论先行、只用数据说话，从不用「可能、大概、感觉」代替数字。';
    }

    /** 不同风格的补充指令 */
    private static function styleHint(string $style): string
    {
        return match ($style) {
            'brief'  => '7. 风格：极简版，stage_analysis 只给 3 段，每条描述不超过 40 字。',
            'detail' => '7. 风格：深度版，stage_analysis 给 5 段，highlights 与 risks 每类给 4 条，detail 写清「数据现象 → 可能原因」。',
            default  => '7. 风格：标准版，重点讲清阶段节奏与峰谷成因。',
        };
    }

    /**
     * 把上下文渲染成紧凑 JSON 文本，并保证不超过 $budget 字符。
     * 兼容两种输入：ContextBuilder::build 的原始结构，以及 compact() 之后的结构。
     */
    private static function render(array $ctx, int $budget): string
    {
        $payload = self::payload($ctx);
        $json = self::encode($payload);
        if (mb_strlen($json, 'UTF-8') <= $budget) {
            return $json;
        }

        $truncated = [];
        // 由「信息密度低」到「信息密度高」逐级裁剪，始终保留 session/derived/峰谷/异常
        $steps = [
            ['相关性', static function (array $p): array {
                $p['correlation'] = ['strong' => array_slice((array) ($p['correlation']['strong'] ?? []), 0, 3)];
                return $p;
            }],
            ['时段分层', static function (array $p): array {
                unset($p['segments']);
                return $p;
            }],
            ['分桶', static function (array $p): array {
                $p['buckets'] = array_values(array_slice((array) ($p['buckets'] ?? []), 0, 8));
                return $p;
            }],
            ['历史场次', static function (array $p): array {
                $p['history'] = array_values(array_slice((array) ($p['history'] ?? []), -5));
                return $p;
            }],
            ['异常事件', static function (array $p): array {
                $p['anomalies'] = array_values(array_slice((array) ($p['anomalies'] ?? []), 0, 5));
                return $p;
            }],
            ['分钟序列', static function (array $p): array {
                $p['series'] = self::thin((array) ($p['series'] ?? []), 40);
                return $p;
            }],
            ['分钟序列', static function (array $p): array {
                $p['series'] = self::thin((array) ($p['series'] ?? []), 20);
                return $p;
            }],
            ['历史场次', static function (array $p): array {
                $p['history'] = array_values(array_slice((array) ($p['history'] ?? []), -2));
                return $p;
            }],
            ['分钟序列', static function (array $p): array {
                $p['series'] = self::thin((array) ($p['series'] ?? []), 8);
                return $p;
            }],
        ];

        foreach ($steps as [$label, $fn]) {
            $json = self::encode($payload);
            if (mb_strlen($json, 'UTF-8') <= $budget) {
                break;
            }
            $payload = $fn($payload);
            if (!in_array($label, $truncated, true)) {
                $truncated[] = $label;
            }
        }

        $json = self::encode($payload);
        // 极端兜底：仍然超长则硬截断，并明确告知模型数据被截断
        if (mb_strlen($json, 'UTF-8') > $budget) {
            $json = mb_substr($json, 0, max(500, $budget - 60), 'UTF-8');
            $truncated[] = '整体';
            $json .= '（数据已截断，请只基于可见内容作答）';
        }
        if ($truncated !== []) {
            $json .= "\n（提示：为控制在上下文长度内，已省略或抽稀部分字段：" . implode('、', array_unique($truncated)) . '）';
        }
        return $json;
    }

    /** 抽取上下文里真正值得给模型看的字段 */
    private static function payload(array $ctx): array
    {
        $session = (array) ($ctx['session'] ?? []);
        $derived = (array) ($ctx['derived'] ?? []);

        $keepSession = [
            'title', 'started_date', 'started_time', 'ended_time', 'duration_min',
            'platform_label', 'room_name', 'anchor_name', 'category', 'source_label',
            'viewers_total', 'uv', 'avg_stay_sec', 'new_followers', 'likes', 'comments',
            'shares', 'order_count', 'gmv', 'click_count', 'conversion_rate', 'click_rate',
        ];
        $s = [];
        foreach ($keepSession as $k) {
            if (array_key_exists($k, $session)) {
                $s[$k] = $session[$k];
            }
        }
        $d = [];
        foreach (self::DERIVED_KEEP as $k) {
            if (array_key_exists($k, $derived)) {
                $d[$k] = $derived[$k];
            }
        }

        $anomalies = [];
        foreach (array_slice((array) ($ctx['anomalies'] ?? []), 0, 8) as $a) {
            $anomalies[] = [
                'time'     => $a['time'] ?? '',
                'minute'   => $a['minute_idx'] ?? 0,
                'metric'   => $a['metric_label'] ?? ($a['metric'] ?? ''),
                'value'    => $a['value'] ?? 0,
                'baseline' => $a['baseline'] ?? 0,
                'z_score'  => $a['z_score'] ?? 0,
                'level'    => $a['level'] ?? 'warn',
            ];
        }

        $history = [];
        foreach (array_slice((array) ($ctx['history'] ?? []), -8) as $h) {
            $history[] = [
                'date'            => mb_substr((string) ($h['started_at'] ?? ''), 0, 10),
                'avg_online'      => $h['avg_online'] ?? 0,
                'peak_online'     => $h['peak_online'] ?? 0,
                'gmv'             => $h['gmv'] ?? 0,
                'order_count'     => $h['order_count'] ?? 0,
                'conversion_rate' => $h['conversion_rate'] ?? 0,
                'avg_stay_sec'    => $h['avg_stay_sec'] ?? 0,
            ];
        }

        $peaks = (array) ($ctx['peaks'] ?? []);
        $out = [
            'session'     => $s,
            'derived'     => $d,
            'peaks'       => [
                'peaks'   => array_slice((array) ($peaks['peaks'] ?? []), 0, 4),
                'valleys' => array_slice((array) ($peaks['valleys'] ?? []), 0, 4),
            ],
            'anomalies'   => $anomalies,
            'history'     => $history,
            'compare'     => (array) ($ctx['compare'] ?? []),
            'forecast'    => (array) ($ctx['forecast'] ?? []),
            'buckets'     => (array) ($ctx['buckets'] ?? []),
            'segments'    => (array) ($ctx['segments'] ?? []),
            'correlation' => (array) ($ctx['correlation'] ?? []),
        ];

        // 分钟序列：原始结构用行数组，已 compact 的结构带 series_header
        $series = (array) ($ctx['series'] ?? []);
        if ($series !== []) {
            $out['series_header'] = $ctx['series_header'] ?? ['minute_idx', 'time', 'online', 'gmv', 'clicks', 'orders', 'comments', 'likes', 'shares'];
            $out['series'] = $series;
        }
        return $out;
    }

    private static function encode(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? '{}' : $json;
    }

    /** 序列抽稀（保留首尾与峰值行） */
    private static function thin(array $rows, int $max): array
    {
        $n = count($rows);
        if ($n <= $max || $max <= 2) {
            return $rows;
        }
        $keep = [];
        $keep[0] = $rows[0];
        $keep[$n - 1] = $rows[$n - 1];
        $step = max(1, (int) floor($n / max(1, $max - 2)));
        for ($i = 0; $i < $n; $i += $step) {
            $keep[$i] = $rows[$i];
            if (count($keep) >= $max) {
                break;
            }
        }
        ksort($keep);
        return array_values($keep);
    }

    /** 异常事件压缩成人类可读的行 */
    private static function anomalyLines(array $anomalies): string
    {
        $lines = [];
        foreach ($anomalies as $a) {
            if (!is_array($a)) {
                continue;
            }
            $lines[] = sprintf(
                '- event_id=%d，%s（第 %d 分钟），%s=%s，基线=%s，z=%s，方向=%s，级别=%s',
                (int) ($a['id'] ?? 0),
                (string) ($a['time'] ?? ''),
                (int) ($a['minute_idx'] ?? 0),
                (string) ($a['metric_label'] ?? ($a['metric'] ?? '')),
                (string) ($a['value'] ?? 0),
                (string) ($a['baseline'] ?? 0),
                (string) ($a['z_score'] ?? 0),
                ((string) ($a['direction'] ?? 'up')) === 'down' ? '下跌' : '上涨',
                (string) ($a['level'] ?? 'warn')
            );
        }
        return implode("\n", $lines);
    }

    /** 安全截断（按字符） */
    private static function clip(string $text, int $max): string
    {
        $text = trim($text);
        return mb_strlen($text, 'UTF-8') > $max ? mb_substr($text, 0, $max, 'UTF-8') . '…' : $text;
    }
}

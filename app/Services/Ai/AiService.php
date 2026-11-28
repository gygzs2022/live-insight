<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Db;
use App\Core\Log;

/**
 * AI 分析服务：对外的统一入口。
 *
 * 三个能力：
 *  summarize()        直播总结（AI 优先，失败/未配置时自动回退离线规则引擎）
 *  chat()             基于本场数据的追问式对话（带最近 10 条上下文）
 *  explainAnomalies() 把异常事件翻译成「原因假设 + 应对动作」
 *
 * 设计原则：
 *  1. 永远返回可展示的结果——AI 不可用不是错误页，而是降级为规则总结（offline=true）。
 *  2. 离线结果同样落库且可缓存（status=done）；只有 AI 调用失败才记 status=failed。
 *  3. 日志不写 api_key、不写 prompt 全文（由 AiClient 保证），这里只记字符数与耗时。
 */
final class AiService
{
    /** 缓存有效期（秒） */
    private const CACHE_TTL = 1800;

    /** 测试注入的临时配置（不改变对外签名） */
    private static ?array $configOverride = null;

    /** AI 输出里允许覆盖的 JSON 字段 */
    private const JSON_KEYS = [
        'headline', 'health', 'kpi', 'stage_analysis', 'highlights',
        'risks', 'recommendations', 'next_session', 'compliance_note',
    ];

    /**
     * 注入临时配置（测试用）。传 null 恢复。
     */
    public static function overrideConfig(?array $cfg): void
    {
        self::$configOverride = $cfg;
    }

    /** 当前生效的 AI 配置（配置中心 + 临时覆盖） */
    public static function currentConfig(): array
    {
        $cfg = function_exists('ai_config') ? (array) ai_config() : [];
        if (self::$configOverride !== null) {
            $cfg = array_merge($cfg, self::$configOverride);
        }
        return $cfg;
    }

    // ------------------------------------------------------------------
    // 直播总结
    // ------------------------------------------------------------------

    /**
     * 生成一场直播的总结。
     *
     * @param int    $sessionId 场次 id
     * @param string $style     standard | brief | detail
     * @param bool   $force     true 跳过 30 分钟缓存
     * @param int    $userId    操作人（0 表示系统）
     */
    public static function summarize(int $sessionId, string $style = 'standard', bool $force = false, int $userId = 0): array
    {
        $t0 = microtime(true);
        $ctx = ContextBuilder::build($sessionId);
        $compact = ContextBuilder::compact($ctx, 6000);
        $hash = self::inputHash($compact, $style, $sessionId);
        $cfg = self::currentConfig();

        // 1) 30 分钟内同输入直接复用
        if (!$force) {
            $cached = self::findCachedSummary($sessionId, $hash);
            if ($cached !== null) {
                return [
                    'id'         => (int) $cached['id'],
                    'text'       => (string) $cached['content_text'],
                    'json'       => $cached['json'],
                    'provider'   => (string) $cached['provider'],
                    'model'      => (string) $cached['model'],
                    'offline'    => (string) $cached['provider'] === 'offline',
                    'cached'     => true,
                    'tokens_in'  => (int) $cached['tokens_in'],
                    'tokens_out' => (int) $cached['tokens_out'],
                    'latency_ms' => (int) $cached['latency_ms'],
                    'status'     => (string) $cached['status'],
                    'error'      => '',
                ];
            }
        }

        // 2) 先算一份离线总结作为保底（AI 结果会覆盖它）
        $baseJson = RuleSummary::build($compact);
        $client = new AiClient($cfg);

        $json = $baseJson;
        $provider = 'offline';
        $model = 'rule-engine';
        $tokensIn = 0;
        $tokensOut = 0;
        $latency = 0;
        $status = 'done';
        $error = '';

        if ($client->available()) {
            $prompt = PromptBuilder::summarize($compact, $style);
            $resp = $client->chat(
                [
                    ['role' => 'system', 'content' => $prompt['system']],
                    ['role' => 'user', 'content' => $prompt['user']],
                ],
                ['json' => true, 'session_id' => $sessionId]
            );
            $latency = (int) ($resp['latency_ms'] ?? 0);
            $tokensIn = (int) ($resp['tokens_in'] ?? 0);
            $tokensOut = (int) ($resp['tokens_out'] ?? 0);

            if (!empty($resp['ok'])) {
                $parsed = self::decodeJson((string) ($resp['content'] ?? ''));
                if ($parsed !== null) {
                    $json = self::normalize($parsed, $baseJson);
                    $provider = $client->provider();
                    $model = $client->model();
                    $status = 'done';
                } else {
                    $error = 'AI 返回内容不是合法 JSON，已回退离线规则总结';
                    $status = 'failed';
                    Log::warn('AI 总结 JSON 解析失败，回退规则总结', [
                        'session_id' => $sessionId,
                        'provider'   => $client->provider(),
                        'model'      => $client->model(),
                        'chars'      => mb_strlen((string) ($resp['content'] ?? ''), 'UTF-8'),
                    ]);
                }
            } else {
                $error = (string) ($resp['error'] ?? 'AI 调用失败');
                $status = 'failed';
                Log::warn('AI 总结调用失败，回退规则总结', [
                    'session_id' => $sessionId,
                    'error'      => $error,
                    'latency_ms' => $latency,
                ]);
            }
        } else {
            Log::info('AI 未配置可用 Key，使用离线规则总结', ['session_id' => $sessionId]);
        }

        $text = RuleSummary::render($json, $compact);
        $id = self::saveSummary($sessionId, $provider, $model, $style, $status, $text, $json, $hash,
            $tokensIn, $tokensOut, $latency, $userId, $error);

        Log::info('直播总结完成', [
            'session_id' => $sessionId,
            'provider'   => $provider,
            'status'     => $status,
            'offline'    => $provider === 'offline',
            'chars'      => mb_strlen($text, 'UTF-8'),
            'latency_ms' => $latency,
            'elapsed_ms' => (int) round((microtime(true) - $t0) * 1000),
        ]);

        return [
            'id'         => $id,
            'text'       => $text,
            'json'       => $json,
            'provider'   => $provider,
            'model'      => $model,
            'offline'    => $provider === 'offline',
            'cached'     => false,
            'tokens_in'  => $tokensIn,
            'tokens_out' => $tokensOut,
            'latency_ms' => $latency,
            'status'     => $status,
            'error'      => $error,
        ];
    }

    // ------------------------------------------------------------------
    // 追问对话
    // ------------------------------------------------------------------

    /**
     * 基于本场数据的问答。
     *
     * @param string $conversationId 为空则生成 32 位 hex
     */
    public static function chat(int $sessionId, string $question, string $conversationId = '', int $userId = 0): array
    {
        $question = trim($question);
        if ($question === '') {
            return [
                'ok' => false, 'answer' => '请先输入你想了解的问题。',
                'conversation_id' => $conversationId, 'provider' => 'offline', 'model' => '',
                'tokens_in' => 0, 'tokens_out' => 0, 'offline' => true, 'error' => '问题为空',
            ];
        }

        $ctx = ContextBuilder::build($sessionId);
        $compact = ContextBuilder::compact($ctx, 6000);
        if ($conversationId === '' || !preg_match('/^[0-9a-f]{32}$/i', $conversationId)) {
            $conversationId = bin2hex(random_bytes(16));
        }

        $history = self::loadHistory($conversationId, 10);
        $cfg = self::currentConfig();
        $client = new AiClient($cfg);

        $answer = '';
        $provider = 'offline';
        $model = 'rule-engine';
        $tokensIn = 0;
        $tokensOut = 0;
        $offline = true;
        $error = '';

        if ($client->available()) {
            $prompt = PromptBuilder::chat($compact, $question, $history);
            $resp = $client->chat(
                [
                    ['role' => 'system', 'content' => $prompt['system']],
                    ['role' => 'user', 'content' => $prompt['user']],
                ],
                ['json' => false, 'session_id' => $sessionId]
            );
            $tokensIn = (int) ($resp['tokens_in'] ?? 0);
            $tokensOut = (int) ($resp['tokens_out'] ?? 0);
            if (!empty($resp['ok'])) {
                $text = self::cleanText((string) ($resp['content'] ?? ''), 4000);
                if ($text !== '') {
                    $answer = $text;
                    $provider = $client->provider();
                    $model = $client->model();
                    $offline = false;
                } else {
                    $error = 'AI 返回内容为空';
                }
            } else {
                $error = (string) ($resp['error'] ?? 'AI 调用失败');
            }
        }

        if ($answer === '') {
            // 离线兜底：规则引擎按关键词回答，保证对话永远可用
            $answer = RuleSummary::chatAnswer($compact, $question);
            $provider = 'offline';
            $model = 'rule-engine';
            $offline = true;
        }

        // 落库：user + assistant 两条
        self::saveMessage($conversationId, $sessionId, 'user', $question, 0, $userId);
        self::saveMessage($conversationId, $sessionId, 'assistant', $answer, $tokensOut, $userId);

        Log::info('AI 对话完成', [
            'session_id'      => $sessionId,
            'conversation_id' => $conversationId,
            'provider'        => $provider,
            'offline'         => $offline,
            'question_chars'  => mb_strlen($question, 'UTF-8'),
            'answer_chars'    => mb_strlen($answer, 'UTF-8'),
            'tokens_in'       => $tokensIn,
            'tokens_out'      => $tokensOut,
        ]);

        return [
            'ok'              => true,
            'answer'          => $answer,
            'conversation_id' => $conversationId,
            'provider'        => $provider,
            'model'           => $model,
            'tokens_in'       => $tokensIn,
            'tokens_out'      => $tokensOut,
            'offline'         => $offline,
            'error'           => $error,
        ];
    }

    // ------------------------------------------------------------------
    // 异常归因
    // ------------------------------------------------------------------

    /**
     * 异常事件 → 原因假设 + 应对动作清单。
     */
    public static function explainAnomalies(int $sessionId, int $runId = 0, int $userId = 0): array
    {
        $ctx = ContextBuilder::build($sessionId);
        $anomalies = ContextBuilder::loadAnomalies($sessionId, $runId);
        $ctx['anomalies'] = $anomalies;

        if ($anomalies === []) {
            return [
                'ok'       => true,
                'text'     => "## 异常诊断\n\n- 本场未检出显著异常（在线人数与成交额均在正常波动区间）。\n\n> 判定依据：滚动窗口 z-score（σ=2.5）。",
                'items'    => [],
                'provider' => 'offline',
            ];
        }

        $offlineItems = self::offlineAnomalyItems($anomalies, $ctx);
        $items = $offlineItems;
        $provider = 'offline';
        $client = new AiClient(self::currentConfig());

        if ($client->available()) {
            $compact = ContextBuilder::compact($ctx, 6000);
            $prompt = PromptBuilder::anomalies($compact);
            $resp = $client->chat(
                [
                    ['role' => 'system', 'content' => $prompt['system']],
                    ['role' => 'user', 'content' => $prompt['user']],
                ],
                ['json' => true, 'session_id' => $sessionId]
            );
            if (!empty($resp['ok'])) {
                $parsed = self::decodeJson((string) ($resp['content'] ?? ''));
                $aiItems = is_array($parsed) ? ($parsed['items'] ?? null) : null;
                if (is_array($aiItems) && $aiItems !== []) {
                    $items = self::normalizeAnomalyItems($aiItems, $offlineItems);
                    $provider = $client->provider();
                } else {
                    Log::warn('异常归因 JSON 不合法，使用规则归因', ['session_id' => $sessionId]);
                }
            } else {
                Log::warn('异常归因调用失败，使用规则归因', [
                    'session_id' => $sessionId,
                    'error'      => (string) ($resp['error'] ?? ''),
                ]);
            }
        }

        $text = self::renderAnomalies($items, $provider);

        Log::info('异常归因完成', [
            'session_id' => $sessionId,
            'run_id'     => $runId,
            'provider'   => $provider,
            'events'     => count($anomalies),
            'items'      => count($items),
        ]);

        return ['ok' => true, 'text' => $text, 'items' => $items, 'provider' => $provider];
    }

    // ------------------------------------------------------------------
    // AI 结果规范化（缺字段一律用规则结果补齐，绝不让前端拿到残缺结构）
    // ------------------------------------------------------------------

    private static function normalize(array $ai, array $base): array
    {
        $out = $base;

        $headline = self::cleanText((string) ($ai['headline'] ?? ''), 60);
        if ($headline !== '') {
            $out['headline'] = $headline;
        }

        if (isset($ai['health']) && is_array($ai['health'])) {
            $score = isset($ai['health']['score']) ? (int) round((float) $ai['health']['score']) : (int) $base['health']['score'];
            $out['health']['score'] = max(0, min(100, $score));
            $level = (string) ($ai['health']['level'] ?? '');
            if (in_array($level, ['优', '良', '一般', '警示'], true)) {
                $out['health']['level'] = $level;
            }
        }

        if (isset($ai['kpi']) && is_array($ai['kpi'])) {
            $kpis = [];
            foreach (array_slice($ai['kpi'], 0, 6) as $k) {
                if (!is_array($k)) {
                    continue;
                }
                $label = self::cleanText((string) ($k['label'] ?? ''), 20);
                if ($label === '') {
                    continue;
                }
                $tone = (string) ($k['tone'] ?? 'flat');
                $kpis[] = [
                    'label' => $label,
                    'value' => self::cleanText((string) ($k['value'] ?? ''), 30),
                    'delta' => self::cleanText((string) ($k['delta'] ?? ''), 30),
                    'tone'  => in_array($tone, ['up', 'down', 'flat'], true) ? $tone : 'flat',
                ];
            }
            // 少于 5 条说明模型漏字段，直接用规则版 6 张卡
            if (count($kpis) >= 5) {
                $out['kpi'] = $kpis;
            }
        }

        if (isset($ai['stage_analysis']) && is_array($ai['stage_analysis'])) {
            $stages = [];
            foreach (array_slice($ai['stage_analysis'], 0, 5) as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $summary = self::cleanText((string) ($s['summary'] ?? ''), 300);
                if ($summary === '') {
                    continue;
                }
                $verdict = (string) ($s['verdict'] ?? 'warn');
                $stages[] = [
                    'stage'       => self::cleanText((string) ($s['stage'] ?? '阶段'), 20),
                    'minute_from' => (int) ($s['minute_from'] ?? 0),
                    'minute_to'   => (int) ($s['minute_to'] ?? 0),
                    'summary'     => $summary,
                    'verdict'     => in_array($verdict, ['good', 'warn', 'bad'], true) ? $verdict : 'warn',
                ];
            }
            if ($stages !== []) {
                $out['stage_analysis'] = $stages;
            }
        }

        if (isset($ai['highlights']) && is_array($ai['highlights'])) {
            $hl = [];
            foreach (array_slice($ai['highlights'], 0, 4) as $h) {
                if (!is_array($h)) {
                    continue;
                }
                $title = self::cleanText((string) ($h['title'] ?? ''), 30);
                $detail = self::cleanText((string) ($h['detail'] ?? ''), 300);
                if ($title === '' || $detail === '') {
                    continue;
                }
                $hl[] = [
                    'title'    => $title,
                    'detail'   => $detail,
                    'evidence' => self::cleanText((string) ($h['evidence'] ?? ''), 120),
                ];
            }
            if ($hl !== []) {
                $out['highlights'] = $hl;
            }
        }

        if (isset($ai['risks']) && is_array($ai['risks'])) {
            $risks = [];
            foreach (array_slice($ai['risks'], 0, 4) as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $title = self::cleanText((string) ($r['title'] ?? ''), 30);
                $detail = self::cleanText((string) ($r['detail'] ?? ''), 300);
                if ($title === '' || $detail === '') {
                    continue;
                }
                $level = (string) ($r['level'] ?? 'mid');
                $risks[] = [
                    'title'    => $title,
                    'detail'   => $detail,
                    'level'    => in_array($level, ['high', 'mid', 'low'], true) ? $level : 'mid',
                    'evidence' => self::cleanText((string) ($r['evidence'] ?? ''), 120),
                ];
            }
            if ($risks !== []) {
                $out['risks'] = $risks;
            }
        }

        if (isset($ai['recommendations']) && is_array($ai['recommendations'])) {
            $recs = [];
            foreach (array_slice($ai['recommendations'], 0, 6) as $rec) {
                if (!is_array($rec)) {
                    continue;
                }
                $action = self::cleanText((string) ($rec['action'] ?? ''), 60);
                if ($action === '') {
                    continue;
                }
                $owner = (string) ($rec['owner'] ?? '运营');
                $recs[] = [
                    'action'   => $action,
                    'reason'   => self::cleanText((string) ($rec['reason'] ?? ''), 200),
                    'expected' => self::cleanText((string) ($rec['expected'] ?? ''), 120),
                    'owner'    => in_array($owner, ['运营', '主播', '投流'], true) ? $owner : '运营',
                ];
            }
            if (count($recs) >= 4) {
                $out['recommendations'] = $recs;
            } elseif ($recs !== []) {
                // 不足 4 条时保留 AI 的，再用规则建议补齐
                $seen = array_column($recs, 'action');
                foreach ((array) $base['recommendations'] as $fallback) {
                    if (count($recs) >= 4) {
                        break;
                    }
                    if (in_array((string) ($fallback['action'] ?? ''), $seen, true)) {
                        continue;
                    }
                    $recs[] = $fallback;
                }
                $out['recommendations'] = $recs;
            }
        }

        if (isset($ai['next_session']) && is_array($ai['next_session'])) {
            $pred = (int) round((float) ($ai['next_session']['pred_online'] ?? 0));
            $confidence = (string) ($ai['next_session']['confidence'] ?? '低');
            $out['next_session'] = [
                'pred_online' => max(0, $pred),
                'confidence'  => in_array($confidence, ['高', '中', '低'], true) ? $confidence : '低',
                'note'        => self::cleanText((string) ($ai['next_session']['note'] ?? ''), 200),
            ];
        }

        $note = self::cleanText((string) ($ai['compliance_note'] ?? ''), 200);
        if ($note !== '') {
            $out['compliance_note'] = $note;
        }

        // 只输出契约字段，避免 AI 多写的键污染前端
        $final = [];
        foreach (self::JSON_KEYS as $key) {
            $final[$key] = $out[$key] ?? $base[$key] ?? null;
        }
        return $final;
    }

    /** 规范化异常归因条目；AI 漏项用规则结果补齐 */
    private static function normalizeAnomalyItems(array $aiItems, array $fallback): array
    {
        $byId = [];
        foreach ($fallback as $item) {
            $byId[(int) $item['event_id']] = $item;
        }
        $out = [];
        foreach (array_slice($aiItems, 0, 8) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $eventId = (int) ($raw['event_id'] ?? 0);
            $title = self::cleanText((string) ($raw['title'] ?? ''), 60);
            $cause = self::cleanText((string) ($raw['cause'] ?? ''), 300);
            $action = self::cleanText((string) ($raw['action'] ?? ''), 300);
            $base = $byId[$eventId] ?? null;
            $out[] = [
                'event_id' => $eventId,
                'title'    => $title !== '' ? $title : (string) ($base['title'] ?? '异常事件'),
                'cause'    => $cause !== '' ? $cause : (string) ($base['cause'] ?? ''),
                'action'   => $action !== '' ? $action : (string) ($base['action'] ?? ''),
            ];
        }
        if ($out === []) {
            return $fallback;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // 规则版异常归因
    // ------------------------------------------------------------------

    /** 用规则把异常事件翻译成原因假设 + 应对动作（无 AI 时的完整答案） */
    private static function offlineAnomalyItems(array $anomalies, array $ctx): array
    {
        $d = (array) ($ctx['derived'] ?? []);
        $peak = (int) ($d['peak_online'] ?? 0);
        $items = [];

        foreach ($anomalies as $a) {
            if (!is_array($a)) {
                continue;
            }
            $metric = (string) ($a['metric'] ?? '');
            $label = (string) ($a['metric_label'] ?? $metric);
            $time = (string) ($a['time'] ?? '');
            $minute = (int) ($a['minute_idx'] ?? 0);
            $value = (float) ($a['value'] ?? 0);
            $baseline = (float) ($a['baseline'] ?? 0);
            $z = (float) ($a['z_score'] ?? 0);
            $down = ((string) ($a['direction'] ?? 'up')) === 'down';

            $title = sprintf('%s %s（第 %d 分钟 %s）', $label, $down ? '异常下跌' : '异常冲高', $minute, $time);

            if ($metric === 'online_viewers' || $metric === 'online') {
                if ($down) {
                    $cause = '在线人数从基线 ' . number_format($baseline) . ' 人跌到 ' . number_format($value)
                        . ' 人（偏离 ' . round($z, 1) . 'σ），最常见的原因是投流断档、换品空档或主播离场导致自然流量流失。';
                    $action = '回看 ' . $time . ' 前后的投流计划与换品节点；换品压缩到 30 秒内并保持口播不断档，必要时补一档小额投流托住在线。';
                } else {
                    $cause = '在线人数从基线 ' . number_format($baseline) . ' 人冲到 ' . number_format($value)
                        . ' 人（偏离 ' . round($z, 1) . 'σ），通常是投流放量或短视频带来的一波自然流量。';
                    $action = '立刻把主推款和逼单话术前置到这一波流量上，并派人在评论区做转化承接，避免只涨人气不涨成交。';
                }
            } elseif ($metric === 'gmv') {
                if ($down) {
                    $cause = '成交额从基线 ' . number_format($baseline) . ' 元跌到 ' . number_format($value)
                        . ' 元，多为前期爆单透支了需求或换品导致成交断档。';
                    $action = '该时段后补一轮低价引流款重启人气，并把高客单主推款放到下一波在线高峰再讲。';
                } else {
                    $cause = '成交额从基线 ' . number_format($baseline) . ' 元冲到 ' . number_format($value)
                        . ' 元，说明该时段的价格机制或话术转化效率明显高于常态。';
                    $action = '把这一段的话术与价格机制固化成模板，在本场剩余时间与下一场重复使用。';
                }
            } else {
                $cause = $label . '在 ' . $time . ' 出现异常波动（基线 ' . number_format($baseline)
                    . '，实际 ' . number_format($value) . '，偏离 ' . round($z, 1) . 'σ）。';
                $action = '核对该时段的商品讲解与互动动作，确认是运营动作带来的还是数据采集异常。';
            }

            // 如果异常刚好落在全场峰值附近，补一句上下文
            if ($peak > 0 && $value > 0 && abs($value - $peak) / $peak < 0.05 && !$down) {
                $cause .= '（该点与全场峰值 ' . number_format($peak) . ' 人基本重合。）';
            }

            $items[] = [
                'event_id' => (int) ($a['id'] ?? 0),
                'title'    => $title,
                'cause'    => $cause,
                'action'   => $action,
            ];
        }

        return $items;
    }

    /** 异常清单 Markdown（可直接上页面） */
    private static function renderAnomalies(array $items, string $provider): string
    {
        $lines = ['## 异常诊断', ''];
        foreach ($items as $item) {
            $lines[] = '- **' . (string) ($item['title'] ?? '异常事件') . '**'
                . '：原因假设——' . (string) ($item['cause'] ?? '数据不足')
                . '；应对动作——' . (string) ($item['action'] ?? '数据不足');
        }
        $lines[] = '';
        $lines[] = '> ' . ($provider === 'offline'
            ? '本清单由内置规则基于本场真实数据生成（未配置可用 AI Key）。'
            : '本清单由 AI 结合本场真实数据生成，已做合规校验。');
        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------
    // 缓存 / 落库 / 工具
    // ------------------------------------------------------------------

    /** 上下文指纹：同样输入 30 分钟内复用，换了风格或数据变化就重算 */
    private static function inputHash(array $compact, string $style, int $sessionId): string
    {
        unset($compact['meta']);
        $json = json_encode($compact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return sha1(($json === false ? '' : $json) . '|' . $style . '|' . $sessionId);
    }

    /** 查 30 分钟内的可用缓存（只认 status=done，失败的总结不会被复用） */
    private static function findCachedSummary(int $sessionId, string $hash): ?array
    {
        try {
            if (!Db::tableExists('ai_summary')) {
                return null;
            }
            $row = Db::one(
                'SELECT id, provider, model, content_text, content_json, tokens_in, tokens_out, latency_ms, status
                 FROM ai_summary
                 WHERE session_id = ? AND input_hash = ? AND status = \'done\'
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ' . self::CACHE_TTL . ' SECOND)
                 ORDER BY id DESC LIMIT 1',
                [$sessionId, $hash]
            );
        } catch (\Throwable $e) {
            Log::warn('查询总结缓存失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            return null;
        }
        if ($row === null) {
            return null;
        }
        $json = json_decode((string) ($row['content_json'] ?? ''), true);
        if (!is_array($json)) {
            return null;
        }
        unset($json['_error']);
        $row['json'] = $json;
        return $row;
    }

    /** 写 ai_summary；失败不抛异常（总结已经生成，不能因落库失败而让页面报错） */
    private static function saveSummary(
        int $sessionId,
        string $provider,
        string $model,
        string $style,
        string $status,
        string $text,
        array $json,
        string $hash,
        int $tokensIn,
        int $tokensOut,
        int $latency,
        int $userId,
        string $error
    ): int {
        if ($error !== '') {
            // ai_summary 没有 error 列，失败原因寄存到 content_json._error
            $json['_error'] = $error;
        }
        try {
            if (!Db::tableExists('ai_summary')) {
                return 0;
            }
            return Db::insert('ai_summary', [
                'session_id'   => $sessionId,
                'provider'     => mb_substr($provider, 0, 32),
                'model'        => mb_substr($model, 0, 64),
                'style'        => mb_substr($style, 0, 32),
                'status'       => $status,
                'content_text' => $text,
                'content_json' => json_encode($json, JSON_UNESCAPED_UNICODE),
                'input_hash'   => $hash,
                'tokens_in'    => $tokensIn,
                'tokens_out'   => $tokensOut,
                'latency_ms'   => $latency,
                'user_id'      => $userId,
                'created_at'   => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warn('写入总结失败', ['session_id' => $sessionId, 'error' => $e->getMessage()]);
            return 0;
        }
    }

    /** 读取会话最近 N 条消息（升序） */
    private static function loadHistory(string $conversationId, int $limit): array
    {
        try {
            if (!Db::tableExists('ai_message')) {
                return [];
            }
            $rows = Db::all(
                'SELECT role, content FROM ai_message WHERE conversation_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit),
                [$conversationId]
            );
        } catch (\Throwable $e) {
            Log::warn('读取对话历史失败', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
            return [];
        }
        $out = [];
        foreach (array_reverse($rows) as $r) {
            $out[] = [
                'role'    => (string) ($r['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user',
                'content' => (string) ($r['content'] ?? ''),
            ];
        }
        return $out;
    }

    /** 写一条对话消息 */
    private static function saveMessage(string $conversationId, int $sessionId, string $role, string $content, int $tokens, int $userId): void
    {
        try {
            if (!Db::tableExists('ai_message')) {
                return;
            }
            Db::insert('ai_message', [
                'conversation_id' => mb_substr($conversationId, 0, 40),
                'session_id'      => $sessionId,
                'role'            => $role,
                'content'         => $content,
                'tokens'          => $tokens,
                'user_id'         => $userId,
                'created_at'      => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warn('写入对话消息失败', [
                'conversation_id' => $conversationId,
                'role'            => $role,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /**
     * 从模型输出里抠出 JSON。
     * 兼容：```json 代码块、前后夹带解释文字、BOM。
     */
    private static function decodeJson(string $content): ?array
    {
        $content = trim(str_replace("\xEF\xBB\xBF", '', $content));
        if ($content === '') {
            return null;
        }
        $direct = json_decode($content, true);
        if (is_array($direct)) {
            return $direct;
        }
        if (preg_match('/```(?:json)?\s*(.+?)```/is', $content, $m)) {
            $inner = json_decode(trim($m[1]), true);
            if (is_array($inner)) {
                return $inner;
            }
        }
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $snippet = substr($content, $start, $end - $start + 1);
            $decoded = json_decode($snippet, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    /** 清理模型文本：去 HTML、去控制字符、限长 */
    private static function cleanText(string $text, int $max): string
    {
        $text = strip_tags($text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if (mb_strlen($text, 'UTF-8') > $max) {
            $text = mb_substr($text, 0, $max, 'UTF-8');
        }
        return $text;
    }
}

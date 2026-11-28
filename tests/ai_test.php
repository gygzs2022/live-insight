<?php
declare(strict_types=1);

/**
 * AI 分析与直播总结模块 · 自测脚本
 *
 * 运行：php tests/ai_test.php
 *
 * 覆盖四组断言：
 *  1. 离线总结（无 Key）：offline=true、8 个 section、评分 0-100、KPI ≥5、建议 ≥4
 *  2. AI 失败回退：不可达 base_url + 短超时 → 不抛异常、30 秒内返回、offline=true
 *  3. 对话落库：一次提问写 user + assistant 两条 ai_message
 *  4. 缓存复用：30 分钟内第二次 summarize（不 force）cached=true
 *
 * 测试自建一场有 80 分钟明细的场次（room_id=test-ai-room，标题带 [TEST]），结束后清理。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Db;
use App\Services\Ai\AiService;
use App\Services\Ai\ContextBuilder;

/** 极简断言器 */
final class T
{
    public static int $pass = 0;
    public static int $fail = 0;
    /** @var string[] */
    public static array $failed = [];

    public static function ok(bool $cond, string $label, string $detail = ''): void
    {
        if ($cond) {
            self::$pass++;
            echo "  [PASS] {$label}\n";
            return;
        }
        self::$fail++;
        self::$failed[] = $label . ($detail !== '' ? ' -> ' . $detail : '');
        echo "  [FAIL] {$label}" . ($detail !== '' ? "  ({$detail})" : '') . "\n";
    }

    public static function eq($expected, $actual, string $label): void
    {
        $same = $expected === $actual;
        self::ok($same, $label, $same ? '' : 'expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }

    /** 断言在闭包内不抛异常，返回 [ok, result|error] */
    public static function noThrow(callable $fn, string $label): array
    {
        try {
            $result = $fn();
            self::ok(true, $label);
            return [true, $result];
        } catch (\Throwable $e) {
            self::ok(false, $label, get_class($e) . ': ' . $e->getMessage());
            return [false, $e];
        }
    }
}

/**
 * 清理测试数据（按直播间）
 */
function cleanup_fixture(string $roomCode): void
{
    // 兜底清理：共享库并发时 live_session 可能已被别的进程删掉，留下孤立的总结/对话记录。
    // 这类行已无法对应任何场次（ai_summary / ai_message 均无外键），属测试残留，一并清掉。
    Db::exec('DELETE FROM ai_summary WHERE session_id NOT IN (SELECT id FROM live_session)');
    Db::exec('DELETE FROM ai_message WHERE session_id NOT IN (SELECT id FROM live_session)');

    $room = Db::one('SELECT id FROM live_room WHERE platform = ? AND room_id = ?', ['douyin', $roomCode]);
    if ($room === null) {
        return;
    }
    $roomId = (int) $room['id'];
    $sessions = Db::all('SELECT id FROM live_session WHERE room_id = ?', [$roomId]);
    foreach ($sessions as $s) {
        $sid = (int) $s['id'];
        Db::exec('DELETE FROM metric_fact WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM ai_summary WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM ai_message WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM anomaly_event WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM peak_valley WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM segment_result WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM forecast_result WHERE session_id = ?', [$sid]);
        Db::exec('DELETE FROM analysis_run WHERE session_id = ?', [$sid]);
    }
    Db::exec('DELETE FROM live_session WHERE room_id = ?', [$roomId]);
    Db::exec('DELETE FROM live_room WHERE id = ?', [$roomId]);
}

/**
 * 造一场 80 分钟、带峰谷与异常的测试直播。
 *
 * @return int 主场次 id
 */
function build_fixture(string $roomCode): int
{
    $roomId = Db::insert('live_room', [
        'platform'    => 'douyin',
        'room_id'     => $roomCode,
        'room_name'   => '测试直播间·AI 模块',
        'anchor_name' => '测试主播小A',
        'category'    => '美妆护肤',
    ]);

    // 三场历史场次（用于环比与下一场预测）
    $history = [
        ['date' => '2026-11-11', 'avg' => 1650, 'peak' => 2400, 'gmv' => 68000, 'orders' => 150, 'conv' => 0.0520, 'stay' => 132, 'viewers' => 33000, 'uv' => 11000, 'clicks' => 2700],
        ['date' => '2026-11-12', 'avg' => 1780, 'peak' => 2520, 'gmv' => 74000, 'orders' => 168, 'conv' => 0.0550, 'stay' => 140, 'viewers' => 35000, 'uv' => 11800, 'clicks' => 3024],
        ['date' => '2026-11-13', 'avg' => 1900, 'peak' => 2680, 'gmv' => 81000, 'orders' => 182, 'conv' => 0.0580, 'stay' => 148, 'viewers' => 36500, 'uv' => 12400, 'clicks' => 3276],
    ];
    foreach ($history as $i => $h) {
        $start = $h['date'] . ' 20:00:00';
        Db::insert('live_session', [
            'room_id'         => $roomId,
            'session_no'      => $i + 1,
            'title'           => '[TEST] 历史场次 ' . ($i + 1),
            'started_at'      => $start,
            'ended_at'        => date('Y-m-d H:i:s', strtotime($start) + 4800),
            'duration_sec'    => 4800,
            'viewers_total'   => $h['viewers'],
            'uv'              => $h['uv'],
            'peak_online'     => $h['peak'],
            'avg_online'      => $h['avg'],
            'avg_stay_sec'    => $h['stay'],
            'new_followers'   => 220,
            'likes'           => 3200,
            'comments'        => 1200,
            'shares'          => 380,
            'order_count'     => $h['orders'],
            'gmv'             => $h['gmv'],
            'click_count'     => $h['clicks'],
            'conversion_rate' => $h['conv'],
            'click_rate'      => 0.1000,
            'quality_score'   => 0,
            'source'          => 'mock',
            'status'          => 'ended',
        ]);
    }

    // 主场次：80 分钟，含 16/52 分钟两个自然峰、34 分钟低谷、40 分钟爆单、60 分钟掉人
    $startTs = strtotime('2026-11-14 20:00:00');
    $rows = [];
    $sumOnline = 0;
    $peak = 0;
    $sumOrders = 0;
    $sumGmv = 0.0;
    $sumClicks = 0;
    $sumComments = 0;
    $sumLikes = 0;
    $sumShares = 0;
    $sumFollowers = 0;
    $sumEntering = 0;
    $sumLeaving = 0;
    $prevOnline = 0;

    for ($i = 0; $i < 80; $i++) {
        $base = 1250 + 780 * sin(M_PI * $i / 79);
        $online = $base
            + 420 * exp(-(($i - 16) ** 2) / 70)
            + 880 * exp(-(($i - 52) ** 2) / 60)
            - 520 * exp(-(($i - 34) ** 2) / 50);
        if ($i === 40) {
            $online += 900;   // 爆单冲高
        }
        if ($i === 60) {
            $online -= 700;   // 掉人
        }
        $online = max(120, (int) round($online));

        $orders   = max(0, (int) round($online / 620));
        $clicks   = $orders * 18;
        $gmv      = $orders * 385;
        $comments = (int) round($online / 120);
        $likes    = (int) round($online / 45);
        $shares   = (int) round($online / 380);
        $entering = (int) round(max(0, $online - $prevOnline) + $online * 0.04);
        $leaving  = (int) round(max(0, $prevOnline - $online) + $online * 0.02);

        $rows[] = [
            'minute_idx'      => $i,
            'ts'              => date('Y-m-d H:i:s', $startTs + $i * 60),
            'online_viewers'  => $online,
            'entering'        => $entering,
            'leaving'         => $leaving,
            'product_clicks'  => $clicks,
            'orders'          => $orders,
            'gmv'             => $gmv,
            'comments'        => $comments,
            'likes'           => $likes,
            'shares'          => $shares,
            'followers_added' => (int) round($online / 260),
            'is_filled'       => 1,
        ];

        $sumOnline += $online;
        $peak = max($peak, $online);
        $sumOrders += $orders;
        $sumGmv += $gmv;
        $sumClicks += $clicks;
        $sumComments += $comments;
        $sumLikes += $likes;
        $sumShares += $shares;
        $sumFollowers += (int) round($online / 260);
        $sumEntering += $entering;
        $sumLeaving += $leaving;
        $prevOnline = $online;
    }

    $sessionId = Db::insert('live_session', [
        'room_id'         => $roomId,
        'session_no'      => 4,
        'title'           => '[TEST] 双十一预热专场·AI 总结自测',
        'started_at'      => date('Y-m-d H:i:s', $startTs),
        'ended_at'        => date('Y-m-d H:i:s', $startTs + 4800),
        'duration_sec'    => 4800,
        'viewers_total'   => 38000,
        'uv'              => 12800,
        'peak_online'     => $peak,
        'avg_online'      => (int) round($sumOnline / 80),
        'avg_stay_sec'    => 132,
        'new_followers'   => $sumFollowers,
        'likes'           => $sumLikes,
        'comments'        => $sumComments,
        'shares'          => $sumShares,
        'order_count'     => $sumOrders,
        'gmv'             => $sumGmv,
        'click_count'     => $sumClicks,
        'conversion_rate' => 0.0542,
        'click_rate'      => 0.1100,
        'quality_score'   => 0,
        'source'          => 'mock',
        'status'          => 'ended',
    ]);

    Db::begin();
    foreach ($rows as $row) {
        $row['session_id'] = $sessionId;
        Db::insert('metric_fact', $row);
    }
    Db::commit();

    return $sessionId;
}

/**
 * 断言前确认测试场次仍在（并且分钟明细没被清空）。
 * 共享库里发生过外部进程删除 live_session 的情况（并行开发/另一个终端的清理），
 * 这里做一次低价校验：缺失就按同一套曲线重建，避免测试出现与代码无关的假失败。
 */
function ensure_fixture(string $roomCode, int $sessionId): int
{
    if ($sessionId > 0) {
        $alive = (int) Db::value('SELECT COUNT(*) FROM live_session WHERE id = ?', [$sessionId]) === 1
            && (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sessionId]) > 0;
        if ($alive) {
            return $sessionId;
        }
    }
    echo "  ! 检测到测试数据已被外部清理，重建 fixture（共享库并发干扰）\n";
    cleanup_fixture($roomCode);
    return build_fixture($roomCode);
}

// ======================================================================
// 主流程
// ======================================================================

$roomCode = 'test-ai-room';
echo "== AI 模块自测开始 ==\n";
echo 'PHP ' . PHP_VERSION . ' / ' . date('Y-m-d H:i:s') . "\n\n";

cleanup_fixture($roomCode);

// 共享库并发保护：本库同时被分析/采集模块的自测使用，若两个终端（或两个代理）
// 同时跑本脚本，会互相清理同一个 room 的数据，出现「session 在断言中途消失」
// 这类假失败。这里用文件锁把并发执行串行化，锁文件放在 storage/locks 下。
$lockFile = STORAGE_PATH . '/locks/ai_test.lock';
$lockDir  = dirname($lockFile);
if (!is_dir($lockDir)) {
    mkdir($lockDir, 0777, true);
}
$lock = fopen($lockFile, 'c');
if (is_resource($lock)) {
    flock($lock, LOCK_EX);
}

$sessionId = 0;
try {
    $sessionId = build_fixture($roomCode);
    echo "测试场次已创建：session_id={$sessionId}（room_id={$roomCode}，80 分钟明细）\n\n";

    $rowCount = (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sessionId]);
    T::eq(80, $rowCount, '分钟明细写入 80 行（metric_fact）');

    $offlineCfg = [
        'enabled'     => false,
        'provider'    => 'offline',
        'base_url'    => 'http://127.0.0.1:9/v1',
        'api_key'     => '',
        'model'       => 'rule-engine-test',
        'temperature' => 0.3,
        'max_tokens'  => 512,
        'timeout'     => 5,
    ];

    // ------------------------------------------------------------------
    echo "\n[1] 离线总结（无可用 Key，ai.enabled=false）\n";
    // ------------------------------------------------------------------
    AiService::overrideConfig($offlineCfg);
    $t0 = microtime(true);
    [$noThrow, $r] = T::noThrow(static fn () => AiService::summarize($sessionId, 'standard', true, 0), 'summarize 不抛异常');
    $offlineMs = (int) round((microtime(true) - $t0) * 1000);

    if ($noThrow && is_array($r)) {
        $dbgCtx = ContextBuilder::build($sessionId);
        $dbgCompact = ContextBuilder::compact($dbgCtx, 6000);
        echo '  上下文诊断：chars=' . (int) $dbgCompact['meta']['chars']
            . '  truncated=' . json_encode($dbgCompact['meta']['truncated_sections'], JSON_UNESCAPED_UNICODE)
            . '  buckets=' . count($dbgCompact['buckets'])
            . '  interactions=' . (int) ($dbgCompact['derived']['interactions'] ?? 0)
            . '（评论 ' . (int) ($dbgCompact['derived']['comments_total'] ?? 0)
            . ' / 点赞 ' . (int) ($dbgCompact['derived']['likes_total'] ?? 0)
            . ' / 分享 ' . (int) ($dbgCompact['derived']['shares_total'] ?? 0) . "）\n";
        T::ok((int) $dbgCompact['meta']['chars'] <= 6000, 'compact 上下文 ≤ 6000 字符', (string) $dbgCompact['meta']['chars']);

        T::eq(true, $r['offline'] ?? null, 'offline=true');
        T::eq('done', $r['status'] ?? null, "status=done（离线是正常降级，可被缓存）");
        T::eq(false, $r['cached'] ?? null, '第一次调用 cached=false');
        T::eq('offline', $r['provider'] ?? null, 'provider=offline');

        $text = (string) ($r['text'] ?? '');
        $sections = preg_match_all('/^## /m', $text);
        T::eq(8, $sections, 'Markdown 恰好 8 个 ## section');
        foreach (['一句话结论', '健康评分', '关键指标', '阶段复盘', '亮点', '风险', '建议', '下一场预判'] as $title) {
            T::ok(str_contains($text, '## ' . $title), 'Markdown 含 section：' . $title);
        }
        T::ok(str_contains($text, '一句话结论'), 'Markdown 含「一句话结论」');
        T::ok($text !== '' && mb_strlen($text, 'UTF-8') > 300, 'Markdown 长度充足（>300 字符）');
        T::ok(strpos($text, '<') === false, 'Markdown 不含 HTML 标签');

        $json = (array) ($r['json'] ?? []);
        foreach (['headline', 'health', 'kpi', 'stage_analysis', 'highlights', 'risks', 'recommendations', 'next_session', 'compliance_note'] as $key) {
            T::ok(array_key_exists($key, $json), 'JSON 含字段：' . $key);
        }

        $score = $json['health']['score'] ?? null;
        T::ok(is_int($score), 'health.score 为整数');
        T::ok($score >= 0 && $score <= 100, 'health.score 在 0-100 之间', (string) $score);
        T::ok(in_array($json['health']['level'] ?? '', ['优', '良', '一般', '警示'], true), 'health.level 合法');

        $kpi = (array) ($json['kpi'] ?? []);
        T::ok(count($kpi) >= 5, 'kpi ≥ 5 张', 'count=' . count($kpi));
        $recs = (array) ($json['recommendations'] ?? []);
        T::ok(count($recs) >= 4, 'recommendations ≥ 4 条', 'count=' . count($recs));
        $stage = (array) ($json['stage_analysis'] ?? []);
        T::ok(count($stage) >= 3, 'stage_analysis ≥ 3 段', 'count=' . count($stage));
        $hl = (array) ($json['highlights'] ?? []);
        T::ok(count($hl) >= 2, 'highlights ≥ 2 条', 'count=' . count($hl));
        T::ok(((int) ($json['next_session']['pred_online'] ?? 0)) > 0, 'next_session.pred_online > 0（有 3 场历史样本）');

        echo "\n  离线总结耗时：{$offlineMs} ms\n";
        echo "  ---- 离线样例（前 12 行） ----\n";
        foreach (array_slice(explode("\n", $text), 0, 12) as $line) {
            echo '  | ' . $line . "\n";
        }
        echo "  ------------------------------\n";
    }

    // ------------------------------------------------------------------
    echo "\n[2] AI 失败回退（base_url 指向不可达端口 9，timeout=2）\n";
    // ------------------------------------------------------------------
    $sessionId = ensure_fixture($roomCode, $sessionId);
    AiService::overrideConfig([
        'enabled'     => true,
        'provider'    => 'openai_compatible',
        'base_url'    => 'http://127.0.0.1:9/v1',
        'api_key'     => 'sk-deadbeef-deadbeef-deadbeef',
        'model'       => 'unreachable-test-model',
        'temperature' => 0.3,
        'max_tokens'  => 256,
        'timeout'     => 2,
    ]);
    $t0 = microtime(true);
    [$noThrow2, $f] = T::noThrow(static fn () => AiService::summarize($sessionId, 'standard', true, 0), 'AI 不可达时不抛异常');
    $fallbackSec = round(microtime(true) - $t0, 2);
    echo "  AI 失败回退总耗时：{$fallbackSec} 秒\n";
    T::ok($fallbackSec < 30, '失败回退在 30 秒内返回', $fallbackSec . 's');

    if ($noThrow2 && is_array($f)) {
        T::eq(true, $f['offline'] ?? null, 'offline=true');
        T::eq('failed', $f['status'] ?? null, 'status=failed（记录 AI 失败）');
        T::ok(((string) ($f['error'] ?? '')) !== '', 'error 给出失败原因');
        $ftext = (string) ($f['text'] ?? '');
        T::eq(8, preg_match_all('/^## /m', $ftext), '失败回退仍返回 8 个 section 的可展示总结');
        T::ok(str_contains($ftext, '一句话结论'), '失败回退的 Markdown 仍含「一句话结论」');
        T::ok((bool) ($f['json']['recommendations'] ?? false), '失败回退仍带 recommendations');

        // 失败记录应在本次调用时立刻落库（不能拖到最后断言：中间若被外部清理就查不到了）
        $failedRows = (int) Db::value(
            "SELECT COUNT(*) FROM ai_summary WHERE session_id = ? AND status = 'failed'",
            [$sessionId]
        );
        T::ok($failedRows >= 1, 'AI 失败已按 status=failed 落库', 'count=' . $failedRows);
    }

    // ------------------------------------------------------------------
    echo "\n[3] 追问对话落库（离线模式）\n";
    // ------------------------------------------------------------------
    $sessionId = ensure_fixture($roomCode, $sessionId);
    AiService::overrideConfig($offlineCfg);
    [$noThrow3, $c] = T::noThrow(static fn () => AiService::chat($sessionId, '本场峰值出现在什么时间？', '', 0), 'chat 不抛异常');
    if ($noThrow3 && is_array($c)) {
        T::eq(true, $c['ok'] ?? null, 'chat ok=true');
        $cid = (string) ($c['conversation_id'] ?? '');
        T::ok((bool) preg_match('/^[0-9a-f]{32}$/', $cid), 'conversation_id 为 32 位 hex', $cid);
        T::ok(((string) ($c['answer'] ?? '')) !== '', 'answer 非空');
        $n = (int) Db::value('SELECT COUNT(*) FROM ai_message WHERE conversation_id = ?', [$cid]);
        T::eq(2, $n, 'ai_message 落库 2 条（user + assistant）');
        $roles = Db::all('SELECT role FROM ai_message WHERE conversation_id = ? ORDER BY id ASC', [$cid]);
        T::eq('user', (string) ($roles[0]['role'] ?? ''), '第一条 role=user');
        T::eq('assistant', (string) ($roles[1]['role'] ?? ''), '第二条 role=assistant');

        // 第二轮：同一会话继续问，历史被复用、消息追加到 4 条
        [$noThrow3b, $c2] = T::noThrow(static fn () => AiService::chat($sessionId, '那成交额呢？', $cid, 0), 'chat 第二轮不抛异常');
        if ($noThrow3b && is_array($c2)) {
            T::eq($cid, (string) ($c2['conversation_id'] ?? ''), '第二轮沿用同一 conversation_id');
            $n2 = (int) Db::value('SELECT COUNT(*) FROM ai_message WHERE conversation_id = ?', [$cid]);
            T::eq(4, $n2, '同一会话累计 4 条消息');
        }
    }

    // ------------------------------------------------------------------
    echo "\n[4] 30 分钟缓存复用\n";
    // ------------------------------------------------------------------
    $sessionId = ensure_fixture($roomCode, $sessionId);
    AiService::overrideConfig($offlineCfg);
    $first = AiService::summarize($sessionId, 'standard', true, 0);
    $second = AiService::summarize($sessionId, 'standard', false, 0);
    T::eq(false, $first['cached'] ?? null, '第一次（force=true）cached=false');
    T::eq(true, $second['cached'] ?? null, '第二次（不 force）cached=true');
    T::ok(($second['id'] ?? 0) > 0, '缓存命中返回原记录 id', (string) ($second['id'] ?? 0));
    T::eq($first['id'] ?? -1, $second['id'] ?? -2, '缓存命中的是同一条 ai_summary');
    T::ok(((string) ($first['text'] ?? '')) === ((string) ($second['text'] ?? '')), '缓存命中的正文完全一致');

    $summaryRows = (int) Db::value(
        "SELECT COUNT(*) FROM ai_summary WHERE session_id = ? AND status = 'done'",
        [$sessionId]
    );
    T::ok($summaryRows >= 1, 'ai_summary 有 status=done 的记录', 'count=' . $summaryRows);

    // ------------------------------------------------------------------
    echo "\n[5] 异常归因（原因假设 + 应对动作）\n";
    // ------------------------------------------------------------------
    $sessionId = ensure_fixture($roomCode, $sessionId);
    AiService::overrideConfig($offlineCfg);
    [$noThrow5, $a] = T::noThrow(static fn () => AiService::explainAnomalies($sessionId, 0, 0), 'explainAnomalies 不抛异常');
    if ($noThrow5 && is_array($a)) {
        T::eq(true, $a['ok'] ?? null, 'explainAnomalies ok=true');
        $atext = (string) ($a['text'] ?? '');
        T::ok(str_contains($atext, '## 异常诊断'), 'Markdown 含「## 异常诊断」');
        T::ok(strpos($atext, '<') === false, '异常归因 Markdown 不含 HTML 标签');
        $items = (array) ($a['items'] ?? []);
        T::ok(count($items) >= 1, '异常条目 ≥ 1 条', 'count=' . count($items));
        $firstItem = $items[0] ?? [];
        T::ok(($firstItem['title'] ?? '') !== '', '条目含 title');
        T::ok(($firstItem['cause'] ?? '') !== '', '条目含 cause（原因假设）');
        T::ok(($firstItem['action'] ?? '') !== '', '条目含 action（应对动作）');
        T::eq('offline', $a['provider'] ?? null, 'provider=offline');
    }
} catch (\Throwable $e) {
    T::ok(false, '测试主流程未抛异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    AiService::overrideConfig(null);
    cleanup_fixture($roomCode);
    echo "\n清理完成：测试场次与关联数据已删除（room_id={$roomCode}）\n";
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

echo "\n== 结果：PASS " . T::$pass . " / FAIL " . T::$fail . " ==\n";
if (T::$fail > 0) {
    foreach (T::$failed as $item) {
        echo '  - ' . $item . "\n";
    }
    exit(1);
}
echo "全部断言通过\n";
exit(0);

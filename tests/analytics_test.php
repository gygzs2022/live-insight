<?php
declare(strict_types=1);

/**
 * 分析算法层自测脚本（tests/analytics_test.php）
 *
 * 目的：用**自造的独立测试数据**把 app/Services/Analytics 下 12 个类全部跑一遍，
 *       既验证契约返回结构，也验证健壮性（空/单条/全 0/缺档/极大值/k 越界）。
 *
 * 数据：3 个测试直播间（room_id 以 test- 开头），共 23 场：
 *  - test-an{标签}-a：8 场，90~120 分钟，含晚高峰、爆点、掉线、静默段、缺档（7 分钟）、
 *    上游补位占位行（4 分钟）、单点极大值（50 万在线 / 200 万 GMV）；
 *  - test-an{标签}-b：6 场正常场 + 空数据场（0 分钟事实）+ 全 0 场（20 分钟）+ 单条场（1 分钟，ended_at=NULL）；
 *  - test-an{标签}-c：6 场，60~70 分钟，走势较平稳（用于回归降级路径）。
 *
 * 清理：只删除本次运行标签（test-an{标签}-*）的房间及其场次、以及这些场次产生的分析结果；
 *       开始时会先清理上一轮残留（若上次中途崩溃），结束再清一次，绝不碰既有业务数据。
 *
 * 运行：& 'D:\AIreport\runtime\php\php.exe' tests\analytics_test.php
 * 退出码：0=全部通过，1=存在失败，3=环境冲突（别的 agent 的初始化/重置脚本在跑，把测试数据清掉了，
 *         此时结果作废、稍后重跑即可；判定依据是测试事实表行数哨兵，不是算法结果）。
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;
use App\Services\Analytics\Anomaly;
use App\Services\Analytics\Cleaner;
use App\Services\Analytics\Clusterer;
use App\Services\Analytics\Correlation;
use App\Services\Analytics\Features;
use App\Services\Analytics\Forecaster;
use App\Services\Analytics\Funnel;
use App\Services\Analytics\PeakFinder;
use App\Services\Analytics\Regression;
use App\Services\Analytics\Segmenter;
use App\Services\Analytics\Series;
use App\Services\Analytics\Summary;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅支持命令行运行\n");
    exit(1);
}

/**
 * 数据被外部清空的信号。
 * 本项目多个 agent 并行开发，可能有人在跑「重置/灌数」脚本（TRUNCATE + 重建房间），
 * 那会把本测试刚刚造的数据一起清掉。此时不能当成算法失败，而要用独立退出码 3 报告
 * 「本次运行无效，请稍后重跑」，以免把环境冲突误读成代码 bug。
 */
final class TDataLost extends \RuntimeException
{
}

// =====================================================================
// 断言与输出工具
// =====================================================================
$GLOBALS['T'] = ['pass' => 0, 'fail' => 0, 'fails' => []];
$GLOBALS['RUN_IDS'] = [];
$GLOBALS['_rng'] = 1;

function t_ok(bool $cond, string $msg, string $extra = ''): bool
{
    if ($cond) {
        $GLOBALS['T']['pass']++;
        return true;
    }
    $GLOBALS['T']['fail']++;
    $GLOBALS['T']['fails'][] = $msg . ($extra !== '' ? '  [' . $extra . ']' : '');
    return false;
}

/** 断言关联数组包含所有键 */
function t_struct(?array $arr, array $keys, string $label): void
{
    if (!is_array($arr)) {
        t_ok(false, $label . '：返回值不是数组');
        return;
    }
    $missing = array_values(array_diff($keys, array_keys($arr)));
    t_ok($missing === [], $label . '：返回结构完整（缺 ' . count($missing) . ' 个键）', implode(',', $missing));
}

/** 断言是有限数 */
function t_finite($v, string $msg): void
{
    t_ok(is_numeric($v) && is_finite((float) $v), $msg, 'value=' . var_export($v, true));
}

/** 包裹调用：抛异常时记失败并返回 null，避免中断整个测试 */
function t_call(string $label, callable $fn)
{
    try {
        return $fn();
    } catch (\Throwable $e) {
        t_ok(false, $label . '：抛出未捕获异常', get_class($e) . ': ' . $e->getMessage());
        return null;
    }
}

function t_head(string $s): void
{
    echo "\n── " . $s . " " . str_repeat('─', max(0, 60 - mb_strlen($s))) . "\n";
}

function t_note(string $s): void
{
    echo '   ' . $s . "\n";
}

/** 确定性随机数（线性同余，保证每次跑出同一份测试数据） */
function t_rng(int $seed = 0): float
{
    if ($seed !== 0) {
        $GLOBALS['_rng'] = $seed;
    }
    $s = ($GLOBALS['_rng'] * 1103515245 + 12345) & 0x7fffffff;
    $GLOBALS['_rng'] = $s;
    return $s / 2147483647.0;
}

function t_where_in(array $ids): array
{
    return [implode(',', array_fill(0, count($ids), '?')), array_values($ids)];
}

// =====================================================================
// 测试数据生成
// =====================================================================

/**
 * 生成一场直播的分钟事实（可为空数组）。
 * 形状：起步 → 晚高峰驼峰 → 收播回落；叠加爆点/掉线/静默段/缺档/占位行/极大值。
 */
function t_gen_facts(int $duration, array $opt): array
{
    t_rng((int) ($opt['seed'] ?? 1));
    $base = (float) $opt['base'];
    $peakAt = (float) ($opt['peak_at'] ?? 0.62);
    $peakMul = (float) ($opt['peak_mul'] ?? 2.2);
    $price = (float) ($opt['price'] ?? 99);

    $skip = [];
    foreach (($opt['gap'] ?? []) as $g) {
        for ($k = 0; $k < (int) $g[1]; $k++) {
            $skip[(int) $g[0] + $k] = true;
        }
    }
    $placeholder = [];
    foreach (($opt['placeholder'] ?? []) as $g) {
        for ($k = 0; $k < (int) $g[1]; $k++) {
            $placeholder[(int) $g[0] + $k] = true;
        }
    }

    $rows = [];
    for ($m = 0; $m < $duration; $m++) {
        $p = $duration > 1 ? $m / ($duration - 1) : 0.0;
        // 晚高峰驼峰
        $curve = 1.0 + ($peakMul - 1.0) * exp(-pow(($p - $peakAt) / 0.26, 2));
        if ($p > 0.93) {
            $curve *= max(0.4, 1.0 - ($p - 0.93) * 8.0);
        }
        $online = $base * $curve * (0.92 + 0.16 * t_rng());
        // 爆点（短时放量）
        foreach (($opt['spikes'] ?? []) as $sp) {
            if ($m >= (int) $sp[0] && $m < (int) $sp[0] + (int) $sp[1]) {
                $online *= (float) $sp[2];
            }
        }
        // 掉线（骤降）
        foreach (($opt['drop'] ?? []) as $dp) {
            if ($m >= (int) $dp[0] && $m < (int) $dp[0] + (int) $dp[1]) {
                $online *= 0.12;
            }
        }
        // 静默段（几乎无人、零转化）
        $silent = false;
        foreach (($opt['silence'] ?? []) as $sq) {
            if ($m >= (int) $sq[0] && $m < (int) $sq[0] + (int) $sq[1]) {
                $silent = true;
                $online = 2.0 + 3.0 * t_rng();
            }
        }
        // 单点极大值（用于 IQR 裁剪）
        if (isset($opt['extreme']) && $m === (int) $opt['extreme'][0]) {
            $online = (float) $opt['extreme'][1];
        }
        $promo = false;
        foreach (($opt['promo'] ?? []) as $pm) {
            if ($m >= (int) $pm[0] && $m < (int) $pm[0] + (int) $pm[1]) {
                $promo = true;
            }
        }

        $online = max(0, (int) round($online));
        $entering = $silent ? (int) round($online * 0.02) : (int) round($online * (0.05 + 0.05 * t_rng()));
        $leaving = $silent ? (int) round($online * 0.02) : (int) round($online * (0.04 + 0.04 * t_rng()));
        $clicks = $silent ? 0 : (int) round($online * ($promo ? 0.075 : 0.025) * (0.8 + 0.4 * t_rng()));
        $orders = $silent ? 0 : (int) floor($clicks * (0.05 + 0.05 * t_rng()));
        $gmv = (float) ($orders * ($promo ? $price * 2 : $price));
        if (isset($opt['extreme']) && $m === (int) $opt['extreme'][0] && isset($opt['extreme'][2])) {
            $gmv = (float) $opt['extreme'][2];
        }
        $comments = $silent ? 0 : (int) round($online * (0.012 + 0.010 * t_rng()) + ($promo ? $online * 0.010 : 0));
        $likes = $silent ? 0 : (int) round($online * (0.060 + 0.050 * t_rng()));
        $shares = $silent ? 0 : (int) round($online * (0.008 + 0.006 * t_rng()));
        $followers = $silent ? 0 : (int) round($online * (0.004 + 0.004 * t_rng()));

        if (isset($skip[$m])) {
            continue; // 制造 minute_idx 断档，验证 Cleaner 插值
        }
        $isFilled = isset($placeholder[$m]) ? 1 : 0;
        if ($isFilled === 1) {
            // 上游补位占位行：全 0，Cleaner 应把它当缺失重新插值
            $online = $entering = $leaving = $clicks = $orders = $comments = $likes = $shares = $followers = 0;
            $gmv = 0.0;
        }
        $rows[] = [
            'minute_idx'      => $m,
            'online_viewers'  => $online,
            'entering'        => $entering,
            'leaving'         => $leaving,
            'product_clicks'  => $clicks,
            'orders'          => $orders,
            'gmv'             => $gmv,
            'comments'        => $comments,
            'likes'           => $likes,
            'shares'          => $shares,
            'followers_added' => $followers,
            'is_filled'       => $isFilled,
        ];
    }
    return $rows;
}

/** 建一场 live_session + 写入分钟事实 + 回填聚合指标；返回 session_id */
function t_make_session(int $roomId, int $no, string $title, string $startedAt, array $facts, array $opt = []): int
{
    $startTs = strtotime($startedAt);
    if ($startTs === false) {
        $startTs = time();
    }
    $cnt = count($facts);
    $peak = 0;
    $sumOnline = 0;
    $gmv = 0.0;
    $orders = $clicks = $comments = $likes = $shares = $enteringSum = $followers = 0;
    foreach ($facts as $f) {
        $peak = max($peak, (int) $f['online_viewers']);
        $sumOnline += (int) $f['online_viewers'];
        $gmv += (float) $f['gmv'];
        $orders += (int) $f['orders'];
        $clicks += (int) $f['product_clicks'];
        $comments += (int) $f['comments'];
        $likes += (int) $f['likes'];
        $shares += (int) $f['shares'];
        $enteringSum += (int) $f['entering'];
        $followers += (int) $f['followers_added'];
    }
    $avg = $cnt > 0 ? (int) round($sumOnline / $cnt) : 0;
    // 无进入人数（空场次/全 0 场次）时 uv 记 0，避免漏斗退化成非 0 的假数据
    $uv = $enteringSum > 0 ? max(1, (int) round($enteringSum * 0.8)) : 0;
    $duration = (int) ($opt['duration'] ?? max(1, $cnt));

    $id = Db::insert('live_session', [
        'room_id'         => $roomId,
        'session_no'      => $no,
        'title'           => $title,
        'started_at'      => date('Y-m-d H:i:s', $startTs),
        'ended_at'        => !empty($opt['ended_null']) ? null : date('Y-m-d H:i:s', $startTs + $duration * 60),
        'duration_sec'    => $duration * 60,
        'viewers_total'   => $enteringSum,
        'uv'              => $uv,
        'peak_online'     => $peak,
        'avg_online'      => $avg,
        'avg_stay_sec'    => (int) (180 + 120 * t_rng()),
        'new_followers'   => $followers,
        'likes'           => $likes,
        'comments'        => $comments,
        'shares'          => $shares,
        'gift_value'      => 0,
        'order_count'     => $orders,
        'gmv'             => round($gmv, 2),
        'click_count'     => $clicks,
        'conversion_rate' => round($uv > 0 ? $orders / $uv : 0, 4),
        'click_rate'      => round($uv > 0 ? $clicks / $uv : 0, 4),
        'quality_score'   => 0,
        'source'          => 'test',
        'source_ref'      => '[TEST]',
        'status'          => 'ready',
    ]);

    if ($facts !== []) {
        $cols = 14;
        $one = '(' . implode(',', array_fill(0, $cols, '?')) . ')';
        Db::begin();
        try {
            foreach (array_chunk($facts, 200) as $chunk) {
                $place = implode(',', array_fill(0, count($chunk), $one));
                $sql = 'INSERT INTO metric_fact (session_id, minute_idx, ts, online_viewers, entering, leaving,'
                    . ' product_clicks, orders, gmv, comments, likes, shares, followers_added, is_filled)'
                    . ' VALUES ' . $place;
                $params = [];
                foreach ($chunk as $f) {
                    $params[] = $id;
                    $params[] = (int) $f['minute_idx'];
                    $params[] = date('Y-m-d H:i:s', $startTs + (int) $f['minute_idx'] * 60);
                    $params[] = (int) $f['online_viewers'];
                    $params[] = (int) $f['entering'];
                    $params[] = (int) $f['leaving'];
                    $params[] = (int) $f['product_clicks'];
                    $params[] = (int) $f['orders'];
                    $params[] = (float) $f['gmv'];
                    $params[] = (int) $f['comments'];
                    $params[] = (int) $f['likes'];
                    $params[] = (int) $f['shares'];
                    $params[] = (int) $f['followers_added'];
                    $params[] = (int) $f['is_filled'];
                }
                Db::exec($sql, $params);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }
    return $id;
}

// =====================================================================
// 清理（只动 test- 前缀的数据）
// =====================================================================

/**
 * 按**本次运行标签**清理：分析结果 → 事实 → 场次 → 房间。
 *
 * 为什么按 room_id 前缀而不是主键删除：
 * 本项目多个 agent 共用一个库，别人的「重置/灌数」脚本 TRUNCATE 之后 AUTO_INCREMENT 会从头开始，
 * 同一个整数 id 可能已经对应别人新建的房间/场次；按 id 删就会误删别人的数据。
 * 用 `room_id LIKE 'test-an<TAG>%'` 定位，id 怎么复用都只会命中我自己造的那 3 个房间。
 */
function t_purge_tag(string $tag): array
{
    $stat = ['analysis_run' => 0, 'anomaly_event' => 0, 'peak_valley' => 0, 'segment_result' => 0,
             'forecast_result' => 0, 'metric_processed' => 0, 'metric_fact' => 0, 'live_session' => 0,
             'live_room' => 0];
    $like = 'test-an' . $tag . '%';
    $bySessions = ' IN (SELECT id FROM live_session WHERE room_id IN (SELECT id FROM live_room WHERE room_id LIKE ?))';
    $byRooms = ' IN (SELECT id FROM live_room WHERE room_id LIKE ?)';

    Db::begin();
    try {
        foreach (['analysis_run', 'anomaly_event', 'peak_valley', 'segment_result',
                  'metric_processed', 'metric_fact'] as $table) {
            $stat[$table] += Db::exec('DELETE FROM ' . $table . ' WHERE session_id' . $bySessions, [$like]);
        }
        $stat['forecast_result'] += Db::exec('DELETE FROM forecast_result WHERE room_id' . $byRooms, [$like]);
        $stat['live_session'] += Db::exec('DELETE FROM live_session WHERE room_id' . $byRooms, [$like]);
        $stat['live_room'] += Db::exec('DELETE FROM live_room WHERE room_id LIKE ?', [$like]);
        Db::commit();
    } catch (\Throwable $e) {
        Db::rollback();
        t_ok(false, '清理测试数据失败', $e->getMessage());
    }
    return $stat;
}

/**
 * 统计**本次运行**残留的测试数据（清理后应全 0）。
 * 同样按 room_id 前缀定位，不按 test-% 模糊匹配——库里可能有其他 agent 的 test- 数据。
 */
function t_test_residue(string $tag): array
{
    $like = 'test-an' . $tag . '%';
    $rooms = array_map('intval', array_column(
        Db::all('SELECT id FROM live_room WHERE room_id LIKE ?', [$like]),
        'id'
    ));
    $sessions = array_map('intval', array_column(
        Db::all('SELECT id FROM live_session WHERE room_id IN (SELECT id FROM live_room WHERE room_id LIKE ?)', [$like]),
        'id'
    ));
    $ph = $sessions === [] ? null : implode(',', array_fill(0, count($sessions), '?'));
    return [
        'rooms'    => count($rooms),
        'sessions' => count($sessions),
        'facts'    => $ph === null ? 0 : (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id IN (' . $ph . ')', $sessions),
        'runs'     => $ph === null ? 0 : (int) Db::value('SELECT COUNT(*) FROM analysis_run WHERE session_id IN (' . $ph . ')', $sessions),
        'processed' => $ph === null ? 0 : (int) Db::value('SELECT COUNT(*) FROM metric_processed WHERE session_id IN (' . $ph . ')', $sessions),
        'anomaly'  => $ph === null ? 0 : (int) Db::value('SELECT COUNT(*) FROM anomaly_event WHERE session_id IN (' . $ph . ')', $sessions),
    ];
}

// =====================================================================
// 主流程
// =====================================================================
echo "分析算法层自测 —— PHP " . PHP_VERSION . " / " . date('Y-m-d H:i:s') . "\n";
echo "数据库：" . (string) config('db')['host'] . ':' . (int) config('db')['port'] . '/' . (string) config('db')['database'] . "\n";

// 本次运行标签：房间/场次都带它，保证与并发运行的其他实例互不干扰
$TAG = date('His') . '-' . dechex(random_int(0x1000, 0xffff));
$GLOBALS['TAG'] = $TAG;
echo "本次运行标签：{$TAG}\n";

// 0) 清理**本脚本**上次崩溃留下的残留（只认 test-an<标签> 形态且超过 15 分钟，避免碰并发实例的数据）
$staleTags = [];
foreach (Db::all(
    "SELECT room_id FROM live_room WHERE room_id LIKE 'test-an%'"
    . " AND created_at < (NOW() - INTERVAL 15 MINUTE)"
) as $row) {
    if (preg_match('/^test-an(\d{6}-[0-9a-f]{4})-[abc]$/', (string) $row['room_id'], $m)) {
        $staleTags[$m[1]] = true;
    }
}
foreach (array_keys($staleTags) as $staleTag) {
    $st = t_purge_tag((string) $staleTag);
    echo '清理历史残留（标签 ' . $staleTag . '）：房间 ' . $st['live_room'] . ' 个、场次 ' . $st['live_session'] . " 场\n";
}

/**
 * 记录既有业务数据的**主键快照**（而不是数量）。
 * 原因：测试可能与其他 agent 并发运行，别人随时会新增房间/场次；
 * 用「数量不变」判定会把别人的正常写入误判成我的删除。用主键快照只关心「我有没有删掉别人的数据」。
 */
function t_snapshot_ids(string $sql, array $params = []): array
{
    return array_map('intval', array_column(Db::all($sql, $params), 'id'));
}

/** 统计这批主键里仍然存在的条数（分块防 IN 过长） */
function t_count_present(string $table, array $ids): int
{
    if ($ids === []) {
        return 0;
    }
    $n = 0;
    foreach (array_chunk($ids, 500) as $chunk) {
        $n += (int) Db::value(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
            $chunk
        );
    }
    return $n;
}

/**
 * 数据完整性哨兵：外部进程把我造的事实数据清掉时立刻抛 TDataLost（不产生误导性的断言失败）。
 * 事实表行数是判定「我的数据是否还在」最灵敏的指标（任何 TRUNCATE 都会让它归零）。
 */
/**
 * 数据完整性哨兵：外部进程把我造的事实数据清掉时立刻抛 TDataLost（不产生误导性的断言失败）。
 * 事实表行数是判定「我的数据是否还在」最灵敏的指标（任何 TRUNCATE 都会让它归零）。
 * 在每个算法阶段开头调用一次：阶段内部只读内存 + 少量落库，阶段之间被清空能第一时间发现。
 */
function t_alive(string $phase): void
{
    t_check_alive($GLOBALS['SIDS'] ?? [], (int) ($GLOBALS['EXPECT_FACTS'] ?? 0), $phase);
}

function t_check_alive(array $sessionIds, int $expectedFacts, string $phase): void
{
    if ($sessionIds === [] || $expectedFacts <= 0) {
        return;
    }
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $facts = (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id IN (' . $ph . ')', $sessionIds);
    if ($facts !== $expectedFacts) {
        throw new TDataLost(sprintf('%s：期望测试事实 %d 行，实际 %d 行（疑似被外部重置脚本清空）',
            $phase, $expectedFacts, $facts));
    }
}

/**
 * 既有业务数据基线：记录「不是我的」房间/场次主键快照，清理后对比是否被误删。
 * 只记快照不记数量：并发别的 agent 会随时新增数据，数量变化不代表我的动作。
 */
$bizRoomIdsBefore = t_snapshot_ids("SELECT id FROM live_room WHERE room_id NOT LIKE 'test-an%'");
$bizSessionIdsBefore = t_snapshot_ids(
    "SELECT s.id FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE r.room_id NOT LIKE 'test-an%'"
);

$roomIds = [];
$sessionIds = [];
$sessionsByRoom = [];

try {
    // ---------------------------------------------------------------- 造数
    t_head('准备测试数据');

    $roomA = Db::insert('live_room', [
        'platform' => 'test', 'room_id' => 'test-an' . $TAG . '-a', 'room_name' => '测试直播间A（晚高峰/爆点/掉线）',
        'anchor_name' => '测试主播A', 'category' => '美妆', 'follow_count' => 0,
        'note' => '[TEST] 分析层自测数据，测试结束自动清理',
    ]);
    $roomB = Db::insert('live_room', [
        'platform' => 'test', 'room_id' => 'test-an' . $TAG . '-b', 'room_name' => '测试直播间B（含边界场次）',
        'anchor_name' => '测试主播B', 'category' => '服饰', 'follow_count' => 0,
        'note' => '[TEST] 分析层自测数据，测试结束自动清理',
    ]);
    $roomC = Db::insert('live_room', [
        'platform' => 'test', 'room_id' => 'test-an' . $TAG . '-c', 'room_name' => '测试直播间C（平稳走势）',
        'anchor_name' => '测试主播C', 'category' => '食品', 'follow_count' => 0,
        'note' => '[TEST] 分析层自测数据，测试结束自动清理',
    ]);
    $roomIds = [$roomA, $roomB, $roomC];
    t_ok($roomA > 0 && $roomB > 0 && $roomC > 0, '3 个测试直播间创建成功', "A=$roomA B=$roomB C=$roomC");

    // --- 直播间 A：8 场（90~120 分钟，含各种异常形态）
    $planA = [
        ['duration' => 100, 'base' => 900,  'peak_at' => 0.62, 'peak_mul' => 2.4, 'price' => 99,
         'spikes' => [[52, 2, 2.6]], 'drop' => [[72, 3]], 'silence' => [[34, 6]],
         'promo' => [[48, 6], [80, 5]], 'gap' => [[20, 7]], 'placeholder' => [[88, 4]], 'seed' => 101],
        ['duration' => 95,  'base' => 1100, 'peak_at' => 0.60, 'peak_mul' => 2.2, 'price' => 129,
         'spikes' => [[40, 3, 2.2]], 'drop' => [[66, 2]], 'silence' => [[18, 5]],
         'promo' => [[36, 4]], 'seed' => 102],
        ['duration' => 120, 'base' => 800,  'peak_at' => 0.70, 'peak_mul' => 2.6, 'price' => 89,
         'spikes' => [[70, 2, 2.8]], 'promo' => [[60, 7]], 'silence' => [[100, 6]], 'seed' => 103],
        ['duration' => 90,  'base' => 1400, 'peak_at' => 0.55, 'peak_mul' => 2.1, 'price' => 199,
         'spikes' => [[30, 2, 2.3], [75, 2, 2.0]], 'drop' => [[50, 4]], 'promo' => [[26, 4]], 'seed' => 104],
        ['duration' => 110, 'base' => 1000, 'peak_at' => 0.65, 'peak_mul' => 2.3, 'price' => 99,
         'spikes' => [[60, 3, 2.5]], 'silence' => [[45, 7]], 'promo' => [[55, 6]], 'seed' => 105],
        ['duration' => 105, 'base' => 650,  'peak_at' => 0.60, 'peak_mul' => 2.4, 'price' => 159,
         'spikes' => [[38, 2, 2.4]], 'drop' => [[80, 3]], 'promo' => [[34, 5], [70, 4]], 'seed' => 106],
        ['duration' => 100, 'base' => 1250, 'peak_at' => 0.66, 'peak_mul' => 2.5, 'price' => 89,
         'spikes' => [[58, 2, 2.6]], 'silence' => [[24, 5]], 'promo' => [[52, 6]], 'seed' => 107],
        ['duration' => 96,  'base' => 1500, 'peak_at' => 0.60, 'peak_mul' => 2.2, 'price' => 129,
         'spikes' => [[44, 2, 2.2]], 'promo' => [[40, 5]], 'extreme' => [70, 500000, 2000000], 'seed' => 108],
    ];
    foreach ($planA as $i => $plan) {
        $start = date('Y-m-d 20:00:00', strtotime('2026-09-01') + $i * 86400);
        $facts = t_gen_facts((int) $plan['duration'], $plan);
        $sid = t_make_session($roomA, $i + 1, sprintf('[TEST] A-%d 晚场 %s', $i + 1, $TAG), $start, $facts, ['duration' => $plan['duration']]);
        $sessionIds[] = $sid;
        $sessionsByRoom['A'][] = $sid;
    }

    // --- 直播间 B：6 场正常 + 3 场边界（空/全 0/单条）
    $planB = [
        ['duration' => 70, 'base' => 700, 'peak_at' => 0.6, 'peak_mul' => 2.0, 'spikes' => [[30, 2, 2.2]], 'seed' => 201],
        ['duration' => 65, 'base' => 520, 'peak_at' => 0.55, 'peak_mul' => 2.3, 'spikes' => [[25, 2, 2.4]], 'drop' => [[40, 3]], 'seed' => 202],
        ['duration' => 75, 'base' => 880, 'peak_at' => 0.62, 'peak_mul' => 2.1, 'promo' => [[30, 5]], 'seed' => 203],
        ['duration' => 60, 'base' => 400, 'peak_at' => 0.58, 'peak_mul' => 2.2, 'silence' => [[28, 5]], 'seed' => 204],
        ['duration' => 68, 'base' => 610, 'peak_at' => 0.6, 'peak_mul' => 2.5, 'spikes' => [[33, 2, 2.3]], 'seed' => 205],
        ['duration' => 72, 'base' => 960, 'peak_at' => 0.64, 'peak_mul' => 2.2, 'promo' => [[40, 5]], 'seed' => 206],
    ];
    foreach ($planB as $i => $plan) {
        $start = date('Y-m-d 19:30:00', strtotime('2026-09-02') + $i * 86400);
        $facts = t_gen_facts((int) $plan['duration'], $plan);
        $sid = t_make_session($roomB, $i + 1, sprintf('[TEST] B-%d 场次 %s', $i + 1, $TAG), $start, $facts, ['duration' => $plan['duration']]);
        $sessionIds[] = $sid;
        $sessionsByRoom['B'][] = $sid;
    }
    $sidEmpty = t_make_session($roomB, 7, '[TEST] B-空数据场次 ' . $TAG, '2026-09-09 19:30:00', [], ['duration' => 0]);
    $sessionIds[] = $sidEmpty;
    $sessionsByRoom['B'][] = $sidEmpty;

    $zeroFacts = [];
    for ($m = 0; $m < 20; $m++) {
        $zeroFacts[] = ['minute_idx' => $m, 'online_viewers' => 0, 'entering' => 0, 'leaving' => 0,
            'product_clicks' => 0, 'orders' => 0, 'gmv' => 0, 'comments' => 0, 'likes' => 0, 'shares' => 0,
            'followers_added' => 0, 'is_filled' => 0];
    }
    $sidZero = t_make_session($roomB, 8, '[TEST] B-全0场次 ' . $TAG, '2026-09-10 19:30:00', $zeroFacts, ['duration' => 20]);
    $sessionIds[] = $sidZero;
    $sessionsByRoom['B'][] = $sidZero;

    $singleFacts = [['minute_idx' => 0, 'online_viewers' => 120, 'entering' => 40, 'leaving' => 5,
        'product_clicks' => 3, 'orders' => 1, 'gmv' => 99, 'comments' => 6, 'likes' => 30, 'shares' => 2,
        'followers_added' => 1, 'is_filled' => 0]];
    $sidSingle = t_make_session($roomB, 9, '[TEST] B-单条场次 ' . $TAG, '2026-09-11 19:30:00', $singleFacts,
        ['duration' => 1, 'ended_null' => true]);
    $sessionIds[] = $sidSingle;
    $sessionsByRoom['B'][] = $sidSingle;

    // --- 直播间 C：6 场平稳走势
    $planC = [
        ['duration' => 60, 'base' => 500, 'peak_at' => 0.6, 'peak_mul' => 1.7, 'seed' => 301],
        ['duration' => 65, 'base' => 620, 'peak_at' => 0.62, 'peak_mul' => 1.8, 'seed' => 302],
        ['duration' => 70, 'base' => 700, 'peak_at' => 0.58, 'peak_mul' => 1.9, 'seed' => 303],
        ['duration' => 60, 'base' => 660, 'peak_at' => 0.6, 'peak_mul' => 1.8, 'seed' => 304],
        ['duration' => 66, 'base' => 740, 'peak_at' => 0.61, 'peak_mul' => 1.7, 'seed' => 305],
        ['duration' => 68, 'base' => 800, 'peak_at' => 0.63, 'peak_mul' => 2.0, 'seed' => 306],
    ];
    foreach ($planC as $i => $plan) {
        $start = date('Y-m-d 20:30:00', strtotime('2026-09-03') + $i * 86400);
        $facts = t_gen_facts((int) $plan['duration'], $plan);
        $sid = t_make_session($roomC, $i + 1, sprintf('[TEST] C-%d 场次 %s', $i + 1, $TAG), $start, $facts, ['duration' => $plan['duration']]);
        $sessionIds[] = $sid;
        $sessionsByRoom['C'][] = $sid;
    }

    $factCount = (int) Db::value(
        'SELECT COUNT(*) FROM metric_fact WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    t_ok($factCount >= 800, '测试数据规模充足（分钟事实 >=800 行）', "facts=$factCount sessions=" . count($sessionIds));
    t_note(sprintf('直播间 3 个、场次 %d 场、分钟事实 %d 行', count($sessionIds), $factCount));

    // 事实行数基线：后续每个阶段都用它确认「我的数据没有被外部脚本清掉」
    $expectedFacts = $factCount;
    $GLOBALS['SIDS'] = $sessionIds;
    $GLOBALS['EXPECT_FACTS'] = $expectedFacts;

    $sidA1 = $sessionsByRoom['A'][0];
    $sidA8 = $sessionsByRoom['A'][7];
    $sidC1 = $sessionsByRoom['C'][0];

    // ---------------------------------------------------------------- 清洗 + 特征（全量）
    t_head('Cleaner / Features（全部场次）');
    $clean = [];
    $feat = [];
    $cleanFail = 0;
    foreach ($sessionIds as $sid) {
        $c = t_call("Cleaner::run($sid)", static fn() => Cleaner::run($sid));
        if ($c === null) {
            $cleanFail++;
            continue;
        }
        $clean[$sid] = $c;
        $GLOBALS['RUN_IDS'][] = (int) $c['run_id'];
        t_ok((int) $c['run_id'] > 0, "Cleaner 写了 analysis_run（session ${sid}）", 'run_id=' . $c['run_id']);
        t_struct($c, ['run_id', 'rows', 'filled', 'clipped', 'quality', 'series'], "Cleaner(session $sid)");
        t_struct($c['quality'], ['score', 'level', 'flags'], "Cleaner.quality(session $sid)");
        t_ok(is_array($c['series']), "Cleaner.series 是数组（session ${sid}）");
        $f = t_call("Features::build($sid)", static fn() => Features::build($sid));
        if ($f === null) {
            $cleanFail++;
            continue;
        }
        $feat[$sid] = $f;
        $GLOBALS['RUN_IDS'][] = (int) $f['run_id'];
        t_ok((int) $f['run_id'] > 0, "Features 写了 analysis_run（session ${sid}）", 'run_id=' . $f['run_id']);
        t_struct($f, ['run_id', 'rows'], "Features(session $sid)");
    }
    t_ok($cleanFail === 0, '全部场次 Cleaner/Features 均未抛异常', "fail=$cleanFail");
    // 哨兵 2：清洗阶段结束后数据必须还在，否则后续断言全是误导
    t_check_alive($sessionIds, $expectedFacts, '清洗/特征阶段后');
    $processedTotal = (int) Db::value(
        'SELECT COUNT(*) FROM metric_processed WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    t_ok($processedTotal >= $expectedFacts, 'metric_processed 已为全部场次落库', "processed=$processedTotal facts=$expectedFacts");

    $c1 = $clean[$sidA1];
    $rows1 = (int) $c1['rows'];
    t_ok($rows1 === 100, 'A1 清洗后补齐为连续 100 分钟网格', 'rows=' . $rows1);
    t_ok((int) $c1['filled'] >= 11, 'A1 缺档 7 分钟 + 占位 4 分钟均被插值', 'filled=' . $c1['filled']);
    $procCount = (int) Db::value('SELECT COUNT(*) FROM metric_processed WHERE session_id = ?', [$sidA1]);
    t_ok($procCount === $rows1, 'A1 metric_processed 行数 = 清洗行数', "proc=$procCount rows=$rows1");
    $factRows1 = (int) Db::value('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sidA1]);
    t_ok($factRows1 === 93, 'A1 原始事实 93 分钟（缺档 7 分钟确实缺失）', 'facts=' . $factRows1);
    t_ok((int) $feat[$sidA1]['rows'] === $factRows1,
        'A1 特征行数 = 原始事实分钟数（缺档分钟不造特征）', 'rows=' . $feat[$sidA1]['rows']);

    // 插值正确性：断档处取两侧中间值，且不是"首值复制整段"
    $seriesMap = [];
    foreach ($c1['series'] as $r) {
        $seriesMap[(int) $r['minute_idx']] = $r;
    }
    $raw19 = (float) ($seriesMap[19]['online_raw'] ?? 0);
    $raw20 = (float) ($seriesMap[20]['online_raw'] ?? 0);
    $raw27 = (float) ($seriesMap[27]['online_raw'] ?? 0);
    $between = $raw20 >= min($raw19, $raw27) - 1e-6 && $raw20 <= max($raw19, $raw27) + 1e-6;
    t_ok($between, '缺档插值落在两侧有效值之间（线性插值，非首值复制）', "r19=$raw19 r20=$raw20 r27=$raw27");
    t_ok(!empty($seriesMap[20]['is_filled']), '断档分钟被标记 is_filled=1');
    t_ok($seriesMap[88]['is_filled'] == 1 && $seriesMap[91]['is_filled'] == 1, '上游占位行（is_filled=1 且全 0）被重新插值');
    $minuteList = array_keys($seriesMap);
    sort($minuteList);
    $contiguous = true;
    foreach ($minuteList as $i => $m) {
        if ($i > 0 && $m !== $minuteList[$i - 1] + 1) {
            $contiguous = false;
            break;
        }
    }
    t_ok($contiguous, 'A1 分钟序号连续无断档（0..99）', 'count=' . count($minuteList));
    t_finite($c1['quality']['score'], 'A1 quality.score 是有限数');
    t_ok($c1['quality']['score'] >= 0 && $c1['quality']['score'] <= 100, 'A1 quality.score 在 0~100', 'score=' . $c1['quality']['score']);

    // 极大值裁剪
    $c8 = $clean[$sidA8];
    t_ok((int) $c8['clipped'] >= 1, 'A8 单点极大值被 IQR 裁剪', 'clipped=' . $c8['clipped']);
    $maxSm = 0.0;
    foreach ($c8['series'] as $r) {
        $maxSm = max($maxSm, (float) $r['online_raw']);
    }
    t_ok($maxSm < 500000, 'A8 裁剪后原始值不再含 50 万极值', 'max=' . $maxSm);

    // ---------------------------------------------------------------- 异常检测
    t_alive('Anomaly 阶段前');
    t_head('Anomaly（滚动 z-score）');
    $anom = t_call('Anomaly::detect(A1)', static fn() => Anomaly::detect($sidA1));
    $anomCount = 0;
    if ($anom !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $anom['run_id'];
        t_struct($anom, ['run_id', 'threshold', 'window', 'events', 'count'], 'Anomaly');
        t_ok((int) $anom['run_id'] > 0, 'Anomaly 写了 analysis_run', 'run_id=' . $anom['run_id']);
        t_ok(abs((float) $anom['threshold'] - 2.5) < 1e-9, 'Anomaly 阈值 = 2.5', 'threshold=' . $anom['threshold']);
        t_ok((int) $anom['window'] === 20, 'Anomaly 窗口 = 20', 'window=' . $anom['window']);
        t_ok(is_array($anom['events']), 'Anomaly.events 是数组');
        $anomCount = (int) $anom['count'];
        t_ok($anomCount >= 1, 'A1 至少检出 1 个异常', 'count=' . $anomCount);
        t_ok($anomCount === count($anom['events']), 'Anomaly.count 与 events 长度一致');
        $badStruct = 0;
        foreach ($anom['events'] as $e) {
            $need = ['minute_idx', 'ts', 'metric', 'value', 'baseline', 'z_score', 'direction', 'level', 'rule'];
            if (array_diff($need, array_keys($e)) !== []) {
                $badStruct++;
            }
        }
        t_ok($badStruct === 0, '每个异常事件字段齐全', "bad=$badStruct");
        $levelOk = true;
        foreach ($anom['events'] as $e) {
            $expect = abs((float) $e['z_score']) >= 4.0 ? 'critical' : 'warn';
            if ($e['level'] !== $expect) {
                $levelOk = false;
            }
        }
        t_ok($levelOk, '异常 level 规则：|z|>=4 为 critical，否则 warn');
        // 3 连击抑制：同指标同方向事件间隔 > 3 分钟
        $gapOk = true;
        $prevByMetric = [];
        foreach ($anom['events'] as $e) {
            $k = $e['metric'] . '|' . $e['direction'];
            if (isset($prevByMetric[$k]) && abs((int) $e['minute_idx'] - $prevByMetric[$k]) <= 3) {
                $gapOk = false;
            }
            $prevByMetric[$k] = (int) $e['minute_idx'];
        }
        t_ok($gapOk, '连续同向异常已合并（同指标同方向间隔 >3 分钟）');
        t_ok(min(array_map(static fn($e) => (int) $e['minute_idx'], $anom['events'])) >= 5, '前 5 分钟无异常（窗口样本不足不判定）');
        $dbAnom = (int) Db::value('SELECT COUNT(*) FROM anomaly_event WHERE session_id = ?', [$sidA1]);
        t_ok($dbAnom === $anomCount, 'anomaly_event 落库条数 = 检出条数', "db=$dbAnom count=$anomCount");
        $critical = 0;
        $metricCnt = [];
        foreach ($anom['events'] as $e) {
            if ($e['level'] === 'critical') {
                $critical++;
            }
            $metricCnt[$e['metric']] = ($metricCnt[$e['metric']] ?? 0) + 1;
        }
        t_note(sprintf('A1 异常 %d 个（critical %d），按指标：%s',
            $anomCount, $critical,
            implode('、', array_map(static fn($k, $v) => "$k=$v", array_keys($metricCnt), array_values($metricCnt)))));
    }

    // 全 0 场次不应误报
    $anomZero = t_call('Anomaly::detect(全0场次)', static fn() => Anomaly::detect($sidZero));
    if ($anomZero !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $anomZero['run_id'];
        t_ok((int) $anomZero['count'] === 0, '全 0 场次不误报异常', 'count=' . $anomZero['count']);
    }
    $anomEmpty = t_call('Anomaly::detect(空场次)', static fn() => Anomaly::detect($sidEmpty));
    if ($anomEmpty !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $anomEmpty['run_id'];
        t_ok((int) $anomEmpty['run_id'] > 0, '空场次 Anomaly 仍返回 run_id', 'run_id=' . $anomEmpty['run_id']);
        t_ok($anomEmpty['events'] === [] && (int) $anomEmpty['count'] === 0, '空场次异常数为 0 且结构合法');
    }

    // ---------------------------------------------------------------- 峰谷
    t_alive('PeakFinder 阶段前');
    t_head('PeakFinder（峰谷 + prominence）');
    $pk = t_call('PeakFinder::find(A1)', static fn() => PeakFinder::find($sidA1));
    if ($pk !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $pk['run_id'];
        t_struct($pk, ['run_id', 'peaks', 'valleys'], 'PeakFinder');
        t_ok((int) $pk['run_id'] > 0, 'PeakFinder 写了 analysis_run', 'run_id=' . $pk['run_id']);
        t_ok(count($pk['peaks']) >= 1, 'A1 至少识别 1 个峰', 'peaks=' . count($pk['peaks']));
        t_ok(count($pk['valleys']) >= 1, 'A1 至少识别 1 个谷', 'valleys=' . count($pk['valleys']));
        $badStruct = 0;
        foreach (array_merge($pk['peaks'], $pk['valleys']) as $it) {
            if (array_diff(['minute_idx', 'ts', 'value', 'prominence', 'width'], array_keys($it)) !== []) {
                $badStruct++;
            }
        }
        t_ok($badStruct === 0, '峰谷条目字段齐全', "bad=$badStruct");
        $promOk = true;
        foreach ($pk['peaks'] as $p) {
            if ((float) $p['prominence'] < 15.0) {
                $promOk = false;
            }
        }
        t_ok($promOk, '所有峰的 prominence >= 15%');
        // 间距 >= 5 分钟
        $mins = array_map(static fn($p) => (int) $p['minute_idx'], $pk['peaks']);
        $gapOk = true;
        for ($i = 1; $i < count($mins); $i++) {
            if ($mins[$i] - $mins[$i - 1] < 5) {
                $gapOk = false;
            }
        }
        t_ok($gapOk, '同类型极值间距 >= 5 分钟');
        $dbPk = (int) Db::value('SELECT COUNT(*) FROM peak_valley WHERE session_id = ?', [$sidA1]);
        t_ok($dbPk === count($pk['peaks']) + count($pk['valleys']), 'peak_valley 落库条数一致', "db=$dbPk");
        t_note(sprintf('A1 峰 %d / 谷 %d，最高 prominence %.2f%%，峰在第 %d 分钟',
            count($pk['peaks']), count($pk['valleys']),
            $pk['peaks'] === [] ? 0 : (float) $pk['peaks'][0]['prominence'],
            $pk['peaks'] === [] ? 0 : (int) $pk['peaks'][0]['minute_idx']));
    }
    $pkSingle = t_call('PeakFinder::find(单条场次)', static fn() => PeakFinder::find($sidSingle));
    if ($pkSingle !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $pkSingle['run_id'];
        t_ok($pkSingle['peaks'] === [] && $pkSingle['valleys'] === [], '单条场次峰谷为空且不报错');
    }

    // ---------------------------------------------------------------- 时段分层
    t_alive('Segmenter 阶段前');
    t_head('Segmenter（RFM 时段分层）');
    $seg = t_call('Segmenter::run(A1)', static fn() => Segmenter::run($sidA1));
    if ($seg !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $seg['run_id'];
        t_struct($seg, ['run_id', 'segments'], 'Segmenter');
        t_ok((int) $seg['run_id'] > 0, 'Segmenter 写了 analysis_run', 'run_id=' . $seg['run_id']);
        t_ok(count($seg['segments']) >= 6, 'A1 至少切出 6 个 10 分钟桶', 'buckets=' . count($seg['segments']));
        $badStruct = 0;
        $shareSum = 0.0;
        $labels = [];
        foreach ($seg['segments'] as $s) {
            $need = ['bucket', 'segment_no', 'minute_from', 'minute_to', 'share', 'avg_online', 'avg_gmv', 'label'];
            if (array_diff($need, array_keys($s)) !== []) {
                $badStruct++;
            }
            $shareSum += (float) $s['share'];
            $labels[$s['label']] = true;
        }
        t_ok($badStruct === 0, 'Segmenter 每段字段齐全', "bad=$badStruct");
        t_ok(abs($shareSum - 1.0) < 0.01, '各段 GMV 占比之和 ≈ 1', 'sum=' . round($shareSum, 4));
        t_ok($labels !== [], 'Segmenter 给出中文标签', implode('/', array_keys($labels)));
        $dbSeg = (int) Db::value('SELECT COUNT(*) FROM segment_result WHERE session_id = ?', [$sidA1]);
        t_ok($dbSeg === count($seg['segments']), 'segment_result 落库条数一致', "db=$dbSeg");
        t_note(sprintf('A1 时段 %d 段，标签分布 %s', count($seg['segments']), implode(' / ', array_keys($labels))));
    }
    $segEmpty = t_call('Segmenter::run(空场次)', static fn() => Segmenter::run($sidEmpty));
    if ($segEmpty !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $segEmpty['run_id'];
        t_ok($segEmpty['segments'] === [], '空场次时段分层为空且不报错');
    }

    // ---------------------------------------------------------------- 漏斗
    t_alive('Funnel 阶段前');
    t_head('Funnel（曝光→进入→点击→下单→成交）');
    $fun = t_call('Funnel::run(A1)', static fn() => Funnel::run($sidA1));
    if ($fun !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $fun['run_id'];
        t_struct($fun, ['run_id', 'steps'], 'Funnel');
        t_ok((int) $fun['run_id'] > 0, 'Funnel 写了 analysis_run', 'run_id=' . $fun['run_id']);
        t_ok(count($fun['steps']) === 5, '漏斗 5 步齐全', 'steps=' . count($fun['steps']));
        $badStruct = 0;
        $mono = true;
        $prevVal = null;
        foreach ($fun['steps'] as $s) {
            if (array_diff(['key', 'label', 'value', 'rate', 'drop_rate', 'estimated'], array_keys($s)) !== []) {
                $badStruct++;
            }
            if ($prevVal !== null && (float) $s['value'] > $prevVal + 1e-6) {
                $mono = false;
            }
            $prevVal = (float) $s['value'];
        }
        t_ok($badStruct === 0, '漏斗每步字段齐全', "bad=$badStruct");
        t_ok($mono, '漏斗单调不增（已做钳制保护）');
        t_ok((float) $fun['steps'][1]['value'] > 0, '进入人数 > 0', 'enter=' . $fun['steps'][1]['value']);
        t_ok((bool) $fun['steps'][0]['estimated'] === true, '曝光为估算值（平台不提供曝光）');
        t_note(sprintf('A1 漏斗：%s；整体转化 %.4f%%，瓶颈「%s」',
            implode(' → ', array_map(static fn($s) => $s['label'] . ' ' . number_format((float) $s['value'], 0), $fun['steps'])),
            (float) $fun['overall_rate'] * 100,
            (string) ($fun['bottleneck'] ?? '')));
    }
    $funEmpty = t_call('Funnel::run(空场次)', static fn() => Funnel::run($sidEmpty));
    if ($funEmpty !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $funEmpty['run_id'];
        $zeros = array_filter($funEmpty['steps'], static fn($s) => (float) $s['value'] === 0.0);
        t_ok(count($zeros) === 5, '空场次漏斗各步为 0 且不报错');
    }

    // ---------------------------------------------------------------- 聚类
    t_alive('Clusterer 阶段前');
    t_head('Clusterer（k-means + 轮廓系数 + k 保护）');
    $cl = t_call('Clusterer::run(A1, k=4)', static fn() => Clusterer::run($sidA1, 4));
    if ($cl !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $cl['run_id'];
        t_struct($cl, ['run_id', 'k', 'clusters', 'silhouette'], 'Clusterer');
        t_ok((int) $cl['run_id'] > 0, 'Clusterer 写了 analysis_run', 'run_id=' . $cl['run_id']);
        t_ok((int) $cl['k'] === 4, 'k=4 时聚类数为 4', 'k=' . $cl['k']);
        t_ok(count($cl['clusters']) === 4, '返回 4 个簇', 'clusters=' . count($cl['clusters']));
        $sizeSum = 0;
        $badStruct = 0;
        foreach ($cl['clusters'] as $c) {
            $sizeSum += (int) $c['size'];
            if (array_diff(['cluster', 'size', 'share', 'center', 'label', 'minutes'], array_keys($c)) !== []) {
                $badStruct++;
            }
            if (count($c['minutes']) > 20) {
                $badStruct++;
            }
            if (!is_array($c['center']) || $c['center'] === []) {
                $badStruct++;
            }
        }
        t_ok($badStruct === 0, '每个簇字段齐全、minutes ≤ 20、center 非空', "bad=$badStruct");
        t_ok($sizeSum === (int) $cl['points'] && $sizeSum === $factRows1,
            '各簇规模之和 = 特征分钟点数', "sum=$sizeSum points=" . $cl['points']);
        t_finite($cl['silhouette'], 'Clusterer.silhouette 是有限数');
        t_ok((float) $cl['silhouette'] >= -1.0 && (float) $cl['silhouette'] <= 1.0, 'silhouette 在 [-1,1]', 's=' . $cl['silhouette']);
        $k4Sil = $cl['silhouette'];
        $k4Sizes = array_map(static fn($c) => (int) $c['size'], $cl['clusters']);
        t_note(sprintf('A1 k=4：簇规模 %s，silhouette=%.4f', implode('/', $k4Sizes), $k4Sil));
    }
    $cl9 = t_call('Clusterer::run(A1, k=9)', static fn() => Clusterer::run($sidA1, 9));
    if ($cl9 !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $cl9['run_id'];
        t_ok((int) $cl9['k'] === 6, 'k=9 自动收敛到上限 6', 'k=' . $cl9['k']);
        t_ok((bool) $cl9['k_adjusted'] === true, 'k=9 时 k_adjusted=true');
        t_ok(!empty($cl9['note']), 'k 收敛时给出说明', (string) ($cl9['note'] ?? ''));
    }
    $cl1 = t_call('Clusterer::run(A1, k=1)', static fn() => Clusterer::run($sidA1, 1));
    if ($cl1 !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $cl1['run_id'];
        t_ok((int) $cl1['k'] === 2, 'k=1 自动收敛到下限 2', 'k=' . $cl1['k']);
        t_ok((bool) $cl1['k_adjusted'] === true, 'k=1 时 k_adjusted=true');
    }
    $cl0 = t_call('Clusterer::run(A1, k=0)', static fn() => Clusterer::run($sidA1, 0));
    if ($cl0 !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $cl0['run_id'];
        t_ok((int) $cl0['k'] === 2, 'k=0 自动收敛到下限 2', 'k=' . $cl0['k']);
    }
    $clZero = t_call('Clusterer::run(全0场次)', static fn() => Clusterer::run($sidZero, 4));
    if ($clZero !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $clZero['run_id'];
        t_ok((int) $clZero['k'] === 4, '全 0 场次仍返回 k=4 结构', 'k=' . $clZero['k']);
        $s = 0;
        foreach ($clZero['clusters'] as $c) {
            $s += (int) $c['size'];
        }
        t_ok($s === 20, '全 0 场次 20 个点全部归簇', "sum=$s");
    }
    $clSingle = t_call('Clusterer::run(单条场次)', static fn() => Clusterer::run($sidSingle, 4));
    if ($clSingle !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $clSingle['run_id'];
        t_ok($clSingle['clusters'] === [] && (int) $clSingle['k'] === 0, '单条场次聚类为空且不报错');
    }

    // ---------------------------------------------------------------- 相关
    t_alive('Correlation 阶段前');
    t_head('Correlation（Pearson 矩阵）');
    $corr = t_call('Correlation::run(A1)', static fn() => Correlation::run($sidA1));
    if ($corr !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $corr['run_id'];
        t_struct($corr, ['run_id', 'labels', 'matrix', 'strong'], 'Correlation');
        t_ok((int) $corr['run_id'] > 0, 'Correlation 写了 analysis_run', 'run_id=' . $corr['run_id']);
        t_ok(count($corr['labels']) === 8, '相关矩阵 8 个指标', 'labels=' . count($corr['labels']));
        t_ok(count($corr['matrix']) === 8, '矩阵 8 行');
        $sym = true;
        $inRange = true;
        $diagOk = true;
        for ($i = 0; $i < 8; $i++) {
            for ($j = 0; $j < 8; $j++) {
                $v = (float) $corr['matrix'][$i][$j];
                if (abs($v - (float) $corr['matrix'][$j][$i]) > 1e-9) {
                    $sym = false;
                }
                if ($v < -1.0001 || $v > 1.0001) {
                    $inRange = false;
                }
            }
            if ($i === 0 && abs((float) $corr['matrix'][$i][$i] - 1.0) > 1e-9) {
                $diagOk = false;
            }
        }
        t_ok($sym, '相关矩阵对称');
        t_ok($inRange, '相关系数均在 [-1,1]');
        t_ok($diagOk, '在线人数对角线为 1');
        $strongOk = true;
        foreach ($corr['strong'] as $s) {
            if (abs((float) $s['r']) < 0.6 - 1e-9 || array_diff(['a', 'b', 'r'], array_keys($s)) !== []) {
                $strongOk = false;
            }
        }
        t_ok($strongOk, 'strong 列表 |r| >= 0.6 且字段齐全');
        t_ok(count($corr['strong']) <= 28, 'strong 对数不超过 C(8,2)', 'n=' . count($corr['strong']));
        t_note(sprintf('A1 强相关 %d 对，最强 %s', count($corr['strong']),
            $corr['strong'] === [] ? '无' : $corr['strong'][0]['a'] . '↔' . $corr['strong'][0]['b'] . ' r=' . $corr['strong'][0]['r']));
    }
    $corrZero = t_call('Correlation::run(全0场次)', static fn() => Correlation::run($sidZero));
    if ($corrZero !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $corrZero['run_id'];
        $allZero = true;
        foreach ($corrZero['matrix'] as $row) {
            foreach ($row as $v) {
                if (abs((float) $v) > 1e-9) {
                    $allZero = false;
                }
            }
        }
        t_ok($allZero, '全 0 场次相关矩阵全 0（方差为 0 不判相关）');
        t_ok(count($corrZero['constant']) === 8, '全 0 场次 8 个指标均被标记为常量');
    }

    // ---------------------------------------------------------------- 回归
    t_alive('Regression 阶段前');
    t_head('Regression（GMV 多元回归，(X\'X)^-1 手写）');
    $regA = t_call('Regression::fit(roomA)', static fn() => Regression::fit($roomA));
    if ($regA !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $regA['run_id'];
        t_struct($regA, ['run_id', 'coefficients', 'r2', 'n', 'train_mape', 'predict'], 'Regression');
        t_ok((int) $regA['run_id'] > 0, 'Regression 写了 analysis_run', 'run_id=' . $regA['run_id']);
        t_ok((int) $regA['n'] === 8, 'roomA 训练样本 = 8 场', 'n=' . $regA['n']);
        t_ok(count($regA['coefficients']) === 5, '5 个自变量系数齐全', 'coef=' . count($regA['coefficients']));
        $badStruct = 0;
        foreach ($regA['coefficients'] as $c) {
            if (array_diff(['name', 'beta', 'std_err', 't_value'], array_keys($c)) !== []) {
                $badStruct++;
            }
            if (!is_finite((float) $c['beta']) || !is_finite((float) $c['std_err']) || !is_finite((float) $c['t_value'])) {
                $badStruct++;
            }
        }
        t_ok($badStruct === 0, '系数条目字段齐全且为有限数', "bad=$badStruct");
        t_finite($regA['r2'], 'r2 是有限数');
        t_ok((float) $regA['r2'] >= 0 && (float) $regA['r2'] <= 1, 'r2 在 [0,1]', 'r2=' . $regA['r2']);
        t_finite($regA['train_mape'], 'train_mape 是有限数');
        t_finite($regA['predict']['value'], 'predict.value 是有限数');
        t_ok((float) $regA['predict']['lower'] <= (float) $regA['predict']['value']
            && (float) $regA['predict']['value'] <= (float) $regA['predict']['upper'], '预测区间包含预测值');
        t_note(sprintf('roomA 回归 n=8：R²=%.4f，训练 MAPE %.2f%%，预测下一场 GMV %.2f（%.2f~%.2f），degraded=%s',
            $regA['r2'], $regA['train_mape'], $regA['predict']['value'],
            $regA['predict']['lower'], $regA['predict']['upper'], $regA['degraded'] ? '1' : '0'));
    }
    $regC = t_call('Regression::fit(roomC)', static fn() => Regression::fit($roomC));
    if ($regC !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $regC['run_id'];
        t_ok((int) $regC['n'] === 6, 'roomC 训练样本 = 6 场', 'n=' . $regC['n']);
        t_ok($regC['degraded'] === true, '样本 <8 时回归标记 degraded=true');
        t_finite($regC['predict']['value'], '小样本回归仍返回有限预测值');
        t_note(sprintf('roomC 回归 n=6（降级）：R²=%.4f，预测 GMV %.2f，note=%s',
            $regC['r2'], $regC['predict']['value'], (string) ($regC['note'] ?? '')));
    }
    $regNone = t_call('Regression::fit(不存在的房间)', static fn() => Regression::fit(999999));
    if ($regNone !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $regNone['run_id'];
        t_ok((int) $regNone['n'] === 0, '无场次房间 n=0', 'n=' . $regNone['n']);
        t_ok($regNone['degraded'] === true, '无场次时 degraded=true');
        t_ok((int) $regNone['run_id'] >= 0, '无场次时 run_id 结构合法');
        t_ok((float) $regNone['predict']['value'] === 0.0, '无场次时预测值为 0');
    }

    // ---------------------------------------------------------------- 预测
    t_alive('Forecaster 阶段前');
    t_head('Forecaster（AR(5) + 降级）');
    $fcA = t_call('Forecaster::nextSession(roomA)', static fn() => Forecaster::nextSession($roomA));
    if ($fcA !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $fcA['run_id'];
        t_struct($fcA, ['run_id', 'pred', 'lower', 'upper', 'mae', 'rmse', 'mape', 'baseline_mape',
                        'samples', 'model', 'degraded', 'series'], 'Forecaster');
        t_ok((int) $fcA['run_id'] > 0, 'Forecaster 写了 analysis_run', 'run_id=' . $fcA['run_id']);
        t_ok((int) $fcA['samples'] === 8, 'roomA 样本 = 8 场', 'samples=' . $fcA['samples']);
        t_ok($fcA['model'] === 'ar5', 'roomA 使用 AR(5)', 'model=' . $fcA['model']);
        t_finite($fcA['mape'], 'roomA forecast mape 是有限数');
        t_ok((float) $fcA['mape'] >= 0, 'mape >= 0', 'mape=' . $fcA['mape']);
        t_finite($fcA['baseline_mape'], 'baseline_mape 是有限数');
        t_finite($fcA['pred'], 'pred 是有限数');
        t_ok((float) $fcA['pred'] >= 0, 'pred >= 0', 'pred=' . $fcA['pred']);
        t_ok((float) $fcA['lower'] <= (float) $fcA['pred'] && (float) $fcA['pred'] <= (float) $fcA['upper'],
            '预测区间包含预测值');
        t_ok(count($fcA['series']) === 8, 'series 返回 8 个历史点');
        t_ok($fcA['degraded'] === false, 'roomA（8 场）未降级');
        $histMax = 0.0;
        foreach ($fcA['series'] as $pt) {
            $histMax = max($histMax, (float) $pt['value']);
        }
        t_ok((float) $fcA['pred'] <= $histMax * 5.0 + 1e-6,
            '预测值不超过历史最大值 5 倍（极值安全钳制）', 'pred=' . $fcA['pred'] . ' histMax=' . $histMax);
        if (!empty($fcA['clamped'])) {
            // 钳制路径上点估计不可信，区间不能窄到「确定性结论」的程度
            $width = (float) $fcA['upper'] - (float) $fcA['lower'];
            t_ok($width >= (float) $fcA['pred'] * 0.3 - 1e-6,
                '被钳制时预测区间至少 ±15%（避免过度自信）', 'width=' . $width);
        }
        $dbFc = (int) Db::value('SELECT COUNT(*) FROM forecast_result WHERE room_id = ?', [$roomA]);
        t_ok($dbFc >= 1, 'forecast_result 已落库', 'rows=' . $dbFc);
        t_note(sprintf('roomA 预测下一场平均在线 %.0f（%.0f~%.0f），MAPE %.2f%% / 基线 %.2f%%，model=%s degrade=%s eval=%s clamped=%s',
            $fcA['pred'], $fcA['lower'], $fcA['upper'], $fcA['mape'], $fcA['baseline_mape'],
            $fcA['model'], $fcA['degraded'] ? '1' : '0', (string) ($fcA['eval'] ?? ''),
            !empty($fcA['clamped']) ? '1' : '0'));
    }
    // 极值钳制路径：peak_online 序列里有一场 50 万在线的爆量场，AR 会外推出离谱量级，
    // 必须被「不超过历史最大值 5 倍」钳制，且区间不能被钳制后的窄残差压成确定性结论。
    $fcPeak = t_call('Forecaster::nextSession(roomA, metric=peak_online)',
        static fn() => Forecaster::nextSession($roomA, null, ['metric' => 'peak_online']));
    if ($fcPeak !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $fcPeak['run_id'];
        $peakHistMax = 0.0;
        foreach ($fcPeak['series'] as $pt) {
            $peakHistMax = max($peakHistMax, (float) $pt['value']);
        }
        t_ok((float) $fcPeak['pred'] <= $peakHistMax * 5.0 + 1e-6, 'peak_online 预测被钳制在历史最大值 5 倍以内',
            'pred=' . $fcPeak['pred'] . ' histMax=' . $peakHistMax);
        t_ok(!empty($fcPeak['clamped']) === true, '极值场次触发 clamped=true',
            'clamped=' . json_encode($fcPeak['clamped'] ?? null));
        $peakWidth = (float) $fcPeak['upper'] - (float) $fcPeak['lower'];
        t_ok($peakWidth >= (float) $fcPeak['pred'] * 0.3 - 1e-6, '钳制路径区间至少 ±15%（不假装高精度）',
            'width=' . $peakWidth . ' pred=' . $fcPeak['pred']);
        t_note(sprintf('roomA（peak_online）钳制预测 %.0f（%.0f~%.0f），note=%s',
            $fcPeak['pred'], $fcPeak['lower'], $fcPeak['upper'], (string) ($fcPeak['note'] ?? '')));
    }

    $fcB = t_call('Forecaster::nextSession(roomB, 首场)', static fn() => Forecaster::nextSession($roomB, $sessionsByRoom['B'][0]));
    if ($fcB !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $fcB['run_id'];
        t_ok((int) $fcB['samples'] === 1, '截止首场时样本 = 1', 'samples=' . $fcB['samples']);
        t_ok($fcB['degraded'] === true, '样本 <6 时 degraded=true');
        t_ok($fcB['model'] === 'wma', '样本不足时降级为 WMA', 'model=' . $fcB['model']);
        t_finite($fcB['mape'], '降级路径 mape 仍是有限数');
        t_note(sprintf('roomB（截止首场）降级预测 %.0f，model=%s，MAPE %.2f%%', $fcB['pred'], $fcB['model'], $fcB['mape']));
    }
    $fcC = t_call('Forecaster::nextSession(roomC)', static fn() => Forecaster::nextSession($roomC));
    if ($fcC !== null) {
        $GLOBALS['RUN_IDS'][] = (int) $fcC['run_id'];
        t_ok((int) $fcC['samples'] === 6, 'roomC 样本 = 6 场', 'samples=' . $fcC['samples']);
        t_finite($fcC['mape'], 'roomC forecast mape 是有限数');
        t_note(sprintf('roomC 预测 %.0f，MAPE %.2f%% / 基线 %.2f%%，model=%s p_used=%d',
            $fcC['pred'], $fcC['mape'], $fcC['baseline_mape'], $fcC['model'], (int) ($fcC['p_used'] ?? 0)));
    }

    // ---------------------------------------------------------------- 摘要（只读）
    t_alive('Summary 阶段前');
    t_head('Summary（只读研判摘要）');
    $runsBefore = (int) Db::value('SELECT COUNT(*) FROM analysis_run');
    $anomBefore = (int) Db::value('SELECT COUNT(*) FROM anomaly_event');
    $sum = t_call('Summary::metrics(A1)', static fn() => Summary::metrics($sidA1));
    if ($sum !== null) {
        t_struct($sum, ['session', 'series', 'compare', 'alerts', 'peaks', 'ai_ready'], 'Summary');
        t_ok(!empty($sum['session']), 'Summary.session 非空');
        t_ok((int) ($sum['session']['room_id'] ?? 0) === $roomA, 'Summary.session 带出 room 信息');
        t_ok((string) ($sum['session']['platform'] ?? '') === 'test', 'Summary.session 带出平台字段');
        t_ok((string) ($sum['session']['anchor_name'] ?? '') === '测试主播A', 'Summary.session 带出主播字段');
        t_ok(count($sum['series']) > 0 && count($sum['series']) <= 181, 'Summary.series 为非空且已降采样', 'points=' . count($sum['series']));
        t_ok(isset($sum['compare']['prev']), 'Summary.compare 含 prev 键');
        t_ok((bool) $sum['compare']['has_prev'] === false, 'A1 是首场，has_prev=false');
        t_ok(count($sum['alerts']) === $anomCount, 'Summary.alerts 与异常检出数一致', 'alerts=' . count($sum['alerts']));
        t_ok(count($sum['peaks']) >= 1, 'Summary.peaks 非空', 'peaks=' . count($sum['peaks']));
        t_ok($sum['ai_ready'] === true, 'ai_ready=true');
        t_ok(!empty($sum['ai_context']['headline']), 'Summary 生成一句话摘要（给 AI 用）');
        $runsAfter = (int) Db::value('SELECT COUNT(*) FROM analysis_run');
        $anomAfter = (int) Db::value('SELECT COUNT(*) FROM anomaly_event');
        t_ok($runsBefore === $runsAfter, 'Summary 未写 analysis_run（只读）', "${runsBefore}→${runsAfter}");
        t_ok($anomBefore === $anomAfter, 'Summary 未写 anomaly_event（只读）', "${anomBefore}→${anomAfter}");
        t_note('一句话摘要：' . $sum['ai_context']['headline']);
    }
    // 环比路径：取非首场（room A 第 5 场）验证 has_prev 与 delta
    $sumPrev = t_call('Summary::metrics(A5)', static fn() => Summary::metrics($sessionsByRoom['A'][4]));
    if ($sumPrev !== null) {
        t_ok((bool) ($sumPrev['compare']['has_prev'] ?? false) === true, '非首场 has_prev=true');
        // 防御式取值：数据被外部清空时 delta 可能是空数组，不能直接下标到底
        $deltaGmvPct = $sumPrev['compare']['delta']['gmv']['pct'] ?? null;
        $deltaPeakPct = $sumPrev['compare']['delta']['peak_online']['pct'] ?? null;
        t_ok(is_numeric($deltaGmvPct), '环比给出 GMV 百分比变化');
        if (is_numeric($deltaGmvPct)) {
            t_finite((float) $deltaGmvPct, '环比百分比是有限数');
            t_ok((int) ($sumPrev['compare']['prev']['id'] ?? 0) > 0, 'prev 带出上一场 id');
            t_note(sprintf('A5 环比：GMV %+.2f%%，峰值在线 %+.2f%%',
                (float) $deltaGmvPct * 100, (float) (is_numeric($deltaPeakPct) ? $deltaPeakPct : 0) * 100));
        }
    }

    // ---------------------------------------------------------------- 空/单条/全 0 全链路
    t_alive('边界数据阶段前');
    t_head('边界数据全链路（空 / 单条 / 全 0 / NULL）');
    $emptyChain = [
        'Cleaner'     => static fn() => Cleaner::run($sidEmpty),
        'Features'    => static fn() => Features::build($sidEmpty),
        'Anomaly'     => static fn() => Anomaly::detect($sidEmpty),
        'PeakFinder'  => static fn() => PeakFinder::find($sidEmpty),
        'Segmenter'   => static fn() => Segmenter::run($sidEmpty),
        'Funnel'      => static fn() => Funnel::run($sidEmpty),
        'Clusterer'   => static fn() => Clusterer::run($sidEmpty, 4),
        'Correlation' => static fn() => Correlation::run($sidEmpty),
        'Summary'     => static fn() => Summary::metrics($sidEmpty),
    ];
    foreach ($emptyChain as $name => $fn) {
        $res = t_call("空场次 $name", $fn);
        if ($res === null) {
            continue;
        }
        if (isset($res['run_id'])) {
            $GLOBALS['RUN_IDS'][] = (int) $res['run_id'];
        }
        t_ok(is_array($res), "空场次 $name 返回数组");
    }
    t_ok((int) $clean[$sidEmpty]['rows'] === 0, '空场次 Cleaner.rows = 0');
    t_ok(abs((float) $clean[$sidEmpty]['quality']['score']) < 1e-9
        && $clean[$sidEmpty]['quality']['level'] === '警示', '空场次质量分为 0 / 警示');
    $sumEmpty = Summary::metrics($sidEmpty);
    t_ok($sumEmpty['series'] === [] && $sumEmpty['alerts'] === [] && $sumEmpty['peaks'] === [],
        '空场次 Summary 各列表为空');
    t_ok($sumEmpty['ai_ready'] === true, '空场次 Summary 仍 ai_ready=true');

    // 单条场次（含 ended_at=NULL 的 NULL 路径）
    $singleChain = [
        'Cleaner'     => Cleaner::run($sidSingle),
        'Features'    => Features::build($sidSingle),
        'Anomaly'     => Anomaly::detect($sidSingle),
        'Segmenter'   => Segmenter::run($sidSingle),
        'Funnel'      => Funnel::run($sidSingle),
        'Clusterer'   => Clusterer::run($sidSingle, 4),
        'Correlation' => Correlation::run($sidSingle),
        'Summary'     => Summary::metrics($sidSingle),
    ];
    $singleOk = true;
    foreach ($singleChain as $name => $res) {
        if (!is_array($res) || !isset($res['run_id']) && $name !== 'Summary') {
            $singleOk = false;
        }
        if (isset($res['run_id'])) {
            $GLOBALS['RUN_IDS'][] = (int) $res['run_id'];
        }
    }
    t_ok($singleOk, '单条场次全部算法返回合法结构');
    t_ok((int) $singleChain['Cleaner']['rows'] === 1, '单条场次 Cleaner.rows = 1', 'rows=' . $singleChain['Cleaner']['rows']);
    t_ok((int) $singleChain['Anomaly']['count'] === 0, '单条场次异常数为 0');
    t_ok($singleChain['Summary']['session']['ended_at'] === '', 'ended_at=NULL 时 Summary 返回空字符串而非报错');

    // NULL / 非法数值的数值工具路径（DB 列 NOT NULL，NULL 只能来自上游数组或历史行）
    t_ok(Series::num(null) === 0.0, 'Series::num(null) = 0');
    t_ok(Series::r(null) === 0.0, 'Series::r(null) = 0');
    t_ok(Series::r(INF) === 0.0 && Series::r(NAN) === 0.0, 'Series::r(INF/NAN) 归 0');
    t_ok(Series::safeDiv(1, 0) === 0.0, 'Series::safeDiv 除零返回 0');
    t_ok(Series::mean([]) === 0.0 && Series::sd([]) === 0.0, '空数组均值/标准差 = 0');

    // ---------------------------------------------------------------- 汇总数字
    t_alive('落库校验阶段前');
    t_head('数据库落库校验');
    $dbRun = (int) Db::value(
        'SELECT COUNT(*) FROM analysis_run WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    $dbAnom = (int) Db::value(
        'SELECT COUNT(*) FROM anomaly_event WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    $dbPeak = (int) Db::value(
        'SELECT COUNT(*) FROM peak_valley WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    $dbSeg = (int) Db::value(
        'SELECT COUNT(*) FROM segment_result WHERE session_id IN (' . implode(',', array_fill(0, count($sessionIds), '?')) . ')',
        $sessionIds
    );
    t_ok($dbRun >= 50, 'analysis_run 落库条数充足', 'runs=' . $dbRun);
    t_ok($dbAnom >= 1, 'anomaly_event 有落库', 'rows=' . $dbAnom);
    t_ok($dbPeak >= 1, 'peak_valley 有落库', 'rows=' . $dbPeak);
    t_ok($dbSeg >= 1, 'segment_result 有落库', 'rows=' . $dbSeg);
    t_note("落库统计：analysis_run=${dbRun}，anomaly_event=${dbAnom}，peak_valley=${dbPeak}，segment_result=$dbSeg");

    $types = array_map('strval', array_column(
        Db::all('SELECT DISTINCT type FROM analysis_run WHERE session_id IN ('
            . implode(',', array_fill(0, count($sessionIds), '?')) . ')', $sessionIds),
        'type'
    ));
    sort($types);
    t_note('analysis_run 覆盖 type：' . implode(',', $types));
    $needTypes = ['anomaly', 'clean', 'cluster', 'corr', 'feature', 'forecast', 'funnel', 'peak', 'regression', 'segment'];
    $missingTypes = array_values(array_diff($needTypes, $types));
    t_ok($missingTypes === [], 'analysis_run 覆盖契约要求的 10 种 type', '缺：' . implode(',', $missingTypes));

    // 哨兵 3：全部算法跑完后数据仍在（证明上面所有落库校验读的是本次数据）
    t_check_alive($sessionIds, $expectedFacts, '全部算法执行完毕后');
} catch (TDataLost $e) {
    // 环境冲突：别人重置了数据库，本次结果作废（退出码 3），不算算法失败
    $GLOBALS['T']['datalost'] = $e->getMessage();
    echo "\n[环境冲突] " . $e->getMessage() . "\n";
} catch (\Throwable $e) {
    echo "\n[主流程异常] " . get_class($e) . ': ' . $e->getMessage()
        . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
    t_ok(false, '测试主流程异常', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // ---------------------------------------------------------------- 清理
    t_head('清理测试数据');
    $stat = t_purge_tag($TAG);
    // 兜底：删除本次调用产生、但 session_id 不在测试场次里的 analysis_run（例如 Regression 对不存在房间的调用）
    $runIds = array_values(array_filter(array_map('intval', $GLOBALS['RUN_IDS'])));
    if ($runIds !== []) {
        foreach (array_chunk($runIds, 200) as $chunk) {
            [$ph, $pv] = t_where_in($chunk);
            $stat['analysis_run'] += Db::exec('DELETE FROM analysis_run WHERE id IN (' . $ph . ')', $pv);
        }
    }
    $residue = t_test_residue($TAG);
    t_ok($residue['rooms'] === 0 && $residue['sessions'] === 0 && $residue['facts'] === 0
        && $residue['processed'] === 0 && $residue['anomaly'] === 0 && $residue['runs'] === 0,
        '本次运行的测试数据已全部清理（房间/场次/事实/特征/异常/运行记录均为 0）', json_encode($residue));

    // 删除范围的安全性由「按 room_id 前缀删除」保证（永不按主键删），这里只做提示性核对：
    // 既有业务数据若在运行期间消失，通常是别的 agent 的重置脚本删的（我的删除条件不可能命中非 test-an 前缀）。
    $bizRoomsPresent = t_count_present('live_room', $bizRoomIdsBefore);
    $bizSessionsPresent = t_count_present('live_session', $bizSessionIdsBefore);
    t_note(sprintf('既有业务数据快照仍在：直播间 %d/%d、场次 %d/%d（少于快照通常是别的 agent 重置了库）',
        $bizRoomsPresent, count($bizRoomIdsBefore), $bizSessionsPresent, count($bizSessionIdsBefore)));

    t_note(sprintf('清理行数：analysis_run=%d anomaly_event=%d peak_valley=%d segment_result=%d forecast_result=%d '
        . 'metric_processed=%d metric_fact=%d live_session=%d live_room=%d',
        $stat['analysis_run'], $stat['anomaly_event'], $stat['peak_valley'], $stat['segment_result'],
        $stat['forecast_result'], $stat['metric_processed'], $stat['metric_fact'],
        $stat['live_session'], $stat['live_room']));
}

// =====================================================================
// 结果
// =====================================================================
$t = $GLOBALS['T'];
echo "\n" . str_repeat('=', 66) . "\n";
if (!empty($t['datalost'])) {
    // 环境冲突优先于普通断言：本次运行的断言结果不可信，直接以退出码 3 报告
    echo "结果：本次运行作废（外部进程清空了测试数据）✘\n";
    echo "原因：" . $t['datalost'] . "\n";
    echo "处理：等别的 agent 的灌数/重置脚本跑完后重跑本测试即可。\n";
    exit(3);
}
if ($t['fails'] !== []) {
    echo "失败项（" . count($t['fails']) . "）：\n";
    foreach ($t['fails'] as $i => $msg) {
        echo '  ' . ($i + 1) . ') ' . $msg . "\n";
    }
    echo str_repeat('=', 66) . "\n";
}
printf("断言：通过 %d，失败 %d\n", $t['pass'], $t['fail']);
echo ($t['fail'] === 0 ? "结果：全部通过 ✔\n" : "结果：存在失败 ✘\n");
exit($t['fail'] === 0 ? 0 : 1);

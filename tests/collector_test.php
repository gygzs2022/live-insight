<?php
declare(strict_types=1);

/**
 * 采集与入库层自测（tests/collector_test.php）
 *
 * 覆盖点：
 *  1) Mock 采集器的可复现性、时长约束、曲线守恒、GMV 滞后；
 *  2) SessionIngestor 的落库行数、幂等（重复导入行数不增、session.id 不变）、补零、聚合、比率防除零、失败回滚与 ingest_job 记录；
 *  3) CSV 通道：UTF-8(BOM) 与 GBK 各一份（含 1 行坏数据）、中英文表头、缺列、逐行错误、低有效率整批拒绝；
 *  4) 官方 API 通道无凭据时**抛异常**而非返回伪造数据；浏览器通道默认关闭；
 *  5) CLI（bin/collect.php）冒烟：--list / --self-test / --dry-run。
 *
 * 数据命名：所有测试直播间 room_id 以 test- 或 mock- 开头，测试前后各清理一次，
 *           绝不触碰既有业务数据。
 *
 * 运行：& 'D:\AIreport\runtime\php\php.exe' tests\collector_test.php
 * 退出码：0=全部通过，1=存在失败。
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;
use App\Services\Collector\CollectorRegistry;
use App\Services\Collector\CsvCollector;
use App\Services\Collector\DouyinApiCollector;
use App\Services\Collector\KuaishouApiCollector;
use App\Services\Collector\MockCollector;
use App\Services\Collector\BrowserCaptureCollector;
use App\Services\Collector\Support;
use App\Services\SessionIngestor;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅支持命令行运行\n");
    exit(1);
}

// =====================================================================
// 断言与输出
// =====================================================================
$GLOBALS['T'] = ['pass' => 0, 'fail' => 0, 'fails' => []];
$GLOBALS['TMP'] = [];

function t_ok(bool $cond, string $msg, string $extra = ''): bool
{
    if ($cond) {
        $GLOBALS['T']['pass']++;
        echo "  ✓ " . $msg . "\n";
        return true;
    }
    $GLOBALS['T']['fail']++;
    $GLOBALS['T']['fails'][] = $msg . ($extra !== '' ? '  [' . $extra . ']' : '');
    echo "  ✗ " . $msg . ($extra !== '' ? "  [" . $extra . "]" : '') . "\n";
    return false;
}

function t_eq($actual, $expected, string $msg): void
{
    t_ok($actual == $expected, $msg, 'actual=' . var_export($actual, true) . ' expected=' . var_export($expected, true));
}

function section(string $title): void
{
    echo "\n" . str_repeat('─', 76) . "\n";
    echo "■ " . $title . "\n";
    echo str_repeat('─', 76) . "\n";
}

/**
 * 断言会抛异常，并检查消息关键字；返回异常对象（未抛出则记失败并返回 null）。
 *
 * @param string[] $needles 消息里必须包含的关键字
 */
function t_throws(string $label, callable $fn, array $needles = []): ?\Throwable
{
    try {
        $ret = $fn();
        t_ok(false, $label . '：应抛异常但正常返回', 'return=' . var_export(
            is_array($ret) ? array_keys($ret) : $ret,
            true
        ));
        return null;
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $missing = [];
        foreach ($needles as $n) {
            if (!str_contains($msg, $n)) {
                $missing[] = $n;
            }
        }
        $ok = $missing === [];
        t_ok($ok, $label . '：抛出 ' . (new \ReflectionClass($e))->getShortName(), $ok ? '' : '缺关键字 ' . implode('|', $missing) . '；消息=' . $msg);
        return $e;
    }
}

function q(string $sql, array $params = []): array
{
    return Db::all($sql, $params);
}

function one(string $sql, array $params = [])
{
    return Db::one($sql, $params);
}

function val(string $sql, array $params = [], $default = 0)
{
    return Db::value($sql, $params, $default);
}

/** 清理 room_id 前缀匹配的测试数据（live_room / live_session / metric_* / ingest_job） */
function cleanup(string $prefix): int
{
    return SessionIngestor::purgeRooms($prefix);
}

/** 跑一次 CLI，返回 ['code','out','err'] */
function run_cli(array $args): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/collect.php');
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg((string) $a);
    }
    $descr = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $descr, $pipes);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => '', 'err' => 'proc_open 失败'];
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => trim($out), 'err' => trim($err)];
}

function tmp_file(string $name, string $content): string
{
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'live-insight-' . $name;
    file_put_contents($path, $content);
    $GLOBALS['TMP'][] = $path;
    return $path;
}

// =====================================================================
// 0. 环境与残留清理
// =====================================================================
section('0. 环境检查与残留清理');

t_ok(PHP_VERSION_ID >= 80100, 'PHP 版本 ≥ 8.1（实际 ' . PHP_VERSION . '）');
try {
    t_eq((int) val('SELECT 1'), 1, '数据库连接可用（live_insight）');
} catch (\Throwable $e) {
    t_ok(false, '数据库连接可用', $e->getMessage());
    echo "\n数据库不可用，终止测试。\n";
    exit(1);
}
foreach (['live_room', 'live_session', 'metric_fact', 'metric_processed', 'ingest_job'] as $tbl) {
    t_ok(Db::tableExists($tbl), '表 ' . $tbl . ' 存在');
}
t_ok(extension_loaded('mbstring'), 'mbstring 扩展已加载（GBK 转码依赖）');
t_ok(extension_loaded('curl'), 'curl 扩展已加载（官方 API 通道依赖）');

$pre = cleanup('test-col-') + cleanup('mock-col-');
echo "  · 清理上一轮遗留测试数据：" . $pre . " 条关联记录\n";

// =====================================================================
// 1. Mock 采集器
// =====================================================================
section('1. Mock 采集器：可复现、时长约束、曲线守恒');

$mockCfg = [
    'platform'   => 'douyin',
    'room_id'    => 'mock-col-001',
    'room_name'  => '测试直播间-羽绒服',
    'anchor'     => '测试主播',
    'category'   => '服饰内衣',
    'seed'       => 42,
    'date'       => '2026-11-10',
    'start_time' => '20:00',
    'duration'   => 45,
];

$p1 = MockCollector::collect($mockCfg);
$p2 = MockCollector::collect($mockCfg);
t_ok(json_encode($p1) === json_encode($p2), '同 seed 两次采集结果逐字节一致');

$p3 = MockCollector::collect(array_merge($mockCfg, ['seed' => 43]));
t_ok(json_encode($p1) !== json_encode($p3), '换 seed 结果不同（确实是随机源而非常量）');

$m = $p1['metrics'];
t_eq(count($m), 45, '分钟数 = duration（45）');
t_eq($m[0]['minute_idx'], 0, '首条 minute_idx = 0');
t_eq($m[44]['minute_idx'], 44, '末条 minute_idx = duration-1');
t_eq($p1['session']['started_at'], '2026-11-10 20:00:00', 'started_at 取自 date+start_time');

// 时长约束 40~240
$short = MockCollector::collect(array_merge($mockCfg, ['duration' => 10]));
$long = MockCollector::collect(array_merge($mockCfg, ['duration' => 999]));
t_eq(count($short['metrics']), 40, 'duration=10 被夹到下限 40 分钟');
t_eq(count($long['metrics']), 240, 'duration=999 被夹到上限 240 分钟');

// 曲线守恒：online[i] = online[i-1] + entering - leaving
$consOk = true;
for ($i = 1; $i < count($m); $i++) {
    $expect = $m[$i - 1]['online_viewers'] + $m[$i]['entering'] - $m[$i]['leaving'];
    if ($expect !== $m[$i]['online_viewers']) {
        $consOk = false;
        break;
    }
}
t_ok($consOk, '在线人数逐分钟守恒（online = prev + entering - leaving）');
t_ok($m[0]['online_viewers'] > 0, '首分钟在线人数 > 0', (string) $m[0]['online_viewers']);

// 场次聚合与分钟序列一致
$sumEnter = array_sum(array_column($m, 'entering'));
$sumGmv = round(array_sum(array_column($m, 'gmv')), 2);
t_eq($p1['session']['viewers_total'], $sumEnter + $m[0]['online_viewers'], 'viewers_total = Σentering + 首分钟在线');
t_ok(abs($p1['session']['gmv'] - $sumGmv) < 0.011, 'session.gmv = Σ分钟 gmv', $p1['session']['gmv'] . ' vs ' . $sumGmv);
$peakExp = max(array_column($m, 'online_viewers'));
t_eq($p1['session']['peak_online'], $peakExp, 'peak_online = max(online_viewers)');
$avgExp = (int) round(array_sum(array_column($m, 'online_viewers')) / count($m));
t_eq($p1['session']['avg_online'], $avgExp, 'avg_online = mean(online_viewers)');

// GMV 滞后于成交链路 1~2 分钟：找出「点击 → 成交金额」相关性最高的位移
$on = array_column($m, 'online_viewers');
$gm = array_column($m, 'gmv');
$ck = array_column($m, 'product_clicks');
$corr = static function (array $a, array $b): float {
    $n = min(count($a), count($b));
    if ($n < 4) {
        return 0.0;
    }
    $a = array_slice($a, 0, $n);
    $b = array_slice($b, 0, $n);
    $ma = array_sum($a) / $n;
    $mb = array_sum($b) / $n;
    $num = 0.0;
    $da = 0.0;
    $db = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $num += ($a[$i] - $ma) * ($b[$i] - $mb);
        $da += ($a[$i] - $ma) ** 2;
        $db += ($b[$i] - $mb) ** 2;
    }
    return ($da > 0 && $db > 0) ? $num / sqrt($da * $db) : 0.0;
};
$bestLag = 0;
$bestR = -2.0;
$lagReport = [];
for ($lag = 0; $lag <= 3; $lag++) {
    $r = $corr(array_slice($ck, 0, count($ck) - $lag), array_slice($gm, $lag));
    $lagReport[] = 'L' . $lag . '=' . round($r, 3);
    if ($r > $bestR) {
        $bestR = $r;
        $bestLag = $lag;
    }
}
t_ok(in_array($bestLag, [1, 2], true), 'GMV 相对点击滞后 ' . $bestLag . ' 分钟（要求 1~2）：' . implode(' ', $lagReport));
$onGmvCorr = abs($corr($on, $gm));
t_ok($onGmvCorr > 0.2, 'GMV 与在线人数正相关（r=' . round($onGmvCorr, 3) . '）');

// 点击率不应超过 100%（曾出现过的回归点）
$clickRate = $p1['session']['click_count'] / max(1, $p1['session']['uv']);
t_ok($clickRate < 1.0, '点击率 < 100%（' . round($clickRate * 100, 2) . '%）');

// config 字段生效
t_eq($p1['room']['room_id'], 'mock-col-001', 'config.room_id 生效');
t_eq($p1['room']['room_name'], '测试直播间-羽绒服', 'config.room_name 生效');
t_eq($p1['room']['anchor_name'], '测试主播', 'config.anchor 生效');
t_eq($p1['room']['platform'], 'douyin', 'config.platform 生效');
t_eq($p1['session']['source'], 'mock', 'payload.session.source = mock');
t_ok(str_starts_with((string) $p1['session']['source_ref'], 'mock:seed='), 'source_ref 可回溯到 seed：' . $p1['session']['source_ref']);

// =====================================================================
// 2. 入库：行数 / 幂等 / 聚合 / 补零 / 失败
// =====================================================================
section('2. SessionIngestor：落库、幂等、聚合、补零');

$r1 = SessionIngestor::ingest($p1, 'mock', ['note' => 'tests/collector_test.php']);
$sid = (int) $r1['session_id'];
t_ok($r1['created'] === true, '首次导入 created=true');
t_eq((int) $r1['rows'], 45, '返回值 rows = 45（写入行数 = 数据行数）');
t_eq((int) $r1['rows_fail'], 0, '返回值 rows_fail = 0');
$sessionPk = (int) $r1['room_id'];

t_eq((int) val('SELECT COUNT(*) FROM live_session WHERE id = ?', [$sid]), 1, 'live_session 新增 1 行');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sid]), 45, 'metric_fact 45 行（= 文件数据行数）');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ? AND is_filled = 1', [$sid]), 0, '无缺失分钟 → is_filled=1 的行数为 0');
t_eq((int) val('SELECT COUNT(*) FROM ingest_job WHERE id = ?', [$r1['job_id']]), 1, 'ingest_job 已记录');
$job = one('SELECT status, rows_total, rows_ok, rows_fail, message FROM ingest_job WHERE id = ?', [$r1['job_id']]);
t_eq($job['status'], 'done', 'ingest_job.status = done');
t_eq((int) $job['rows_total'], 45, 'ingest_job.rows_total = 45');
t_eq((int) $job['rows_ok'], 45, 'ingest_job.rows_ok = 45');
t_eq((int) $job['rows_fail'], 0, 'ingest_job.rows_fail = 0');
t_ok(mb_strlen((string) $job['message']) > 0, 'ingest_job.message 非空：' . $job['message']);

// 聚合结果 = 由 metric_fact 现算
$facts = q('SELECT * FROM metric_fact WHERE session_id = ? ORDER BY minute_idx', [$sid]);
$expPeak = max(array_map('intval', array_column($facts, 'online_viewers')));
$expAvg = (int) round(array_sum(array_map('intval', array_column($facts, 'online_viewers'))) / count($facts));
$expViewers = array_sum(array_map('intval', array_column($facts, 'entering'))) + (int) $facts[0]['online_viewers'];
$expGmv = round(array_sum(array_map('floatval', array_column($facts, 'gmv'))), 2);
$expOrders = array_sum(array_map('intval', array_column($facts, 'orders')));
$expClicks = array_sum(array_map('intval', array_column($facts, 'product_clicks')));

$sess = one('SELECT * FROM live_session WHERE id = ?', [$sid]);
t_eq((int) $sess['peak_online'], $expPeak, 'peak_online 由分钟序列计算（' . $expPeak . '）');
t_eq((int) $sess['avg_online'], $expAvg, 'avg_online 由分钟序列计算（' . $expAvg . '）');
t_eq((int) $sess['viewers_total'], $expViewers, 'viewers_total = Σentering + 首分钟在线（' . $expViewers . '）');
t_ok(abs((float) $sess['gmv'] - $expGmv) < 0.011, 'gmv = Σ分钟 gmv（' . $expGmv . '）');
t_eq((int) $sess['order_count'], $expOrders, 'order_count = Σ orders（' . $expOrders . '）');
t_eq((int) $sess['click_count'], $expClicks, 'click_count = Σ product_clicks（' . $expClicks . '）');

$uv = (int) $sess['uv'];
t_ok($uv > 0, 'uv > 0（' . $uv . '）');
$expCvr = round($expOrders / $uv, 4);
$expCtr = round($expClicks / $uv, 4);
t_eq(round((float) $sess['conversion_rate'], 4), $expCvr, 'conversion_rate = order_count/uv（' . $expCvr . '）');
t_eq(round((float) $sess['click_rate'], 4), $expCtr, 'click_rate = click_count/uv（' . $expCtr . '）');
t_eq($sess['source'], 'mock', 'live_session.source = mock');
t_eq($sess['room_id'], $sessionPk, 'live_session.room_id 指向 live_room.id');

$roomRow = one('SELECT * FROM live_room WHERE id = ?', [$sessionPk]);
t_eq($roomRow['room_id'], 'mock-col-001', 'live_room.room_id 保存平台侧编号');
t_eq($roomRow['room_name'], '测试直播间-羽绒服', 'live_room.room_name 正确');

// --- 幂等：重复导入
$beforeSessionId = $sid;
$beforeNos = q('SELECT id FROM metric_fact WHERE session_id = ? ORDER BY id', [$sid]);
$r2 = SessionIngestor::ingest($p1, 'mock', ['note' => 'repeat']);
t_eq((int) $r2['session_id'], $beforeSessionId, '重复导入：session_id 不变（' . $beforeSessionId . '）');
t_ok($r2['created'] === false, '重复导入：created=false（命中已有场次）');
t_eq((int) val('SELECT COUNT(*) FROM live_session WHERE id = ?', [$sid]), 1, '重复导入：live_session 仍为 1 行');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sid]), 45, '重复导入：metric_fact 仍为 45 行（行数不增）');
t_eq((int) val('SELECT COUNT(*) FROM live_room WHERE room_id = ? AND platform = ?', ['mock-col-001', 'douyin']), 1, '重复导入：live_room 不重复（按 platform+room_id 去重）');
$dupGroups = (int) val('SELECT COUNT(*) FROM (SELECT minute_idx FROM metric_fact WHERE session_id = ? GROUP BY minute_idx HAVING COUNT(*) > 1) t', [$sid]);
t_eq($dupGroups, 0, '重复导入：无重复 minute_idx（先删后写生效）');
$jobsDone = (int) val('SELECT COUNT(*) FROM ingest_job WHERE session_id = ? AND status = ?', [$sid, 'done']);
t_ok($jobsDone >= 2, '重复导入各自留下一条 done 任务记录（当前 ' . $jobsDone . ' 条）');
t_eq(
    (int) val('SELECT COUNT(*) FROM live_session WHERE room_id = ? AND started_at = ?', [$sessionPk, '2026-11-10 20:00:00']),
    1,
    '同 room+started_at 只有一场（UNIQUE 约束未被绕过）'
);

// --- 补零：挖掉第 10 分钟
$gap = $p1;
unset($gap['metrics'][10]);
$gap['metrics'] = array_values($gap['metrics']);
$pGap = MockCollector::collect(array_merge($mockCfg, ['room_id' => 'mock-col-002', 'seed' => 7, 'duration' => 45]));
$pGap['metrics'] = $gap['metrics'];
$rGap = SessionIngestor::ingest($pGap, 'mock');
$sidGap = (int) $rGap['session_id'];
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sidGap]), 45, '缺 1 分钟 → 补零后仍 45 行');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ? AND is_filled = 1', [$sidGap]), 1, 'is_filled=1 恰好 1 行');
$fillRow = one('SELECT * FROM metric_fact WHERE session_id = ? AND is_filled = 1', [$sidGap]);
t_eq((int) $fillRow['minute_idx'], 10, '补零行落在缺失的 minute_idx=10');
t_eq((int) $fillRow['online_viewers'], 0, '补零行指标为 0（不编造数值）');
t_ok((int) $rGap['rows'] === 45, '返回值 rows 含补零行（45）', (string) $rGap['rows']);

// --- 空 metrics：用场次级数据落库
$sessionOnly = [
    'room'    => ['platform' => 'kuaishou', 'room_id' => 'test-col-session-only', 'room_name' => '场次级导入', 'anchor_name' => 'A'],
    'session' => [
        'started_at'   => '2026-11-11 21:00:00',
        'ended_at'     => '2026-11-11 23:00:00',
        'uv'           => 8000,
        'viewers_total' => 12000,
        'gmv'          => 66666.66,
        'order_count'  => 400,
        'click_count'  => 2000,
        'likes'        => 900,
        'title'        => '只有场次数据',
    ],
    'metrics' => [],
];
$rS = SessionIngestor::ingest($sessionOnly, 'manual');
$sidS = (int) $rS['session_id'];
t_ok($rS['created'] === true, '空 metrics 也能落库（created=true）');
t_eq((int) $rS['rows'], 0, '空 metrics：rows=0');
$sessS = one('SELECT * FROM live_session WHERE id = ?', [$sidS]);
t_ok(abs((float) $sessS['gmv'] - 66666.66) < 0.011, '场次级 gmv 原样落库（' . $sessS['gmv'] . '）');
t_eq((int) $sessS['order_count'], 400, '场次级 order_count 落库');
t_eq(round((float) $sessS['conversion_rate'], 4), 0.05, 'conversion_rate = 400/8000 = 0.05（无分钟数据也计算）');
t_eq(round((float) $sessS['click_rate'], 4), 0.25, 'click_rate = 2000/8000 = 0.25');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sidS]), 0, '空 metrics：metric_fact 无行');

// --- uv=0：禁止除零
$noUv = $p1;
$noUv['room']['room_id'] = 'test-col-nouv';
$noUv['session']['uv'] = 0;
$noUv['session']['started_at'] = '2026-11-12 20:00:00';
$noUv['session']['ended_at'] = '2026-11-12 20:45:00';
$rNoUv = SessionIngestor::ingest($noUv, 'mock');
$sessNoUv = one('SELECT * FROM live_session WHERE id = ?', [$rNoUv['session_id']]);
t_eq(round((float) $sessNoUv['conversion_rate'], 4), 0.0, 'uv=0 → conversion_rate = 0（未除零）');
t_eq(round((float) $sessNoUv['click_rate'], 4), 0.0, 'uv=0 → click_rate = 0（未除零）');
t_eq((int) $sessNoUv['uv'], 0, 'uv=0 时保持 0，不臆造 uv');

// --- 失败场景
$bad = $p1;
$bad['session']['started_at'] = '2026-11-10 25:00';   // 小时越界，不存在的时间
t_throws('开播时间非法（25 点不存在）', static fn() => SessionIngestor::ingest($bad, 'mock'), ['started_at', 'Y-m-d H:i:s']);

$bad2 = $p1;
$bad2['session']['started_at'] = 'not-a-date';
t_throws('开播时间非法（非日期字符串）', static fn() => SessionIngestor::ingest($bad2, 'mock'), ['started_at']);

// 常见写法容错：斜杠日期被规范化入库（而不是被拒或原样存字符串）
$slash = $p1;
$slash['room']['room_id'] = 'test-col-slash';
$slash['session']['started_at'] = '2026/11/10 20:00';
$slash['session']['ended_at'] = '2026/11/10 20:45';
$rSlash = SessionIngestor::ingest($slash, 'mock');
t_eq(
    one('SELECT started_at FROM live_session WHERE id = ?', [$rSlash['session_id']])['started_at'],
    '2026-11-10 20:00:00',
    '2026/11/10 20:00 被规范化为 Y-m-d H:i:s 后入库'
);

$noRoom = $p1;
$noRoom['room']['room_id'] = '';
t_throws('缺少直播间编号', static fn() => SessionIngestor::ingest($noRoom, 'mock'), ['room_id']);

$badNums = $p1;
$badNums['room']['room_id'] = 'test-col-badnums';
foreach ($badNums['metrics'] as $i => $row) {
    $badNums['metrics'][$i]['online_viewers'] = 'abc';
}
t_throws('分钟数值全部非法', static fn() => SessionIngestor::ingest($badNums, 'mock'), ['无效']);

$neg = $p1;
$neg['room']['room_id'] = 'test-col-neg';
$neg['metrics'][0]['gmv'] = -100;
try {
    $rNeg = SessionIngestor::ingest($neg, 'mock');
    t_eq((int) $rNeg['rows_fail'], 1, '负数金额的行被逐行拒绝（rows_fail=1），不整批失败');
    t_eq((int) $rNeg['rows'], 45, '被拒的那一分钟仍补 0 占位，序列保持连续（45 行）');
    t_eq((int) $rNeg['filled'], 1, '被拒行对应的分钟标记为补零（is_filled=1）');
} catch (\Throwable $e) {
    t_ok(false, '负数金额应逐行拒绝而非整批抛错', $e->getMessage());
}

// 事务回滚：失败任务必须留下 failed 记录，且不产生脏 session
$failedJobs = (int) val("SELECT COUNT(*) FROM ingest_job WHERE status = 'failed'");
t_ok($failedJobs >= 1, '失败场景写入 ingest_job(status=failed)（当前 ' . $failedJobs . ' 条）');
t_eq((int) val('SELECT COUNT(*) FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE r.room_id = ?', ['test-col-badnums']), 0, '失败导入未留下脏场次（已回滚）');

// =====================================================================
// 3. CSV 通道
// =====================================================================
section('3. CSV 通道：UTF-8(BOM) / GBK、坏行容错、错误收集');

$csvHeader = "分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注\n";
$csvRows = '';
$expectValid = 0;
$badRowNo = 0;
for ($i = 0; $i < 12; $i++) {
    $ts = sprintf('2026-11-13 20:%02d:00', $i);
    if ($i === 7) {                        // 故意坏一行：在线人数不是数字
        $csvRows .= $i . ',' . $ts . ',abc,900,300,300,20,4000.00,50,200,15,40' . "\n";
        $badRowNo = $i + 2;                // 表头占第 1 行
        continue;
    }
    $online = 2600 + $i * 120;
    $gmv = $i === 3 ? '"1,520.00"' : number_format(1200 + $i * 80, 2, '.', '');
    $csvRows .= implode(',', [
        $i, $ts, $online, 900 + $i * 10, 300, 210 + $i * 5, 8 + $i, $gmv, 45 + $i, 180 + $i * 3, 12, 30 + $i,
    ]) . "\n";
    $expectValid++;
}
$csvUtf8NoBom = $csvHeader . $csvRows;
$csvUtf8 = "\xEF\xBB\xBF" . $csvUtf8NoBom;

$parsed = CsvCollector::parse($csvUtf8, ['room_id' => 'test-col-csv-utf8', 'started_at' => '2026-11-13 20:00:00']);
t_eq($parsed['total'], 12, 'CSV 行数统计 = 12 条数据行');
t_eq(count($parsed['metrics']), $expectValid, '有效行 = ' . $expectValid . '（1 行坏数据被剔除）');
t_eq(count($parsed['errors']), 1, '错误清单恰好 1 条');
$err0 = $parsed['errors'][0];
t_eq((int) $err0['line'], $badRowNo, '错误定位到文件行号（第 ' . $badRowNo . ' 行）');
t_ok(str_contains($err0['reason'], '不是数字'), '错误原因说明清楚：' . $err0['reason']);
t_eq($parsed['encoding'], 'utf-8', 'UTF-8(BOM) 编码识别正确');
$row3 = null;
foreach ($parsed['metrics'] as $row) {
    if ((int) $row['minute_idx'] === 3) {
        $row3 = $row;
    }
}
t_ok($row3 !== null && abs((float) $row3['gmv'] - 1520.00) < 0.001, '带引号千分位 "1,520.00" 被清洗为 1520.00');

// 走 collect()（而不是裸 parse），这样 payload.report 里的「文件行数 + 坏行」会进 ingest_job
$csvPayload = CsvCollector::collect([
    'content'    => $csvUtf8,
    'room_id'    => 'test-col-csv-utf8',
    'started_at' => '2026-11-13 20:00:00',
]);
t_eq($csvPayload['report']['rows_total'], 12, 'collect 带回解析报告（rows_total=12）');
t_eq(count($csvPayload['report']['errors']), 1, 'collect 带回逐行错误 1 条');
$rCsv = SessionIngestor::ingest($csvPayload, 'csv');
$sidCsv = (int) $rCsv['session_id'];
t_eq((int) $rCsv['rows'], 12, 'CSV 入库行数 = 12（11 条有效 + 缺失的第 7 分钟补 0）');
t_eq((int) $rCsv['filled'], 1, '补零 1 分钟（坏行对应的 minute_idx=7）');
t_eq((int) $rCsv['rows_fail'], 1, 'CSV 入库 rows_fail = 1（解析期坏行被记录）');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sidCsv]), 12, 'CSV → metric_fact 12 行');
$jobCsv = one('SELECT rows_total, rows_ok, rows_fail, message FROM ingest_job WHERE id = ?', [$rCsv['job_id']]);
t_eq((int) $jobCsv['rows_total'], 12, 'CSV job.rows_total = 12（文件数据行数，AC-ING-01）');
t_eq((int) $jobCsv['rows_ok'], $expectValid, 'CSV job.rows_ok = ' . $expectValid . '（有效源行，ok+fail=total）');
t_eq((int) $jobCsv['rows_fail'], 1, 'CSV job.rows_fail = 1（含解析期坏行）');
t_ok(str_contains((string) $jobCsv['message'], '12'), 'CSV job.message 说明写入行数：' . $jobCsv['message']);
$csvJobDetail = (string) one('SELECT detail FROM ingest_job WHERE id = ?', [$rCsv['job_id']])['detail'];
t_ok(str_contains($csvJobDetail, '不是数字'), 'CSV job.detail 保存坏行原因（可审计）');

// 幂等：同 CSV 再导一次
$rCsv2 = SessionIngestor::ingest($parsed, 'csv');
t_eq((int) $rCsv2['session_id'], $sidCsv, 'CSV 重复导入 session_id 不变');
t_eq((int) val('SELECT COUNT(*) FROM metric_fact WHERE session_id = ?', [$sidCsv]), 12, 'CSV 重复导入行数不增（仍 12）');

// --- GBK 文件（走 path）：真实 GBK 导出没有 BOM
$gbk = mb_convert_encoding($csvUtf8NoBom, 'GB18030', 'UTF-8');
$gbkPath = tmp_file('test-gbk.csv', $gbk);
$pGbk = CsvCollector::collect(['path' => $gbkPath, 'room_id' => 'test-col-csv-gbk', 'started_at' => '2026-11-13 20:00:00']);
t_ok(in_array($pGbk['session']['source'], ['csv'], true), 'GBK 文件采集成功，source=csv');
t_eq(count($pGbk['metrics']), $expectValid, 'GBK 文件有效行 = ' . $expectValid);
t_eq($pGbk['room']['room_id'], 'test-col-csv-gbk', 'GBK 文件 room_id 来自配置');
$rGbk = SessionIngestor::ingest($pGbk, 'csv');
t_eq((int) $rGbk['rows'], 12, 'GBK 文件入库行数 = 12（含补零）');
t_eq((int) $rGbk['rows_fail'], 1, 'GBK 文件 rows_fail = 1');
$gbkSess = one('SELECT title, started_at FROM live_session WHERE id = ?', [$rGbk['session_id']]);
t_eq($gbkSess['started_at'], '2026-11-13 20:00:00', 'GBK 文件 started_at 正确落库（转码未破坏数据）');

// --- 缺列容错：只有 6 列、英文表头、无时间列
$minimal = "minute,online_viewers,orders,gmv,likes,comments\n"
    . "0,1200,10,1200.00,50,5\n"
    . "1,1500,14,1800.00,60,7\n";
$pMin = CsvCollector::collect([
    'content'    => $minimal,
    'room_id'    => 'test-col-csv-minimal',
    'started_at' => '2026-11-14 20:00:00',
    'platform'   => 'kuaishou',
]);
t_eq(count($pMin['metrics']), 2, '缺列容错：6 列英文表头也能导入 2 行');
t_eq((int) $pMin['metrics'][0]['online_viewers'], 1200, '6 列 CSV：online_viewers 解析正确');
t_eq((float) $pMin['metrics'][1]['gmv'], 1800.0, '6 列 CSV：gmv 解析正确');
$rMin = SessionIngestor::ingest($pMin, 'csv');
t_eq(
    one('SELECT ts FROM metric_fact WHERE session_id = ? AND minute_idx = 1', [$rMin['session_id']])['ts'],
    '2026-11-14 20:01:00',
    '6 列 CSV：无时间列时由 started_at + minute_idx 推算 ts 落库'
);

// --- 低有效率整批拒绝（10 行里只有 3 行有效 = 30% < 40%）
$badCsv = $csvHeader;
for ($i = 0; $i < 10; $i++) {
    if ($i < 3) {
        $badCsv .= $i . ',2026-11-13 21:0' . $i . ':00,1200,800,0,100,5,900.00,10,50,3,4' . "\n";
    } else {
        $badCsv .= $i . ',2026-11-13 21:0' . $i . ':00,abc,0,0,0,0,0,0,0,0,0' . "\n";
    }
}
t_throws(
    '有效行 <40% 时整批拒绝',
    static fn() => CsvCollector::parse($badCsv, ['room_id' => 'test-col-csv-bad']),
    ['有效行不足', '40%']
);
t_throws(
    '低有效率异常含前几条错误明细',
    static fn() => CsvCollector::parse($badCsv, ['room_id' => 'test-col-csv-bad']),
    ['第 5 行', '不是数字']
);

// --- 表头全不可识别
t_throws(
    '表头无法识别时抛异常',
    static fn() => CsvCollector::parse("foo,bar,baz\n1,2,3\n", ['room_id' => 'test-col-csv-x']),
    ['表头']
);

// --- 缺 room_id 且无法推断
t_throws(
    'CSV 缺直播间编号',
    static fn() => CsvCollector::parse($csvHeader . $csvRows, ['started_at' => '2026-11-13 20:00:00']),
    ['直播间']
);

// --- GBK 内容（不落文件，直接传 content）：自动转码
$gbkContent = mb_convert_encoding($csvUtf8NoBom, 'GB18030', 'UTF-8');
$pGbkContent = CsvCollector::collect([
    'content'    => $gbkContent,
    'room_id'    => 'test-col-csv-gbk2',
    'started_at' => '2026-11-13 20:00:00',
]);
t_eq(count($pGbkContent['metrics']), $expectValid, 'GBK 内容（content 直传）自动转码后有效行 = ' . $expectValid);
t_eq($pGbkContent['metrics'][0]['online_viewers'], 2600, 'GBK 内容转码后数值列未错位');

// template() 可用：模板能被自己解析
$tplParsed = CsvCollector::parse(CsvCollector::template(), [
    'room_id'    => 'test-col-csv-template',
    'started_at' => '2026-11-10 20:00:00',
]);
t_ok(count($tplParsed['metrics']) >= 1, '内置 CSV 模板可被自身解析（' . count($tplParsed['metrics']) . ' 行）');

// =====================================================================
// 4. 官方 API / 浏览器通道：无凭据必须抛异常，不得伪造
// =====================================================================
section('4. 官方 API 与授权导出通道：无凭据必须报错，绝不返回假数据');

$e1 = t_throws(
    '抖音：无任何凭据时 collect 抛异常',
    static fn() => DouyinApiCollector::collect(['room_id' => '7123456789012345678']),
    ['缺少凭据', 'client_key', 'client_secret']
);
if ($e1 !== null) {
    echo "      · 真实文案：" . $e1->getMessage() . "\n";
    t_ok(str_contains($e1->getMessage(), 'developer.open-douyin.com'), '抖音报错含申请入口');
    t_ok(str_contains($e1->getMessage(), '不会返回任何模拟数据'), '抖音报错声明不返回模拟数据');
    t_ok($e1 instanceof \RuntimeException, '抖音报错类型为 RuntimeException');
}
$dyTest = DouyinApiCollector::selfTest([]);
t_ok($dyTest['ok'] === false, '抖音 selfTest 无凭据 → ok=false');
t_ok(str_contains($dyTest['message'], 'open-douyin.com'), '抖音 selfTest 给出申请入口');
$dyLog = implode("\n", $dyTest['log']);
t_ok(str_contains($dyLog, '权限'), '抖音 selfTest 说明所需权限');

$e2 = t_throws(
    '快手：无凭据时 collect 抛异常',
    static fn() => KuaishouApiCollector::collect(['room_id' => 'ks_123']),
    ['缺少凭据', 'app_id', 'app_secret', 'sign']
);
if ($e2 !== null) {
    echo "      · 真实文案：" . $e2->getMessage() . "\n";
    t_ok(str_contains($e2->getMessage(), 'open.kuaishou.com'), '快手报错含申请入口');
}
$ksTest = KuaishouApiCollector::selfTest(['room_id' => 'ks_123']);
t_ok($ksTest['ok'] === false, '快手 selfTest 无凭据 → ok=false');
t_ok(str_contains(implode("\n", $ksTest['log']), 'open.kuaishou.com'), '快手 selfTest 给出申请入口');

// 签名函数：同输入稳定、不同 secret 不同
$s1 = KuaishouApiCollector::sign(['app_id' => 'a1', 'app_secret' => 's1'], 'room', 1700000000);
$s2 = KuaishouApiCollector::sign(['app_id' => 'a1', 'app_secret' => 's1'], 'room', 1700000000);
$s3 = KuaishouApiCollector::sign(['app_id' => 'a1', 'app_secret' => 's2'], 'room', 1700000000);
t_ok($s1 === $s2 && strlen($s1) === 32, '快手 sign 稳定且为 32 位 MD5（' . substr($s1, 0, 8) . '…）');
t_ok($s1 !== $s3, '换 secret 后 sign 变化');

// 字段映射集中在 mapResponse()：用构造的响应验证（不联网、不伪造"真实数据"进库）
$dyRaw = [
    'data' => [
        'error_code' => 0,
        'data' => [
            'room_id'       => '7123',
            'room_name'     => '映射测试间',
            'anchor_name'   => '主播A',
            'started_at'    => '2026-11-10 20:00:00',
            'ended_at'      => '2026-11-10 20:02:00',
            'viewers_total' => 5000,
            'uv'            => 4200,
            'peak_online'   => 1500,
            'avg_online'    => 900,
            'avg_stay'      => 3.5,
            'gmv'           => 8888.88,
            'order_count'   => 120,
            'trend'         => [
                ['time' => '2026-11-10 20:00:00', 'online' => 800, 'enter' => 800, 'click' => 60, 'order' => 5, 'gmv' => 300.5],
                ['time' => '2026-11-10 20:01:00', 'online' => 1500, 'enter' => 900, 'leave' => 200, 'click' => 90, 'order' => 12, 'gmv' => 700.25],
            ],
        ],
    ],
];
$mapped = DouyinApiCollector::mapResponse($dyRaw, ['room_id' => '7123']);
t_eq($mapped['session']['started_at'], '2026-11-10 20:00:00', '抖音 mapResponse 解析 started_at');
t_eq((int) $mapped['session']['uv'], 4200, '抖音 mapResponse 解析 uv');
t_eq((int) $mapped['session']['peak_online'], 1500, '抖音 mapResponse 解析 peak_online');
t_eq((int) $mapped['session']['avg_stay_sec'], 210, '抖音 mapResponse 把 3.5（分钟）换算为 210 秒');
t_eq(count($mapped['metrics']), 2, '抖音 mapResponse 解析分钟序列 2 行');
t_eq((int) $mapped['metrics'][1]['online_viewers'], 1500, '抖音 mapResponse 解析分钟在线人数');
t_ok(abs((float) $mapped['metrics'][1]['gmv'] - 700.25) < 0.001, '抖音 mapResponse 解析分钟 gmv');

// 浏览器通道：默认关闭 → 拒绝执行
$browserCfg = BrowserCaptureCollector::sampleConfig();
$browserCfg['enabled'] = 0;
$e3 = t_throws(
    '授权导出：默认关闭时拒绝导入',
    static fn() => BrowserCaptureCollector::collect($browserCfg),
    ['未开启', 'enabled=false']
);
if ($e3 !== null) {
    echo "      · 真实文案：" . mb_substr($e3->getMessage(), 0, 160) . "…\n";
    t_ok(str_contains($e3->getMessage(), '合规'), '未开启报错说明合规原因');
    t_ok(str_contains($e3->getMessage(), '开启方式'), '未开启报错给开启方式');
}
$b2 = BrowserCaptureCollector::sampleConfig();
$b2['enabled'] = 1;
$b2['confirm_authorized'] = 0;
t_throws('授权导出：缺授权确认时拒绝', static fn() => BrowserCaptureCollector::collect($b2), ['confirm_authorized']);

$b3 = BrowserCaptureCollector::sampleConfig();
$b3['enabled'] = 1;
$b3['confirm_authorized'] = 1;
$b3['content'] = (string) json_encode(BrowserCaptureCollector::template(), JSON_UNESCAPED_UNICODE);
$pBrowser = BrowserCaptureCollector::collect($b3);
t_eq(count($pBrowser['metrics']), 3, '授权导出：开启后按模板结构解析 3 行');
t_eq($pBrowser['session']['source'], 'browser', '授权导出：source=browser');
t_ok($pBrowser['session']['source_ref'] !== '', '授权导出：source_ref 是文件哈希，便于审计');
$rBrowser = SessionIngestor::ingest($pBrowser, 'browser');
t_eq((int) $rBrowser['rows'], 3, '授权导出数据可入库（3 行）');
t_ok(
    str_contains((string) one('SELECT raw_json FROM live_session WHERE id = ?', [$rBrowser['session_id']])['raw_json'], 'authorization'),
    '授权导出：原始 JSON（含 authorization）写入 live_session.raw_json'
);
$bMissingAuth = BrowserCaptureCollector::template();
unset($bMissingAuth['authorization']);
$b4 = $b3;
$b4['content'] = (string) json_encode($bMissingAuth, JSON_UNESCAPED_UNICODE);
t_throws('授权导出：缺 authorization 时拒绝', static fn() => BrowserCaptureCollector::collect($b4), ['authorization']);

// 注册表
t_throws('注册表：未知通道', static fn() => CollectorRegistry::resolve('nope'), ['未知的采集通道']);
t_eq(CollectorRegistry::resolve('dy')['code'], 'douyin_api', '注册表：别名 dy → douyin_api');
t_eq(CollectorRegistry::resolve('ks')['code'], 'kuaishou_api', '注册表：别名 ks → kuaishou_api');
t_eq(CollectorRegistry::resolve('upload')['code'], 'csv', '注册表：别名 upload → csv');
t_eq(CollectorRegistry::resolve('browser_capture')['code'], 'browser', '注册表：别名 browser_capture → browser');
t_eq(CollectorRegistry::primary(), 'csv', '注册表：保底主通道 = csv');
$codes = CollectorRegistry::codes();
sort($codes);
t_eq($codes, ['browser', 'csv', 'douyin_api', 'kuaishou_api', 'mock'], '注册表：5 个通道全部注册');
foreach (CollectorRegistry::list() as $meta) {
    $keysOk = in_array('code', array_keys($meta), true) && in_array('config_fields', array_keys($meta), true);
    t_ok($keysOk && is_array($meta['config_fields']), '通道 ' . $meta['code'] . ' 元数据完整（config_fields 为数组）');
    $fieldsOk = true;
    foreach ($meta['config_fields'] as $f) {
        if (!isset($f['key'], $f['label'], $f['type'], $f['required'])) {
            $fieldsOk = false;
        }
    }
    t_ok($fieldsOk, '通道 ' . $meta['code'] . ' 的 configFields 元素符合契约 [key,label,type,required,...]');
}

// 统一调度：mock 走注册表也能入库
$pReg = CollectorRegistry::collect('demo', array_merge($mockCfg, ['room_id' => 'test-col-registry']));
$rReg = SessionIngestor::ingest($pReg, 'mock');
t_eq((int) $rReg['rows'], 45, '注册表调度 mock 别名 demo 可正常入库（45 行）');

// =====================================================================
// 5. CLI 冒烟
// =====================================================================
section('5. CLI（bin/collect.php）冒烟');

$cliList = run_cli(['--list']);
t_eq($cliList['code'], 0, '--list 退出码 0');
t_ok(str_contains($cliList['out'], 'csv') && str_contains($cliList['out'], '保底主通道'), '--list 列出通道且标注保底主通道');
t_ok(str_contains($cliList['out'], '必填'), '--list 给出必填项');

$cliSelf = run_cli(['--self-test']);
t_eq($cliSelf['code'], 0, '--self-test 退出码 0（内置通道正常，未配置通道属预期）');
t_ok(str_contains($cliSelf['out'], 'mock') && str_contains($cliSelf['out'], 'csv'), '--self-test 覆盖 mock 与 csv');
t_ok(str_contains($cliSelf['out'], '待配'), '--self-test 把未配置的官方通道标为「待配」');

$cfgFile = tmp_file('cli-mock.json', (string) json_encode([
    'platform'   => 'douyin',
    'room_id'    => 'test-col-cli-dry',
    'seed'       => 11,
    'date'       => '2026-11-15',
    'start_time' => '20:00',
    'duration'   => 60,
], JSON_UNESCAPED_UNICODE));
$cliDry = run_cli(['--source=mock', '--config-file=' . $cfgFile, '--dry-run']);
t_eq($cliDry['code'], 0, '--dry-run 退出码 0');
t_ok(str_contains($cliDry['out'], '未写库'), '--dry-run 提示未写库');
t_eq((int) val("SELECT COUNT(*) FROM live_room WHERE room_id = ?", ['test-col-cli-dry']), 0, '--dry-run 确实没有写库');

$cliReal = run_cli(['--source=mock', '--config-file=' . $cfgFile]);
t_eq($cliReal['code'], 0, '正式采集退出码 0');
t_ok(str_contains($cliReal['out'], 'session_id'), '正式采集输出 session_id');
t_eq((int) val("SELECT COUNT(*) FROM live_room WHERE room_id = ?", ['test-col-cli-dry']), 1, '正式采集写入 live_room');

// 走 --config-file 传参：Windows 命令行里内联 JSON 的引号会被二次解析，不可靠
$dyCfg = tmp_file('dy-config.json', json_encode(['room_id' => '7123456789012345678'], JSON_UNESCAPED_UNICODE));
$cliDy = run_cli(['--source=douyin', '--config-file=' . $dyCfg]);
t_eq($cliDy['code'], 1, '无凭据的抖音采集：CLI 退出码 1');
$dyText = $cliDy['out'] . "\n" . $cliDy['err'];
t_ok(str_contains($dyText, '缺少凭据'), '无凭据的抖音采集：CLI 输出真实报错');
t_ok(str_contains($dyText, 'developer.open-douyin.com'), '无凭据的抖音采集：CLI 报错给出申请入口');
t_ok(str_contains($dyText, '不会返回任何模拟数据'), '无凭据的抖音采集：CLI 报错声明不造假数据');

$cliBad = run_cli(['--source=nope']);
t_eq($cliBad['code'], 1, '未知通道：CLI 退出码 1');
t_ok(str_contains($cliBad['err'], '未知的采集通道'), '未知通道：CLI 给出可选通道列表');

// =====================================================================
// 6. 清理与汇总
// =====================================================================
section('6. 清理测试数据');

// 只清理本测试自己的数据（test-col-* / mock-col-*）：同一台库上可能还有别的测试
// 或用例使用 test-/mock- 前缀，不能按宽前缀一把删掉。
$del = cleanup('test-col-') + cleanup('mock-col-');
echo "  · 已清理关联记录：" . $del . " 条\n";

$mine = "(r.room_id LIKE 'test-col-%' OR r.room_id LIKE 'mock-col-%')";
$leftRooms = (int) val("SELECT COUNT(*) FROM live_room r WHERE " . $mine);
$leftSess = (int) val("SELECT COUNT(*) FROM live_session s JOIN live_room r ON r.id = s.room_id WHERE " . $mine);
t_eq($leftRooms, 0, '测试直播间已清空（live_room 剩余 ' . $leftRooms . ' 行）');
t_eq($leftSess, 0, '测试场次已清空（live_session 剩余 ' . $leftSess . ' 行）');
t_eq((int) val(
    "SELECT COUNT(*) FROM metric_fact f JOIN live_session s ON s.id = f.session_id
      JOIN live_room r ON r.id = s.room_id WHERE " . $mine
), 0, '测试 metric_fact 已清空');
t_eq((int) val(
    "SELECT COUNT(*) FROM metric_processed p JOIN live_session s ON s.id = p.session_id
      JOIN live_room r ON r.id = s.room_id WHERE " . $mine
), 0, '测试 metric_processed 已清空');
t_eq((int) val(
    "SELECT COUNT(*) FROM ingest_job j JOIN live_session s ON s.id = j.session_id
      JOIN live_room r ON r.id = s.room_id WHERE " . $mine
), 0, '测试 ingest_job 已清空');

foreach ($GLOBALS['TMP'] as $f) {
    if (is_file($f)) {
        @unlink($f);
    }
}
echo "  · 已删除临时文件 " . count($GLOBALS['TMP']) . " 个\n";

// =====================================================================
// 汇总
// =====================================================================
$pass = $GLOBALS['T']['pass'];
$fail = $GLOBALS['T']['fail'];
echo "\n" . str_repeat('═', 76) . "\n";
if ($fail === 0) {
    echo "全部通过：{$pass} 项断言\n";
    echo str_repeat('═', 76) . "\n";
    exit(0);
}
echo "存在失败：通过 {$pass} 项，失败 {$fail} 项\n";
foreach ($GLOBALS['T']['fails'] as $i => $f) {
    echo '  ' . ($i + 1) . ') ' . $f . "\n";
}
echo str_repeat('═', 76) . "\n";
exit(1);

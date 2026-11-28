<?php
declare(strict_types=1);

/**
 * 抖店订单归因通道测试（不联网：用 ShopApiClient::transport() 注入假响应）
 *
 * 覆盖：签名算法、订单字段归一化、时间归一化、
 *       同步落库（新增/更新/幂等）、按支付时间归因到场次、异常与缺凭据路径。
 *
 * 运行：php tests/shop_test.php
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Crypto;
use App\Core\Db;
use App\Services\Shop\DouyinShopChannel;
use App\Services\Shop\ShopApiClient;
use App\Services\Shop\ShopOrderSync;

$pass = 0;
$fail = 0;
$failures = [];

function ok(bool $cond, string $label, string $extra = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  PASS  {$label}\n";
    } else {
        $fail++;
        $failures[] = $label . ($extra !== '' ? "（{$extra}）" : '');
        echo "  FAIL  {$label}" . ($extra !== '' ? "  [{$extra}]" : '') . "\n";
    }
}

function eq($actual, $expected, string $label): void
{
    ok($actual == $expected, $label, 'actual=' . var_export($actual, true) . ' expected=' . var_export($expected, true));
}

echo "== 0. 环境检查 ==\n";
ok(Db::tableExists('shop_order'), 'shop_order 表存在（先跑 bin/upgrade.php）');

$shopId = 'test-shop-9001';
$roomPlatformId = 'test-shop-room-9001';
$roomId = 0;
$sessionId = 0;

// ---- 清理历史残留 ----
Db::exec('DELETE FROM shop_order WHERE shop_id = ?', [$shopId]);
Db::exec('DELETE FROM live_session WHERE title = ?', ['抖店归因测试场次']);
$old = Db::one('SELECT id FROM live_room WHERE platform = ? AND room_id = ?', ['douyin', $roomPlatformId]);
if ($old) {
    Db::exec('DELETE FROM live_session WHERE room_id = ?', [(int) $old['id']]);
    Db::exec('DELETE FROM live_room WHERE id = ?', [(int) $old['id']]);
}

echo "\n== 1. 签名算法 ==\n";
// 官方口径：md5(secret + k1v1k2v2... + secret)，参数按 key 升序
eq(ShopApiClient::signParams(['b' => '2', 'a' => '1'], 'sec'), md5('seca1b2sec'), '按 key 升序拼接后加 secret 前后缀');
eq(ShopApiClient::signParams(['a' => '1', 'b' => '2', 'sign' => 'xxx'], 'sec'), md5('seca1b2sec'), '计算前剔除 sign 字段');
eq(ShopApiClient::signParams([], 'sec'), md5('secsec'), '空参数只有前后缀');
ok(ShopApiClient::signParams(['a' => '1'], 'sec') !== ShopApiClient::signParams(['a' => '1'], 'sec2'), '不同 secret 结果不同');

echo "\n== 2. 订单字段归一化 ==\n";
$n1 = ShopApiClient::normalizeOrder([
    'order_id' => 'OR-1',
    'pay_amount' => '¥199.50',
    'pay_time' => '2026/11/15 20:05',
    'order_status' => '已支付',
    'live_room_id' => '7100000000000000001',
    'product_name' => '五常大米 5kg',
]);
eq($n1['order_id'], 'OR-1', 'order_id 直接取');
eq($n1['pay_amount'], 199.5, '金额去掉 ¥ 与逗号');
eq($n1['pay_time'], '2026-11-15 20:05:00', '斜杠时间格式归一');
eq($n1['status'], '已支付', '订单状态');
eq($n1['room_id'], '7100000000000000001', '直播间 ID');
eq($n1['product_name'], '五常大米 5kg', '商品名');

$n2 = ShopApiClient::normalizeOrder([
    'order_no' => 'OR-2',
    'order_amount' => ['value' => '88.8'],
    'create_time' => '1731663000',
    'status_desc' => '待发货',
    'item_title' => '商品B',
]);
eq($n2['order_id'], 'OR-2', 'order_no 兜底');
eq($n2['pay_amount'], 88.8, '嵌套 value 兜底');
eq($n2['pay_time'], date('Y-m-d H:i:s', 1731663000), '10 位时间戳兜底');
eq($n2['room_id'], '', '订单无直播间 ID 时留空');
ok(ShopApiClient::normalizeTime('1731663000123') === date('Y-m-d H:i:s', 1731663000), '13 位毫秒时间戳');
eq(ShopApiClient::normalizeOrder([])['order_id'], '', '空行不抛异常');

echo "\n== 3. 缺凭据必须报错，绝不伪造数据 ==\n";
$bad = DouyinShopChannel::selfTest(['app_key' => '', 'app_secret' => '', 'shop_id' => '']);
ok($bad['ok'] === false, '自检未通过');
ok(str_contains($bad['message'], '凭据不完整'), '给出可读原因');
$syncBad = ShopOrderSync::sync(['id' => 0, 'config_enc' => Crypto::encrypt(json_encode(['app_key' => 'a', 'app_secret' => 'b', 'shop_id' => '']))]);
ok($syncBad['ok'] === false, '同步在缺 shop_id 时失败');
eq($syncBad['orders'], 0, '失败时不写入任何订单');

echo "\n== 4. 准备场次与假接口 ==\n";
$roomId = (int) Db::insert('live_room', [
    'platform' => 'douyin',
    'room_id' => $roomPlatformId,
    'room_name' => '抖店归因测试直播间',
    'anchor_name' => '测试主播',
]);
$startedAt = date('Y-m-d H:i:s', time() - 3600);
$endedAt = date('Y-m-d H:i:s', time() - 1800);
$sessionId = (int) Db::insert('live_session', [
    'room_id' => $roomId,
    'session_no' => 9001,
    'title' => '抖店归因测试场次',
    'started_at' => $startedAt,
    'ended_at' => $endedAt,
    'duration_sec' => 1800,
    'gmv' => 999.00,
    'order_count' => 9,
    'source' => 'manual',
]);
ok($sessionId > 0, '测试场次已建（上报 GMV 999）');

// 假接口：token + 两页订单（第二页空）
$fakeOrders = [
    ['order_id' => 'T-1', 'pay_amount' => '100.00', 'pay_time' => date('Y-m-d H:i:s', strtotime($startedAt) + 60), 'order_status' => '已支付', 'product_name' => '商品A'],
    ['order_id' => 'T-2', 'pay_amount' => '50.50', 'pay_time' => date('Y-m-d H:i:s', strtotime($startedAt) + 120), 'order_status' => '已支付', 'product_name' => '商品B'],
    ['order_id' => 'T-3', 'pay_amount' => '20.00', 'pay_time' => date('Y-m-d H:i:s', strtotime($endedAt) + 7200), 'order_status' => '已支付', 'product_name' => '场次外'],
    ['order_id' => 'T-4', 'pay_amount' => '30.00', 'pay_time' => date('Y-m-d H:i:s', strtotime($startedAt) + 90), 'order_status' => '已取消', 'product_name' => '被排除'],
];
$tokenCalls = 0;
ShopApiClient::transport(static function (string $method, string $url, array $opts) use (&$tokenCalls, $fakeOrders): array {
    if (str_contains($url, 'token.create')) {
        $tokenCalls++;
        return ['ok' => true, 'status' => 200, 'json' => ['code' => 0, 'data' => ['access_token' => 'tk-test', 'expires_in' => 604800]]];
    }
    if (str_contains($url, 'order')) {
        return ['ok' => true, 'status' => 200, 'json' => ['code' => 0, 'data' => ['shop_order_list' => $fakeOrders, 'total' => count($fakeOrders)]]];
    }
    return ['ok' => true, 'status' => 200, 'json' => ['code' => 0, 'data' => []]];
});

$source = [
    'id' => 0,
    'name' => '抖店测试源',
    'type' => ShopOrderSync::CODE,
    'config_enc' => Crypto::encrypt(json_encode([
        'app_key' => 'test-key',
        'app_secret' => 'test-secret',
        'shop_id' => $shopId,
        'days' => 7,
        'page_size' => 100,
        'max_pages' => 3,
        'exclude_status' => 'cancel|close|closed|refund|取消|退款',
    ], JSON_UNESCAPED_UNICODE)),
];

echo "\n== 5. 首次同步 ==\n";
$r1 = ShopOrderSync::sync($source);
ok($r1['ok'] === true, '同步成功', (string) $r1['error']);
eq($r1['orders'], 3, '取消单被排除，其余 3 条入库');
eq($r1['inserted'], 3, '首次全部新增');
eq($r1['updated'], 0, '首次无更新');
eq($r1['attributed'], 2, '仅场次内的 2 笔归因');
eq($r1['sessions'], 1, '归因到 1 个场次');
ok(str_contains($r1['message'], '订单同步完成'), '给出中文结果摘要');
ok($tokenCalls >= 1, '调用了令牌接口换取 access_token');

$row = Db::one('SELECT order_attr_count, order_attr_gmv, gmv FROM live_session WHERE id = ?', [$sessionId]);
eq((int) $row['order_attr_count'], 2, '场次归因订单数落库');
eq(round((float) $row['order_attr_gmv'], 2), 150.50, '场次归因成交额落库（100.00+50.50）');
eq(round((float) $row['gmv'], 2), 999.00, '平台上报 GMV 未被覆盖');

echo "\n== 6. 幂等（重复同步不产生重复行） ==\n";
$r2 = ShopOrderSync::sync($source);
eq($r2['inserted'], 0, '第二次无新增');
eq($r2['updated'], 3, '第二次全部走更新');
eq((int) Db::value('SELECT COUNT(*) FROM shop_order WHERE shop_id = ?', [$shopId]), 3, '订单表仍为 3 行');
eq((int) Db::value('SELECT COUNT(*) FROM live_session WHERE id = ? AND order_attr_count = 2', [$sessionId]), 1, '归因结果稳定');

echo "\n== 7. 明细查询 ==\n";
$list = ShopOrderSync::sessionOrders($sessionId, 20);
eq(count($list), 2, '场次明细只含场内订单');
ok(str_contains((string) $list[0]['order_id'], 'T-'), '明细按支付时间升序返回');

echo "\n== 8. 失败路径（接口报错不乱写） ==\n";
ShopApiClient::transport(static fn (): array => ['ok' => true, 'status' => 200, 'json' => ['code' => 20001, 'message' => 'invalid token']]);
$r3 = ShopOrderSync::sync($source);
ok($r3['ok'] === false, '接口错误码导致同步失败');
ok(str_contains((string) $r3['error'], 'code=20001'), '错误信息带平台错误码');
eq((int) Db::value('SELECT COUNT(*) FROM shop_order WHERE shop_id = ?', [$shopId]), 3, '失败不改变已存数据');

ShopApiClient::transport(static fn (): array => ['ok' => false, 'status' => 0, 'error' => '网络错误']);
$r4 = ShopOrderSync::sync($source);
ok($r4['ok'] === false && str_contains($r4['error'], '抖店接口请求失败'), '网络失败给出可读原因');

ShopApiClient::transport(null);

echo "\n== 9. 清理 ==\n";
Db::exec('DELETE FROM shop_order WHERE shop_id = ?', [$shopId]);
Db::exec('DELETE FROM live_session WHERE id = ?', [$sessionId]);
Db::exec('DELETE FROM live_room WHERE id = ?', [$roomId]);
Db::exec('DELETE FROM app_setting WHERE sk = ?', ['shop_token_' . preg_replace('/[^0-9A-Za-z_]/', '', $shopId)]);
eq((int) Db::value('SELECT COUNT(*) FROM shop_order WHERE shop_id = ?', [$shopId]), 0, '测试订单已清理');
eq((int) Db::value('SELECT COUNT(*) FROM live_session WHERE id = ?', [$sessionId]), 0, '测试场次已清理');

echo "\n---------------------------------------------\n";
echo 'PASS ' . $pass . ' / FAIL ' . $fail . "\n";
if ($fail > 0) {
    echo "失败项：\n";
    foreach ($failures as $f) {
        echo '  - ' . $f . "\n";
    }
    exit(1);
}
exit(0);

<?php
declare(strict_types=1);

namespace App\Services\Shop;

use App\Core\Crypto;
use App\Core\Db;
use App\Core\Log;

/**
 * 抖店订单同步 + 场次归因。
 *
 * 为什么需要它：罗盘直播数据接口未开放（官方口径），但「订单」是开放的。
 * 于是走这条路：拉订单 → 按支付时间落 shop_order → 用「支付时间落在场次开播~结束之间」
 * 把成交归因到具体场次，得到比报表更权威的场次 GMV / 订单数 / 客单价。
 *
 * 归因只写 live_session.order_attr_count / order_attr_gmv（新增列），
 * 不覆盖平台上报的 gmv/order_count，避免两套口径互相污染。
 */
final class ShopOrderSync
{
    public const CODE = 'douyin_shop';

    /**
     * 同步订单并按场次归因。
     *
     * @param array $source data_source 行（id/name/type/config_enc）
     * @param int   $days   回溯天数（覆盖配置里的 days）
     * @return array{ok:bool,orders:int,inserted:int,updated:int,attributed:int,sessions:int,message:string,error:string}
     */
    public static function sync(array $source, int $days = 0): array
    {
        $out = [
            'ok' => false,
            'orders' => 0,
            'inserted' => 0,
            'updated' => 0,
            'attributed' => 0,
            'sessions' => 0,
            'message' => '',
            'error' => '',
        ];
        try {
            $cfg = json_decode(Crypto::decrypt((string) ($source['config_enc'] ?? '')), true);
        } catch (\Throwable $e) {
            $out['error'] = '数据源配置无法解密，请重新保存凭据';
            return $out;
        }
        $cfg = is_array($cfg) ? $cfg : [];

        $appKey = trim((string) ($cfg['app_key'] ?? ''));
        $appSecret = trim((string) ($cfg['app_secret'] ?? ''));
        $shopId = trim((string) ($cfg['shop_id'] ?? ''));
        if ($appKey === '' || $appSecret === '' || $shopId === '') {
            $out['error'] = '抖店凭据不完整：需要 app_key、app_secret、shop_id';
            return $out;
        }

        $days = $days > 0 ? $days : (int) ($cfg['days'] ?? 7);
        $days = max(1, min(90, $days));
        $pageSize = (int) ($cfg['page_size'] ?? 100);
        $maxPages = max(1, min(200, (int) ($cfg['max_pages'] ?? 30)));
        $method = trim((string) ($cfg['orders_method'] ?? '')) ?: ShopApiClient::DEFAULT_ORDERS_METHOD;
        $roomFilter = trim((string) ($cfg['room_id'] ?? ''));
        $exclude = (string) ($cfg['exclude_status'] ?? 'cancel|close|closed|refund|关闭|退款');

        try {
            $client = new ShopApiClient($appKey, $appSecret, $shopId);
            $end = date('Y-m-d H:i:s');
            $start = date('Y-m-d 00:00:00', time() - $days * 86400);

            for ($page = 0; $page < $maxPages; $page++) {
                $res = $client->orders($start, $end, $page, $pageSize, $method);
                $rows = $res['orders'];
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $order) {
                    if ($exclude !== '' && $order['status'] !== '' && preg_match('/(' . $exclude . ')/iu', $order['status'])) {
                        continue;
                    }
                    if ($order['pay_time'] === '') {
                        continue;
                    }
                    $out['orders']++;
                    $stat = self::upsertOrder($shopId, $order);
                    $out[$stat]++;
                }
                if (count($rows) < $pageSize) {
                    break;
                }
            }

            $attr = self::attribute($shopId, $roomFilter, $days);
            $out['attributed'] = $attr['orders'];
            $out['sessions'] = $attr['sessions'];
            $out['ok'] = true;
            $out['message'] = sprintf(
                '订单同步完成：本次处理 %d 条（新增 %d、更新 %d），归因到 %d 场直播（%d 笔成交）',
                $out['orders'],
                $out['inserted'],
                $out['updated'],
                $out['sessions'],
                $out['attributed']
            );
            return $out;
        } catch (\Throwable $e) {
            $out['error'] = $e->getMessage();
            Log::warn('shop order sync failed: ' . $e->getMessage());
            return $out;
        }
    }

    /**
     * @param array{order_id:string,pay_amount:float,pay_time:string,status:string,room_id:string,product_name:string} $order
     * @return string inserted|updated
     */
    private static function upsertOrder(string $shopId, array $order): string
    {
        $data = [
            'shop_id' => $shopId,
            'order_id' => $order['order_id'],
            'pay_amount' => $order['pay_amount'],
            'pay_time' => $order['pay_time'],
            'order_status' => $order['status'],
            'room_id' => $order['room_id'],
            'product_name' => $order['product_name'],
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        $exists = Db::value(
            'SELECT id FROM shop_order WHERE shop_id = ? AND order_id = ? LIMIT 1',
            [$shopId, $order['order_id']]
        );
        if ($exists) {
            Db::update('shop_order', $data, 'id = ?', [(int) $exists]);
            return 'updated';
        }
        $data['created_at'] = date('Y-m-d H:i:s');
        Db::insert('shop_order', $data);
        return 'inserted';
    }

    /**
     * 把订单归因到场次：支付时间落在 [started_at, ended_at]，且（订单带直播间 ID 时必须一致）。
     *
     * @return array{orders:int,sessions:int}
     */
    public static function attribute(string $shopId, string $roomFilter = '', int $days = 30): array
    {
        $since = date('Y-m-d H:i:s', time() - max(1, min(365, $days)) * 86400);
        $where = 's.deleted_at IS NULL AND s.ended_at IS NOT NULL AND s.started_at >= ?';
        $params = [$since];
        if ($roomFilter !== '') {
            $where .= ' AND r.room_id = ?';
            $params[] = $roomFilter;
        }
        $sessions = Db::all(
            'SELECT s.id, s.started_at, s.ended_at, r.room_id AS platform_room_id
               FROM live_session s
               JOIN live_room r ON r.id = s.room_id
              WHERE ' . $where . '
              ORDER BY s.started_at ASC',
            $params
        );

        $orders = 0;
        $touched = 0;
        foreach ($sessions as $s) {
            $sql = 'SELECT COUNT(*) AS cnt, COALESCE(SUM(pay_amount), 0) AS amt
                      FROM shop_order
                     WHERE shop_id = ?
                       AND pay_time BETWEEN ? AND ?';
            $args = [$shopId, (string) $s['started_at'], (string) $s['ended_at']];
            $platformRoom = (string) ($s['platform_room_id'] ?? '');
            if ($platformRoom !== '') {
                $sql .= " AND (room_id = '' OR room_id = ?)";
                $args[] = $platformRoom;
            }
            $row = Db::one($sql, $args) ?: ['cnt' => 0, 'amt' => 0];
            $cnt = (int) $row['cnt'];
            $amt = round((float) $row['amt'], 2);
            Db::update('live_session', [
                'order_attr_count' => $cnt,
                'order_attr_gmv' => $amt,
                'order_attr_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $s['id']]);
            $orders += $cnt;
            if ($cnt > 0) {
                $touched++;
            }
        }
        return ['orders' => $orders, 'sessions' => $touched];
    }

    /** 某场次的归因明细（用于复盘页展示） */
    public static function sessionOrders(int $sessionId, int $limit = 20): array
    {
        $s = Db::one(
            'SELECT s.started_at, s.ended_at, r.room_id AS platform_room_id
               FROM live_session s LEFT JOIN live_room r ON r.id = s.room_id
              WHERE s.id = ?',
            [$sessionId]
        );
        if (!$s) {
            return [];
        }
        $sql = 'SELECT order_id, pay_amount, pay_time, order_status, product_name
                  FROM shop_order
                 WHERE pay_time BETWEEN ? AND ?';
        $args = [(string) $s['started_at'], (string) $s['ended_at']];
        $platformRoom = (string) ($s['platform_room_id'] ?? '');
        if ($platformRoom !== '') {
            $sql .= " AND (room_id = '' OR room_id = ?)";
            $args[] = $platformRoom;
        }
        $sql .= ' ORDER BY pay_time ASC LIMIT ' . max(1, min(200, $limit));
        return Db::all($sql, $args);
    }

    /** 面板统计：订单总量/总额/最近同步时间 */
    public static function stats(): array
    {
        $row = Db::one('SELECT COUNT(*) AS cnt, COALESCE(SUM(pay_amount), 0) AS amt, MAX(updated_at) AS last_at FROM shop_order');
        return [
            'orders' => (int) ($row['cnt'] ?? 0),
            'gmv' => round((float) ($row['amt'] ?? 0), 2),
            'last_at' => (string) ($row['last_at'] ?? ''),
            'enabled' => (bool) config('collect.shop_enabled', true),
        ];
    }
}

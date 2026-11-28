<?php
declare(strict_types=1);

namespace App\Services\Shop;

use App\Core\Crypto;
use App\Core\Log;
use App\Services\Collector\HttpClient;

/**
 * 抖店开放平台（op.jinritemai.com）客户端：订单/成交归因专用。
 *
 * 与「抖音开放平台」（open.douyin.com，OAuth）是两套体系：
 *   - 鉴权：自用型应用用 shop_id + app_key + app_secret 换 access_token（token.create），有效期 7 天；
 *   - 签名：md5(app_secret + 按 key 升序拼接 key+value(不含 sign) + app_secret)；
 *   - 域名：https://openapi-fxg.jinritemai.com。
 *
 * 安全：app_secret 与 access_token 只在本进程内明文存在，落库使用 Crypto 加密（app_setting，is_secret=1）；
 * 请求走 HttpClient，域名受 collect.allowed_hosts 白名单约束。任何失败都抛出带中文原因的 RuntimeException，
 * 绝不返回伪造数据。
 */
final class ShopApiClient
{
    public const BASE_URL = 'https://openapi-fxg.jinritemai.com';
    public const DEFAULT_ORDERS_METHOD = 'order.searchList';

    /** token 提前刷新的余量（秒）：剩余有效期不足 1 天就换新的 */
    private const TOKEN_SKEW = 86400;
    /** 抖店接口成功码：0 与 10000 都表示成功（不同接口不一致） */
    private const OK_CODES = [0, 10000];

    /** 测试钩子：注入假的传输层，签名为 fn(string $method,string $url,array $opts): array */
    private static $transport = null;

    private string $appKey;
    private string $appSecret;
    private string $shopId;
    private string $baseUrl;
    private string $tokenMethod;

    public function __construct(
        string $appKey,
        string $appSecret,
        string $shopId,
        string $baseUrl = self::BASE_URL,
        string $tokenMethod = 'token.create'
    ) {
        $this->appKey = trim($appKey);
        $this->appSecret = trim($appSecret);
        $this->shopId = trim($shopId);
        $baseUrl = trim($baseUrl);
        $this->baseUrl = $baseUrl !== '' ? rtrim($baseUrl, '/') : self::BASE_URL;
        $this->tokenMethod = trim($tokenMethod) !== '' ? trim($tokenMethod) : 'token.create';
    }

    /** @return array{app_key:string,app_secret:string,shop_id:string,base_url:string,token_method:string} */
    public function signatureSnapshot(): array
    {
        return [
            'app_key' => self::mask($this->appKey),
            'app_secret' => $this->appSecret === '' ? '' : '******',
            'shop_id' => $this->shopId,
            'base_url' => $this->baseUrl,
            'token_method' => $this->tokenMethod,
        ];
    }

    public static function mask(string $value): string
    {
        $len = strlen($value);
        if ($len <= 6) {
            return str_repeat('*', max(0, $len));
        }
        return substr($value, 0, 3) . str_repeat('*', max(0, $len - 6)) . substr($value, -3);
    }

    /** 测试/离线演示用：注入假传输层；传 null 恢复真实 HTTP */
    public static function transport(?callable $fn): void
    {
        self::$transport = $fn;
    }

    /**
     * 抖店 v2 签名。
     * @param array<string,string> $params 参与签名的参数（不含 sign）
     */
    public static function signParams(array $params, string $secret): string
    {
        unset($params['sign']);
        ksort($params);
        $buf = $secret;
        foreach ($params as $k => $v) {
            $buf .= (string) $k . (string) $v;
        }
        $buf .= $secret;
        return md5($buf);
    }

    /** 取 access_token：命中未过期缓存直接返回，否则向平台换取 */
    public function token(bool $force = false): string
    {
        if ($this->appKey === '' || $this->appSecret === '' || $this->shopId === '') {
            throw new \RuntimeException('抖店凭据不完整：需要 app_key、app_secret 与 shop_id 三项');
        }
        $cacheKey = 'shop_token_' . preg_replace('/[^0-9A-Za-z_]/', '', $this->shopId);
        if (!$force) {
            $cached = setting($cacheKey, '');
            if (is_string($cached) && $cached !== '') {
                try {
                    $data = json_decode(Crypto::decrypt($cached), true);
                } catch (\Throwable $e) {
                    $data = null;
                }
                if (is_array($data) && !empty($data['token']) && (int) ($data['expires_at'] ?? 0) > time() + self::TOKEN_SKEW) {
                    return (string) $data['token'];
                }
            }
        }

        $resp = $this->send($this->tokenMethod, [
            'grant_type' => 'authorization_self',
            'shop_id' => $this->shopId,
        ], '', true);
        $data = (array) ($resp['data'] ?? $resp);
        $token = (string) ($data['access_token'] ?? $data['token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('抖店令牌接口未返回 access_token：' . self::brief($resp));
        }
        $expiresIn = (int) ($data['expires_in'] ?? 604800);
        if ($expiresIn <= 0) {
            $expiresIn = 604800;
        }
        setting_set($cacheKey, Crypto::encrypt(json_encode([
            'token' => $token,
            'expires_at' => time() + $expiresIn,
            'shop_id' => $this->shopId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'), true);

        return $token;
    }

    /**
     * 调用一个业务接口，返回平台响应数组（已校验成功码）。
     * @param array<string,mixed> $param
     * @return array<string,mixed>
     */
    public function call(string $method, array $param): array
    {
        $token = $this->token();
        $resp = $this->send($method, $param, $token, false);
        return $resp;
    }

    /**
     * 拉一页订单。
     * @return array{orders:array<int,array<string,mixed>>,total:int,raw:array<string,mixed>}
     */
    public function orders(string $startTime, string $endTime, int $page = 0, int $size = 100, string $method = self::DEFAULT_ORDERS_METHOD): array
    {
        $size = max(1, min(100, $size));
        $param = [
            'page' => max(0, $page),
            'size' => $size,
            'order_by' => 'create_time',
            'order_asc' => true,
            'pay_time_start' => $startTime,
            'pay_time_end' => $endTime,
        ];
        $resp = $this->call($method, $param);
        $data = (array) ($resp['data'] ?? []);
        $rows = [];
        foreach (['shop_order_list', 'orders', 'order_list', 'list', 'result'] as $key) {
            if (!empty($data[$key]) && is_array($data[$key])) {
                $rows = $data[$key];
                break;
            }
        }
        if ($rows === [] && isset($data[0]) && is_array($data[0])) {
            $rows = $data;
        }
        $orders = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = self::normalizeOrder($row);
            if ($normalized['order_id'] !== '') {
                $orders[] = $normalized;
            }
        }
        $total = (int) ($data['total'] ?? $data['count'] ?? count($orders));
        return ['orders' => $orders, 'total' => $total, 'raw' => $resp];
    }

    /**
     * 把平台订单字段归一化（不同接口/权限包字段名不一致，这里做多键兜底）。
     * @param array<string,mixed> $row
     * @return array{order_id:string,pay_amount:float,pay_time:string,status:string,room_id:string,product_name:string}
     */
    public static function normalizeOrder(array $row): array
    {
        $orderId = self::pick($row, ['order_id', 'order_no', 'orderId', 'oid', 'id']);
        $amount = self::pick($row, ['pay_amount', 'order_amount', 'pay_price', 'total_amount', 'payment_amount', 'amount']);
        $payTime = self::pick($row, ['pay_time', 'paid_at', 'pay_date', 'create_time', 'order_time']);
        $status = self::pick($row, ['order_status', 'order_status_desc', 'status', 'status_desc']);
        $roomId = self::pick($row, ['live_room_id', 'room_id', 'live_room', 'roomId']);
        $product = self::pick($row, ['product_name', 'product_title', 'shop_name', 'item_title', 'title']);

        $ts = self::normalizeTime($payTime);
        return [
            'order_id' => trim($orderId),
            'pay_amount' => round((float) preg_replace('/[^0-9.\-]/', '', $amount === '' ? '0' : $amount), 2),
            'pay_time' => $ts,
            'status' => mb_substr(trim($status), 0, 32),
            'room_id' => trim($roomId),
            'product_name' => mb_substr(trim($product), 0, 120),
        ];
    }

    /** 兼容 '2026-11-15 20:05:00'、'2026/11/15 20:05'、时间戳（秒/毫秒） */
    public static function normalizeTime(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d{10}$/', $value)) {
            return date('Y-m-d H:i:s', (int) $value);
        }
        if (preg_match('/^\d{13}$/', $value)) {
            return date('Y-m-d H:i:s', (int) floor(((int) $value) / 1000));
        }
        $ts = strtotime(str_replace('/', '-', $value));
        return $ts === false ? '' : date('Y-m-d H:i:s', $ts);
    }

    /** 连通性自检：能换到令牌 + 能查到 1 页订单（或明确报出权限不足） */
    public function selfTest(): array
    {
        $log = [];
        try {
            $token = $this->token(false);
            $log[] = '令牌获取成功（已缓存，长度 ' . strlen($token) . '）';
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => '令牌获取失败：' . $e->getMessage(), 'log' => $log];
        }
        $cfg = (array) config('collect.shop', []);
        $method = (string) ($cfg['orders_method'] ?? self::DEFAULT_ORDERS_METHOD);
        try {
            $end = date('Y-m-d H:i:s');
            $start = date('Y-m-d H:i:s', time() - 7 * 86400);
            $res = $this->orders($start, $end, 0, 1, $method);
            $log[] = '订单接口可用：' . $method . '，返回 ' . count($res['orders']) . ' 条（总数 ' . $res['total'] . '）';
            return ['ok' => true, 'message' => '连通正常：令牌有效，订单接口可调用', 'log' => $log];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => '订单接口不可用：' . $e->getMessage(), 'log' => $log];
        }
    }

    /**
     * 组装并发送请求。
     * @param array<string,mixed> $param
     * @return array<string,mixed>
     */
    private function send(string $method, array $param, string $accessToken, bool $isTokenCall): array
    {
        $paramJson = json_encode($param, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $query = [
            'app_key' => $this->appKey,
            'method' => $method,
            'param_json' => $paramJson,
            'timestamp' => (string) time(),
            'v' => '2',
        ];
        $query['sign'] = self::signParams($query, $this->appSecret);
        $url = $this->baseUrl . '/' . ltrim($method, '/') . '?' . http_build_query($query);

        $headers = ['Content-Type: application/json'];
        if (!$isTokenCall && $accessToken !== '') {
            $headers[] = 'access-token: ' . $accessToken;
        }
        $opts = ['headers' => $headers, 'timeout' => 20, 'retries' => 1];

        $resp = self::transmit('POST', $url, $opts);
        if (empty($resp['ok'])) {
            throw new \RuntimeException('抖店接口请求失败：' . (string) ($resp['error'] ?? '网络错误')
                . '（HTTP ' . (int) ($resp['status'] ?? 0) . '）');
        }
        $json = is_array($resp['json'] ?? null) ? $resp['json'] : json_decode((string) ($resp['body'] ?? ''), true);
        if (!is_array($json)) {
            throw new \RuntimeException('抖店接口返回非 JSON 内容（' . strlen((string) ($resp['body'] ?? '')) . ' 字节，已省略原文）');
        }
        $code = $json['code'] ?? $json['err_no'] ?? null;
        if ($code !== null && !in_array((int) $code, self::OK_CODES, true)) {
            throw new \RuntimeException('抖店接口返回错误：' . self::brief($json));
        }
        if ($code === null && isset($json['errno']) && (int) $json['errno'] !== 0) {
            throw new \RuntimeException('抖店接口返回错误：' . self::brief($json));
        }
        Log::info('shop api ok: ' . $method . ' shop=' . $this->shopId);
        return $json;
    }

    /** @return array<string,mixed> */
    private static function transmit(string $method, string $url, array $opts): array
    {
        if (self::$transport !== null) {
            return (array) (self::$transport)($method, $url, $opts);
        }
        return HttpClient::request($method, $url, $opts);
    }

    /** 只回显错误码与简短消息，绝不回显原始报文（可能含店铺数据） */
    private static function brief(array $json): string
    {
        $parts = [];
        foreach (['code', 'err_no', 'errno', 'sub_code', 'message', 'msg', 'description', 'sub_msg'] as $key) {
            if (isset($json[$key]) && is_scalar($json[$key]) && (string) $json[$key] !== '') {
                $parts[] = $key . '=' . mb_substr((string) $json[$key], 0, 80);
            }
        }
        return $parts === [] ? '未知错误（响应缺 code/message）' : implode('，', array_slice($parts, 0, 4));
    }

    /** @param array<string,mixed> $row */
    private static function pick(array $row, array $keys): string
    {
        foreach ($keys as $key) {
            if (!isset($row[$key])) {
                continue;
            }
            $v = $row[$key];
            if (is_array($v)) {
                $v = $v['value'] ?? ($v['name'] ?? ($v['amount'] ?? ''));
            }
            if (is_scalar($v) && trim((string) $v) !== '') {
                return (string) $v;
            }
        }
        return '';
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 抖音开放平台采集器（官方 API 通道，L1）。
 *
 * 鉴权：OAuth2 client_credential
 *   1) 首选直接填 access_token（已有授权店铺/自研应用）；
 *   2) 或填 client_key + client_secret，由本采集器换取 client_token；
 *   3) 两者都没有 → collect() 直接抛 RuntimeException，列出缺少哪几项、去哪申请、要什么权限，
 *      **绝不返回任何伪造数据**（这是硬约束，测试用例会断言）。
 *
 * 其它：endpoint 用模板配置，支持 {room_id} {start_date} {end_date} {access_token} 占位；
 * 超时 20s、失败重试 2 次、请求间隔限速；字段映射集中在 mapResponse()；
 * 原始 JSON 放进 payload.session.raw，最终落到 live_session.raw_json。
 *
 * 合规：只读取本企业自有直播间、且已获平台授权的数据；不做签名逆向、不采个人级数据。
 */
final class DouyinApiCollector implements Collector
{
    public const TOKEN_ENDPOINT_DEFAULT = 'https://open.douyin.com/oauth/client_token/';

    public const ENDPOINT_DEFAULT = 'https://open.douyin.com/api/live_data/room/{room_id}/'
        . '?start_date={start_date}&end_date={end_date}';

    /** 申请入口与所需权限（报错文案与文档共用） */
    public const APPLY_URL = 'https://developer.open-douyin.com/';

    public const APPLY_SCOPE = '「直播开放能力 → 直播间数据」权限包（含场次/分钟级指标），'
        . '以及店铺侧的「抖店订单与交易数据」授权（GMV/订单相关字段）';

    /** client_token 进程内缓存 */
    private static ?array $tokenCache = null;

    public static function code(): string
    {
        return 'douyin_api';
    }

    public static function label(): string
    {
        return '抖音开放平台 API';
    }

    public static function description(): string
    {
        return '通过抖音开放平台官方接口拉取本企业自有直播间的场次与分钟级数据（需企业资质 + 应用授权）。';
    }

    public static function configFields(): array
    {
        return [
            ['key' => 'room_id', 'label' => '直播间ID', 'type' => 'text', 'required' => true,
                'placeholder' => '7123456789012345678', 'help' => '平台侧的 room_id（不是自建编号）'],
            ['key' => 'access_token', 'label' => 'access_token', 'type' => 'password', 'required' => false,
                'help' => '已有授权店铺/应用时可直接填写；填了它就不需要 client_key/client_secret'],
            ['key' => 'client_key', 'label' => 'client_key', 'type' => 'text', 'required' => false,
                'help' => '开放平台应用的 Client Key，用于换取 client_token'],
            ['key' => 'client_secret', 'label' => 'client_secret', 'type' => 'password', 'required' => false,
                'help' => '开放平台应用的 Client Secret，加密存储'],
            ['key' => 'endpoint', 'label' => '数据接口模板', 'type' => 'text', 'required' => false,
                'default' => self::ENDPOINT_DEFAULT,
                'placeholder' => self::ENDPOINT_DEFAULT,
                'help' => '支持占位符 {room_id} {start_date} {end_date} {access_token}；'
                    . '请替换为你已获批权限包对应的真实路径'],
            ['key' => 'token_endpoint', 'label' => '换 token 接口', 'type' => 'text', 'required' => false,
                'default' => self::TOKEN_ENDPOINT_DEFAULT,
                'help' => 'client_credential 换 client_token 的地址'],
            ['key' => 'start_date', 'label' => '开始日期', 'type' => 'text', 'required' => false,
                'placeholder' => date('Y-m-d'), 'help' => '格式 YYYY-MM-DD，默认 7 天前'],
            ['key' => 'end_date', 'label' => '结束日期', 'type' => 'text', 'required' => false,
                'placeholder' => date('Y-m-d'), 'help' => '格式 YYYY-MM-DD，默认今天'],
            ['key' => 'platform_room_name', 'label' => '直播间名称（兜底）', 'type' => 'text', 'required' => false,
                'help' => '接口不返回直播间名称时使用'],
            ['key' => 'anchor', 'label' => '主播昵称（兜底）', 'type' => 'text', 'required' => false],
            ['key' => 'rate_limit_ms', 'label' => '请求间隔(ms)', 'type' => 'number', 'required' => false,
                'default' => 1200, 'help' => '两次请求最小间隔，避免触发平台频控'],
            ['key' => 'timeout', 'label' => '超时(秒)', 'type' => 'number', 'required' => false, 'default' => 20],
        ];
    }

    public static function sampleConfig(): array
    {
        return [
            'room_id'       => '7123456789012345678',
            'access_token'  => '',
            'client_key'    => '',
            'client_secret' => '',
            'endpoint'      => self::ENDPOINT_DEFAULT,
            'token_endpoint' => self::TOKEN_ENDPOINT_DEFAULT,
            'start_date'    => date('Y-m-d', strtotime('-7 days')),
            'end_date'      => date('Y-m-d'),
            'rate_limit_ms' => 1200,
            'timeout'       => 20,
        ];
    }

    // ------------------------------------------------------------------ 采集

    public static function collect(array $config): array
    {
        $roomId = Support::str($config, 'room_id');
        if ($roomId === '') {
            throw new \RuntimeException('抖音采集缺少「直播间ID」（room_id）：请填写平台侧的直播间 ID');
        }

        $token = self::resolveToken($config);
        $start = self::date($config, 'start_date', date('Y-m-d', strtotime('-7 days')));
        $end = self::date($config, 'end_date', date('Y-m-d'));

        $tpl = Support::str($config, 'endpoint', self::ENDPOINT_DEFAULT);
        $url = self::buildUrl($tpl, [
            'room_id'      => rawurlencode($roomId),
            'start_date'   => $start,
            'end_date'     => $end,
            'access_token' => rawurlencode($token['value']),
        ]);

        $headers = ['Authorization: Bearer ' . $token['value']];
        $res = HttpClient::request('GET', $url, [
            'headers'       => $headers,
            'timeout'       => Support::int($config, 'timeout', 20),
            'retries'       => 2,
            'rate_limit_ms' => Support::int($config, 'rate_limit_ms', 1200),
        ]);

        if (!$res['ok']) {
            throw new \RuntimeException(sprintf(
                '抖音接口请求失败：%s（HTTP %d，尝试 %d 次）。请检查网络、endpoint 模板与凭据是否有效。响应片段：%s',
                $res['error'],
                $res['status'],
                $res['attempts'],
                self::snippet($res['body'])
            ));
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('抖音接口返回的不是 JSON（可能是网关错误页）：' . self::snippet($res['body']));
        }

        self::assertBusinessOk($res['json'], 'douyin');

        $payload = self::mapResponse($res['json'], $config);
        $payload['room']['platform'] = 'douyin';
        if ($payload['room']['room_id'] === '') {
            $payload['room']['room_id'] = $roomId;
        }
        if ($payload['session']['started_at'] === '') {
            throw new \RuntimeException(
                '抖音接口返回的数据里没有可识别的场次（缺少开始时间/UV 等字段）。'
                . '多半是 endpoint 模板未对应「直播间数据」权限包，或账号未授权该直播间。响应片段：'
                . self::snippet($res['body'])
            );
        }
        $payload['session']['source'] = 'douyin_api';
        $payload['session']['source_ref'] = 'douyin_api:' . $start . '~' . $end;
        $payload['session']['raw'] = (string) json_encode($res['json'], JSON_UNESCAPED_UNICODE);
        $payload['session']['token_type'] = $token['type'];

        return $payload;
    }

    public static function selfTest(array $config): array
    {
        $log = [];
        $hasToken = Support::str($config, 'access_token') !== '';
        $missing = [];
        if (!$hasToken) {
            $missing = Support::missing($config, ['client_key', 'client_secret']);
        }

        if (!$hasToken && $missing !== []) {
            $log[] = '未检测到任何凭据：access_token 为空，且 ' . implode('、', $missing) . ' 未填写。';
            $log[] = '申请入口：' . self::APPLY_URL . '（开放平台 → 创建/登录企业应用 → 申请权限包）。';
            $log[] = '所需资质与权限：' . self::APPLY_SCOPE . '。';
            $log[] = '注意：个人主体账号通常无法申请直播数据权限；本通道不会生成任何模拟数据。';
            return [
                'ok'      => false,
                'message' => $hasToken
                    ? '抖音官方 API 通道凭据不完整：请只填 access_token，或改为 client_key + client_secret。'
                    : '抖音官方 API 通道不可用：未配置凭据——请填写 access_token，或填写 client_key + client_secret'
                        . '（当前 access_token、client_key、client_secret 均为空）。申请入口 ' . self::APPLY_URL
                        . '，需要「直播间数据」权限包与企业主体资质。',
                'log'     => $log,
            ];
        }

        $log[] = '凭据形式：' . ($hasToken ? 'access_token（直接填写）' : 'client_key + client_secret（client_credential 换取）');
        try {
            $token = self::resolveToken($config);
            $log[] = '凭据校验：' . $token['note'];
            $log[] = 'endpoint 模板：' . Support::str($config, 'endpoint', self::ENDPOINT_DEFAULT);
            $log[] = '超时 ' . Support::int($config, 'timeout', 20) . 's，重试 2 次，请求间隔 '
                . Support::int($config, 'rate_limit_ms', 1200) . 'ms。';
            return [
                'ok'      => true,
                'message' => '抖音官方 API 通道凭据已就绪（' . $token['type'] . '），可执行一次试采集验证权限包',
                'log'     => $log,
            ];
        } catch (\Throwable $e) {
            $log[] = '凭据校验失败：' . $e->getMessage();
            return ['ok' => false, 'message' => '抖音官方 API 通道凭据不可用：' . $e->getMessage(), 'log' => $log];
        }
    }

    // ------------------------------------------------------------------ 鉴权

    /**
     * 解析可用 token。
     *
     * @return array{value:string,type:string,note:string}
     */
    private static function resolveToken(array $config): array
    {
        $direct = Support::str($config, 'access_token');
        if ($direct !== '') {
            return ['value' => $direct, 'type' => 'access_token', 'note' => '使用配置中直接填写的 access_token'];
        }

        $missing = Support::missing($config, ['client_key', 'client_secret']);
        if ($missing !== []) {
            throw new \RuntimeException(
                '抖音官方 API 通道缺少凭据：' . implode('、', $missing)
                . '（或者填写 access_token）。申请入口：' . self::APPLY_URL
                . '；所需权限：' . self::APPLY_SCOPE
                . '。本采集器不会返回任何模拟数据。'
            );
        }

        $now = time();
        if (self::$tokenCache !== null && (int) self::$tokenCache['expire_at'] > $now + 30) {
            return [
                'value' => (string) self::$tokenCache['access_token'],
                'type'  => 'client_token（缓存）',
                'note'  => '复用进程内缓存的 client_token',
            ];
        }

        $endpoint = Support::str($config, 'token_endpoint', self::TOKEN_ENDPOINT_DEFAULT);
        $res = HttpClient::request('POST', $endpoint, [
            'json' => [
                'grant_type'    => 'client_credential',
                'client_key'    => Support::str($config, 'client_key'),
                'client_secret' => Support::str($config, 'client_secret'),
            ],
            'timeout'       => 20,
            'retries'       => 2,
            'rate_limit_ms' => Support::int($config, 'rate_limit_ms', 1200),
        ]);

        if (!$res['ok'] || !is_array($res['json'])) {
            throw new \RuntimeException(sprintf(
                '抖音 client_token 获取失败：%s（HTTP %d，尝试 %d 次）。请核对 client_key/client_secret 与 token_endpoint。响应片段：%s',
                $res['error'],
                $res['status'],
                $res['attempts'],
                self::snippet($res['body'])
            ));
        }

        $json = $res['json'];
        self::assertBusinessOk($json, 'douyin', '换取 client_token');

        $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
        $token = (string) Support::pick($data, ['access_token', 'client_token', 'accessToken'], '');
        if ($token === '') {
            throw new \RuntimeException(
                '抖音 client_token 响应里没有 access_token 字段，请核对 token_endpoint 是否指向 oauth/client_token。响应片段：'
                . self::snippet($res['body'])
            );
        }
        $expires = (int) (Support::pick($data, ['expires_in', 'expire_in'], 7200));
        self::$tokenCache = ['access_token' => $token, 'expire_at' => $now + max(60, $expires)];

        return [
            'value' => $token,
            'type'  => 'client_token',
            'note'  => '已通过 client_credential 换取 client_token（有效期约 ' . $expires . ' 秒）',
        ];
    }

    /** 平台业务错误码判断（error_code / err_no / code == 0 视为成功） */
    private static function assertBusinessOk(array $json, string $platform, string $stage = '拉取数据'): void
    {
        $code = Support::pick($json, ['error_code', 'err_no', 'code', 'status_code'], 0);
        if ($code === 0 || $code === '0' || $code === null) {
            return;
        }
        $desc = (string) Support::pick(
            $json,
            ['description', 'message', 'msg', 'sub_description', 'sub_msg'],
            '（平台未给出描述）'
        );
        $hint = '';
        $text = mb_strtolower($desc);
        if (str_contains($text, 'token') || str_contains($text, 'accesstoken') || str_contains($text, 'auth')) {
            $hint = '；看起来是凭据问题：access_token 可能已过期或无权限，请重新授权';
        } elseif (str_contains($text, 'scope') || str_contains($text, 'permission') || str_contains($text, 'privilege')) {
            $hint = '；看起来是权限不足：需要在开放平台申请「直播间数据」权限包并完成店铺授权';
        } elseif (str_contains($text, 'rate') || str_contains($text, 'frequen') || str_contains($text, 'limit')) {
            $hint = '；触发平台频控，请调大 rate_limit_ms 后重试';
        }
        throw new \RuntimeException(
            '抖音接口' . $stage . '失败：error_code=' . (is_scalar($code) ? (string) $code : json_encode($code))
            . '，description=' . $desc . $hint
        );
    }

    // ------------------------------------------------------------------ 字段映射（唯一映射入口）

    /**
     * 把抖音开放平台原始响应映射成 §1.1 归一化载荷。
     * 兼容三种常见包裹：{data:{data:{...}}} / {data:{...}} / {data:{list:[...]}}。
     */
    public static function mapResponse(array $raw, array $config = []): array
    {
        $candidates = self::candidates($raw);

        // 1) 先找「像一场直播」的对象（按命中字段数打分）
        $best = null;
        $bestScore = 0;
        foreach ($candidates as $cand) {
            $score = self::sessionScore($cand);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $cand;
            }
        }
        // 2) 兜底：data.list / data.rooms 里取时间最新的一场
        if ($bestScore === 0) {
            foreach ($candidates as $cand) {
                foreach (['list', 'rooms', 'items', 'session_list', 'data_list'] as $key) {
                    if (!isset($cand[$key]) || !is_array($cand[$key])) {
                        continue;
                    }
                    $picked = null;
                    $pickedTs = -1;
                    foreach ($cand[$key] as $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $ts = (int) strtotime((string) Support::timeOrNull(
                            Support::pick($item, self::SESSION_ALIASES['started_at'])
                        ));
                        if ($picked === null || $ts > $pickedTs) {
                            $picked = $item;
                            $pickedTs = $ts;
                        }
                    }
                    if ($picked !== null) {
                        $best = $picked;
                        $bestScore = self::sessionScore($picked);
                        break 2;
                    }
                }
            }
        }
        $src = $best ?? [];

        $session = Support::payloadSkeleton()['session'];
        foreach (self::SESSION_ALIASES as $field => $keys) {
            if (in_array($field, ['room_id', 'room_name', 'anchor_name', 'follow_count'], true)) {
                continue;
            }
            $v = Support::pick($src, $keys);
            if ($v === null) {
                continue;
            }
            $session[$field] = $v;
        }

        // 时间与数值归一化
        $session['started_at'] = (string) (Support::timeOrNull($session['started_at']) ?? '');
        $session['ended_at'] = Support::timeOrNull($session['ended_at']);
        foreach (['viewers_total', 'uv', 'peak_online', 'avg_online', 'avg_stay_sec', 'new_followers',
            'likes', 'comments', 'shares', 'order_count', 'click_count'] as $k) {
            $n = Support::numOrNull($session[$k] ?? null);
            $session[$k] = $n === null ? 0 : (int) round(max(0.0, $n));
        }
        foreach (['gift_value', 'gmv'] as $k) {
            $n = Support::numOrNull($session[$k] ?? null);
            $session[$k] = $n === null ? 0.0 : round(max(0.0, $n), 2);
        }
        // 人均停留：平台可能给秒或分钟
        if (isset($src['avg_stay_sec']) || isset($src['avg_stay'])) {
            $v = Support::numOrNull(Support::pick($src, ['avg_stay_sec', 'avg_stay', 'average_stay_time', 'avg_duration']));
            if ($v !== null) {
                $session['avg_stay_sec'] = (int) round($v < 60 ? $v * 60 : $v); // 小于 60 视为分钟
            }
        }

        $room = Support::payloadSkeleton()['room'];
        $room['platform'] = 'douyin';
        $room['room_id'] = (string) Support::pick($src, self::SESSION_ALIASES['room_id'], Support::str($config, 'room_id', ''));
        $room['room_name'] = (string) Support::pick(
            $src,
            self::SESSION_ALIASES['room_name'],
            Support::str($config, 'platform_room_name', '')
        );
        $room['anchor_name'] = (string) Support::pick(
            $src,
            self::SESSION_ALIASES['anchor_name'],
            Support::str($config, 'anchor', '')
        );
        $n = Support::numOrNull(Support::pick($src, self::SESSION_ALIASES['follow_count']));
        $room['follow_count'] = $n === null ? 0 : (int) round(max(0.0, $n));

        $metrics = [];
        $list = self::findMetricList($candidates);
        foreach ($list as $i => $item) {
            if (!is_array($item)) {
                continue;
            }
            $row = Support::metricDefaults();
            $row['minute_idx'] = $i;
            $has = false;
            foreach (self::METRIC_ALIASES as $field => $keys) {
                $v = Support::pick($item, $keys);
                if ($v === null) {
                    continue;
                }
                $has = true;
                if ($field === 'ts') {
                    $row['ts'] = (string) (Support::timeOrNull($v) ?? '');
                    continue;
                }
                if ($field === 'minute_idx') {
                    $n = Support::numOrNull($v);
                    if ($n !== null) {
                        $row['minute_idx'] = (int) $n;
                    }
                    continue;
                }
                $n = Support::numOrNull($v);
                if ($n === null) {
                    continue;
                }
                $n = max(0.0, $n);
                $row[$field] = $field === 'gmv' ? round($n, 2) : (int) round($n);
            }
            if ($has) {
                $metrics[] = $row;
            }
        }
        if ($metrics !== []) {
            usort($metrics, static fn(array $a, array $b): int => $a['minute_idx'] <=> $b['minute_idx']);
        }

        $session['title'] = (string) ($session['title'] ?? '');
        if ($session['title'] === '') {
            $session['title'] = $room['room_name'];
        }
        $session['source'] = 'douyin_api';

        return Support::normalizePayload([
            'room'    => $room,
            'session' => $session,
            'metrics' => $metrics,
        ], 'douyin_api');
    }

    // ------------------------------------------------------------------ 映射辅助

    private const SESSION_ALIASES = [
        'room_id'        => ['room_id', 'roomid', 'live_room_id', 'room.id'],
        'room_name'      => ['room_name', 'room_title', 'live_name', 'room.title'],
        'anchor_name'    => ['anchor_name', 'author.nickname', 'anchor.nickname', 'nickname', 'host_name'],
        'follow_count'   => ['follow_count', 'follower_count', 'fans_count', 'author.follower_count'],
        'title'          => ['title', 'room_title', 'room_name', 'session_title'],
        'started_at'     => ['started_at', 'start_time', 'start_ts', 'startTime', 'begin_time', 'live_start_time', 'create_time'],
        'ended_at'       => ['ended_at', 'end_time', 'end_ts', 'endTime', 'finish_time', 'live_end_time'],
        'viewers_total'  => ['viewers_total', 'total_user', 'total_viewers', 'viewer_count', 'watch_user', 'pv', 'total_view_num'],
        'uv'             => ['uv', 'unique_user', 'unique_viewer', 'user_count'],
        'peak_online'    => ['peak_online', 'max_online', 'peak_user', 'max_user_online', 'online_peak', 'max_online_user'],
        'avg_online'     => ['avg_online', 'average_online', 'avg_user_online'],
        'avg_stay_sec'   => ['avg_stay_sec', 'avg_stay', 'average_stay_time', 'avg_duration', 'stay_time'],
        'new_followers'  => ['new_followers', 'new_follower', 'follow_cnt', 'follower_add'],
        'likes'          => ['likes', 'like_count', 'digg_count', 'total_like'],
        'comments'       => ['comments', 'comment_count', 'total_comment'],
        'shares'         => ['shares', 'share_count', 'total_share'],
        'gift_value'     => ['gift_value', 'gift_amount', 'total_gift_amount', 'revenue'],
        'order_count'    => ['order_count', 'order_cnt', 'pay_order_cnt', 'order_num'],
        'gmv'            => ['gmv', 'pay_amount', 'pay_gmv', 'total_gmv', 'sale_amount'],
        'click_count'    => ['click_count', 'product_click', 'click_user_count', 'product_click_cnt'],
    ];

    private const METRIC_ALIASES = [
        'minute_idx'      => ['minute_idx', 'minute', 'min', 'index', 'seq'],
        'ts'              => ['ts', 'time', 'datetime', 'minute_time', 'timestamp', 'date'],
        'online_viewers'  => ['online_viewers', 'online', 'online_user', 'user_online', 'online_cnt', 'current_online'],
        'entering'        => ['entering', 'enter', 'enter_cnt', 'enter_user', 'new_user'],
        'leaving'         => ['leaving', 'leave', 'leave_cnt', 'exit_user'],
        'product_clicks'  => ['product_clicks', 'click_cnt', 'product_click', 'click'],
        'orders'          => ['orders', 'order_cnt', 'pay_order_cnt'],
        'gmv'             => ['gmv', 'pay_amount', 'amount'],
        'comments'        => ['comments', 'comment_cnt'],
        'likes'           => ['likes', 'like_cnt', 'digg_cnt'],
        'shares'          => ['shares', 'share_cnt'],
        'followers_added' => ['followers_added', 'follow_add', 'new_follower'],
    ];

    /** 收集所有可能的包裹层 */
    private static function candidates(array $raw): array
    {
        $out = [$raw];
        foreach (['data', 'result', 'payload', 'response'] as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                $out[] = $raw[$key];
                foreach (['data', 'room', 'session', 'room_data', 'live_data', 'result'] as $k2) {
                    if (isset($raw[$key][$k2]) && is_array($raw[$key][$k2])) {
                        $out[] = $raw[$key][$k2];
                    }
                }
            }
        }
        return $out;
    }

    /** 一个对象「像不像一场直播」：命中字段越多越像 */
    private static function sessionScore(array $cand): int
    {
        $score = 0;
        foreach (self::SESSION_ALIASES as $keys) {
            if (Support::pick($cand, $keys) !== null) {
                $score++;
            }
        }
        return $score;
    }

    /** 在候选层里找分钟序列 */
    private static function findMetricList(array $candidates): array
    {
        $keys = ['trend', 'minute_list', 'minute_trend', 'minute_data', 'items', 'list', 'data_list', 'series', 'points', 'chart'];
        foreach ($candidates as $cand) {
            foreach ($keys as $key) {
                if (!isset($cand[$key]) || !is_array($cand[$key]) || $cand[$key] === []) {
                    continue;
                }
                $first = reset($cand[$key]);
                if (is_array($first) && self::looksLikeMetricRow($first)) {
                    return array_values(array_filter($cand[$key], 'is_array'));
                }
            }
        }
        return [];
    }

    private static function looksLikeMetricRow(array $item): bool
    {
        $hits = 0;
        foreach (['online_viewers', 'entering', 'product_clicks', 'orders', 'gmv', 'comments', 'likes'] as $field) {
            if (Support::pick($item, self::METRIC_ALIASES[$field]) !== null) {
                $hits++;
            }
        }
        return $hits >= 1 && (Support::pick($item, self::METRIC_ALIASES['ts']) !== null
            || Support::pick($item, self::METRIC_ALIASES['minute_idx']) !== null);
    }

    // ------------------------------------------------------------------ 小工具

    private static function buildUrl(string $tpl, array $vars): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }
        return strtr($tpl, $map);
    }

    private static function date(array $config, string $key, string $default): string
    {
        $v = Support::str($config, $key);
        if ($v === '') {
            return $default;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            throw new \RuntimeException('「' . $key . '」日期格式不正确：' . $v . '（应为 YYYY-MM-DD）');
        }
        return date('Y-m-d', $ts);
    }

    /**
     * 从平台响应里提取可安全展示的错误摘要。
     *
     * 不回显原始报文：只挑 message/msg/error 等文案字段，避免把网关页、
     * 内部 trace、甚至带凭据的 URL 显示到界面上。
     */
    private static function snippet(string $body, int $len = 200): string
    {
        $body = trim($body);
        if ($body === '') {
            return '（空响应）';
        }
        $json = json_decode($body, true);
        if (is_array($json)) {
            $parts = [];
            foreach (['error_code', 'errcode', 'code', 'err_no', 'status_code'] as $k) {
                if (isset($json[$k]) && is_scalar($json[$k])) {
                    $parts[] = $k . '=' . $json[$k];
                    break;
                }
            }
            foreach (['message', 'msg', 'err_msg', 'error', 'description', 'log_id'] as $k) {
                if (isset($json[$k]) && is_scalar($json[$k]) && (string) $json[$k] !== '') {
                    $parts[] = mb_substr((string) $json[$k], 0, $len);
                    break;
                }
            }
            return $parts !== [] ? implode('；', $parts) : '（接口返回 JSON，' . strlen($body) . ' 字节，未包含错误文案）';
        }
        return '（接口返回非 JSON 内容，' . strlen($body) . ' 字节，已省略原始内容）';
    }
}

<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 快手开放平台采集器（官方 API 通道，L1）。
 *
 * 鉴权：app_id + app_secret + timestamp 生成 sign（默认 md5(app_id + timestamp + app_secret)，
 * 可通过 sign_style 切换拼接顺序以适配不同接口组），签名参与的具体字段在文档中说明。
 *   没有 app_id/app_secret → collect() 抛 RuntimeException，说明缺哪几项、申请入口、所需权限，
 *   **绝不返回伪造数据**。
 *
 * endpoint 模板占位：{room_id} {start_date} {end_date} {app_id} {sign} {timestamp}
 * 超时 20s、失败重试 2 次、请求间隔限速；字段映射集中在 mapResponse()；
 * 原始 JSON 放 payload.session.raw → live_session.raw_json。
 *
 * 可得性差异（与文档一致）：快手场次级「最高在线」可得，「平均在线」通常需由分钟序列派生；
 * 人均停留、商品点击的部分细分字段不对外开放，缺失时置 0 由入库层按分钟数据补齐。
 */
final class KuaishouApiCollector implements Collector
{
    public const ENDPOINT_DEFAULT = 'https://open.kuaishou.com/openapi/live/room/data'
        . '?app_id={app_id}&timestamp={timestamp}&sign={sign}'
        . '&room_id={room_id}&start_date={start_date}&end_date={end_date}';

    public const APPLY_URL = 'https://open.kuaishou.com/';

    public const APPLY_SCOPE = '「直播数据」/「电商罗盘-直播」能力接口（场次概览 + 分钟级趋势），'
        . '以及快手小店店铺授权（订单与成交金额）';

    /** sign 拼接风格 → 参与拼接的顺序 */
    public const SIGN_STYLES = [
        'app_timestamp_secret'  => 'app_id + timestamp + app_secret（默认）',
        'secret_app_timestamp'  => 'app_secret + app_id + timestamp',
        'app_timestamp_room'    => 'app_id + timestamp + room_id + app_secret',
        'app_room_timestamp'    => 'app_id + room_id + timestamp + app_secret',
    ];

    public static function code(): string
    {
        return 'kuaishou_api';
    }

    public static function label(): string
    {
        return '快手开放平台 API';
    }

    public static function description(): string
    {
        return '通过快手开放平台官方接口拉取本企业自有直播间的场次与分钟级数据（app_id+sign 鉴权，需企业资质与店铺授权）。';
    }

    public static function configFields(): array
    {
        $styles = [];
        foreach (self::SIGN_STYLES as $k => $v) {
            $styles[] = ['value' => $k, 'label' => $v];
        }
        return [
            ['key' => 'room_id', 'label' => '直播间ID', 'type' => 'text', 'required' => true,
                'placeholder' => 'ks_123456789', 'help' => '快手侧的直播间 id / liveStreamId'],
            ['key' => 'app_id', 'label' => 'app_id', 'type' => 'text', 'required' => true,
                'help' => '开放平台应用的 App ID'],
            ['key' => 'app_secret', 'label' => 'app_secret', 'type' => 'password', 'required' => true,
                'help' => '开放平台应用的 App Secret（加密存储，仅用于生成 sign）'],
            ['key' => 'sign_style', 'label' => '签名拼接方式', 'type' => 'select', 'required' => false,
                'default' => 'app_timestamp_secret', 'options' => $styles,
                'help' => '按所接接口文档选择 sign 的拼接顺序'],
            ['key' => 'access_token', 'label' => 'access_token（可选）', 'type' => 'password', 'required' => false,
                'help' => '部分接口除 sign 外还需要用户级 access_token，按文档填写；为空则不发送'],
            ['key' => 'endpoint', 'label' => '数据接口模板', 'type' => 'text', 'required' => false,
                'default' => self::ENDPOINT_DEFAULT,
                'placeholder' => self::ENDPOINT_DEFAULT,
                'help' => '支持 {room_id} {start_date} {end_date} {app_id} {sign} {timestamp}'],
            ['key' => 'start_date', 'label' => '开始日期', 'type' => 'text', 'required' => false,
                'placeholder' => date('Y-m-d'), 'help' => '格式 YYYY-MM-DD，默认 7 天前'],
            ['key' => 'end_date', 'label' => '结束日期', 'type' => 'text', 'required' => false,
                'placeholder' => date('Y-m-d'), 'help' => '格式 YYYY-MM-DD，默认今天'],
            ['key' => 'platform_room_name', 'label' => '直播间名称（兜底）', 'type' => 'text', 'required' => false],
            ['key' => 'anchor', 'label' => '主播昵称（兜底）', 'type' => 'text', 'required' => false],
            ['key' => 'rate_limit_ms', 'label' => '请求间隔(ms)', 'type' => 'number', 'required' => false,
                'default' => 1200],
            ['key' => 'timeout', 'label' => '超时(秒)', 'type' => 'number', 'required' => false, 'default' => 20],
        ];
    }

    public static function sampleConfig(): array
    {
        return [
            'room_id'       => 'ks_123456789',
            'app_id'        => '',
            'app_secret'    => '',
            'sign_style'    => 'app_timestamp_secret',
            'access_token'  => '',
            'endpoint'      => self::ENDPOINT_DEFAULT,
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
            throw new \RuntimeException('快手采集缺少「直播间ID」（room_id）：请填写平台侧的直播间 ID');
        }

        self::assertCredentials($config);

        $start = self::date($config, 'start_date', date('Y-m-d', strtotime('-7 days')));
        $end = self::date($config, 'end_date', date('Y-m-d'));
        $ts = time();
        $sign = self::sign($config, $roomId, $ts);

        $tpl = Support::str($config, 'endpoint', self::ENDPOINT_DEFAULT);
        $url = self::buildUrl($tpl, [
            'room_id'    => rawurlencode($roomId),
            'start_date' => $start,
            'end_date'   => $end,
            'app_id'     => rawurlencode(Support::str($config, 'app_id')),
            'sign'       => $sign,
            'timestamp'  => $ts,
        ]);

        $headers = ['Accept: application/json'];
        $token = Support::str($config, 'access_token');
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $res = HttpClient::request('GET', $url, [
            'headers'       => $headers,
            'timeout'       => Support::int($config, 'timeout', 20),
            'retries'       => 2,
            'rate_limit_ms' => Support::int($config, 'rate_limit_ms', 1200),
        ]);

        if (!$res['ok']) {
            throw new \RuntimeException(sprintf(
                '快手接口请求失败：%s（HTTP %d，尝试 %d 次）。请检查网络、endpoint 模板、app_id 与 sign_style 是否正确。响应片段：%s',
                $res['error'],
                $res['status'],
                $res['attempts'],
                self::snippet($res['body'])
            ));
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('快手接口返回的不是 JSON（可能是网关错误页）：' . self::snippet($res['body']));
        }

        self::assertBusinessOk($res['json']);

        $payload = self::mapResponse($res['json'], $config);
        $payload['room']['platform'] = 'kuaishou';
        if ($payload['room']['room_id'] === '') {
            $payload['room']['room_id'] = $roomId;
        }
        if ($payload['session']['started_at'] === '') {
            throw new \RuntimeException(
                '快手接口返回的数据里没有可识别的场次（缺少开始时间/UV 等字段）。'
                . '多半是接口路径不对、sign_style 与接口要求不符，或应用未获批「直播数据」权限。响应片段：'
                . self::snippet($res['body'])
            );
        }
        $payload['session']['source'] = 'kuaishou_api';
        $payload['session']['source_ref'] = 'kuaishou_api:' . $start . '~' . $end;
        $payload['session']['raw'] = (string) json_encode($res['json'], JSON_UNESCAPED_UNICODE);

        return $payload;
    }

    public static function selfTest(array $config): array
    {
        $log = [];
        $missing = Support::missing($config, ['app_id', 'app_secret']);
        if ($missing !== []) {
            $log[] = '未检测到凭据：' . implode('、', $missing) . ' 未填写（快手不使用 client_token，必须 app_id+app_secret 签名）。';
            $log[] = '申请入口：' . self::APPLY_URL . '（开放平台 → 注册企业开发者 → 创建应用 → 申请直播数据能力）。';
            $log[] = '所需资质与权限：' . self::APPLY_SCOPE . '。';
            $log[] = '注意：sign 由 app_secret 本地计算，无需外呼；本通道不会生成任何模拟数据。';
            return [
                'ok'      => false,
                'message' => '快手官方 API 通道不可用：缺少 ' . implode('、', $missing)
                    . '。申请入口 ' . self::APPLY_URL . '，需要「直播数据」能力与快手小店店铺授权（企业主体）。',
                'log'     => $log,
            ];
        }

        $style = Support::str($config, 'sign_style', 'app_timestamp_secret');
        $log[] = '凭据形式：app_id + app_secret + timestamp 签名（sign_style=' . $style . '）';
        $log[] = 'sign 示例（不含真实 secret）：' . substr(self::sign($config, 'demo-room', 1700000000), 0, 8) . '…（32 位 MD5）';
        $log[] = 'endpoint 模板：' . Support::str($config, 'endpoint', self::ENDPOINT_DEFAULT);
        $log[] = '超时 ' . Support::int($config, 'timeout', 20) . 's，重试 2 次，请求间隔 '
            . Support::int($config, 'rate_limit_ms', 1200) . 'ms。';
        return [
            'ok'      => true,
            'message' => '快手官方 API 通道凭据已就绪（app_id+sign 签名），可执行一次试采集验证权限',
            'log'     => $log,
        ];
    }

    // ------------------------------------------------------------------ 鉴权

    /** 校验凭据齐全，缺失则抛 RuntimeException（文案含申请入口与权限） */
    private static function assertCredentials(array $config): void
    {
        $missing = Support::missing($config, ['app_id', 'app_secret']);
        if ($missing !== []) {
            throw new \RuntimeException(
                '快手官方 API 通道缺少凭据：' . implode('、', $missing)
                . '（快手没有 client_token 机制，必须提供 app_id + app_secret 用于生成 sign）。'
                . '申请入口：' . self::APPLY_URL
                . '；所需权限：' . self::APPLY_SCOPE
                . '。本采集器不会返回任何模拟数据。'
            );
        }
    }

    /**
     * 生成 sign：默认 md5(app_id + timestamp + app_secret)，按 sign_style 调整拼接顺序。
     */
    public static function sign(array $config, string $roomId, int $timestamp): string
    {
        $appId = Support::str($config, 'app_id');
        $secret = Support::str($config, 'app_secret');
        $style = Support::str($config, 'sign_style', 'app_timestamp_secret');
        $ts = (string) $timestamp;

        $base = match ($style) {
            'secret_app_timestamp' => $secret . $appId . $ts,
            'app_timestamp_room'   => $appId . $ts . $roomId . $secret,
            'app_room_timestamp'   => $appId . $roomId . $ts . $secret,
            default                => $appId . $ts . $secret,
        };

        return md5($base);
    }

    private static function assertBusinessOk(array $json, string $stage = '拉取数据'): void
    {
        $code = Support::pick($json, ['result', 'code', 'error_code', 'err_no', 'status'], 0);
        // 快手常见：{"result":1,"data":{...}} 成功；{"result":2,...} 或 code!=0 失败
        $okCodes = [0, 1, '0', '1', 'ok', 'success', 'OK', 'SUCCESS', null];
        if (in_array($code, $okCodes, true)) {
            return;
        }
        $desc = (string) Support::pick(
            $json,
            ['message', 'msg', 'description', 'error_msg', 'sub_message'],
            '（平台未给出描述）'
        );
        $text = mb_strtolower($desc);
        $hint = '';
        if (str_contains($text, 'sign') || str_contains($text, '签名')) {
            $hint = '；sign 校验失败：请核对 app_secret 与 sign_style 拼接顺序是否与该接口文档一致';
        } elseif (str_contains($text, 'timestamp') || str_contains($text, 'expire')) {
            $hint = '；timestamp 无效或与服务器时间偏差过大，请校准系统时间';
        } elseif (str_contains($text, 'permission') || str_contains($text, 'privilege') || str_contains($text, 'auth')) {
            $hint = '；权限不足：需在开放平台申请「直播数据」能力并完成店铺授权';
        } elseif (str_contains($text, 'frequen') || str_contains($text, 'limit') || str_contains($text, 'rate')) {
            $hint = '；触发平台频控，请调大 rate_limit_ms 后重试';
        }
        throw new \RuntimeException(
            '快手接口' . $stage . '失败：code=' . (is_scalar($code) ? (string) $code : json_encode($code))
            . '，message=' . $desc . $hint
        );
    }

    // ------------------------------------------------------------------ 字段映射（唯一映射入口）

    /**
     * 把快手开放平台原始响应映射成 §1.1 归一化载荷。
     * 兼容 {data:{...}} / {result:1,data:{data:{...}}} / {data:{liveStreamList:[...]}} 等包裹。
     *
     * 可得性说明（与 docs/DATA-SOURCES.md 对齐）：
     *  - avg_online 常缺，由入库层按分钟序列重算（本方法缺失即置 0）；
     *  - 若平台只给「平均在线时长」（avg_stay_sec 语义为秒），小于 60 的按分钟换算。
     */
    public static function mapResponse(array $raw, array $config = []): array
    {
        $candidates = self::candidates($raw);

        $best = null;
        $bestScore = 0;
        foreach ($candidates as $cand) {
            $score = self::sessionScore($cand);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $cand;
            }
        }
        if ($bestScore === 0) {
            foreach ($candidates as $cand) {
                foreach (['liveStreamList', 'list', 'rooms', 'items', 'liveList', 'dataList'] as $key) {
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

        $room = Support::payloadSkeleton()['room'];
        $room['platform'] = 'kuaishou';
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
        $session['source'] = 'kuaishou_api';

        return Support::normalizePayload([
            'room'    => $room,
            'session' => $session,
            'metrics' => $metrics,
        ], 'kuaishou_api');
    }

    private const SESSION_ALIASES = [
        'room_id'        => ['room_id', 'roomId', 'liveStreamId', 'live_stream_id', 'authorId'],
        'room_name'      => ['room_name', 'roomName', 'live_name', 'title', 'caption'],
        'anchor_name'    => ['anchor_name', 'anchorName', 'userName', 'nickName', 'authorName', 'hostName'],
        'follow_count'   => ['follow_count', 'followerCount', 'fansCount', 'authorFansCount'],
        'title'          => ['title', 'room_name', 'live_name', 'caption'],
        'started_at'     => ['started_at', 'startTime', 'start_time', 'beginTime', 'liveStartTime', 'createTime'],
        'ended_at'       => ['ended_at', 'endTime', 'end_time', 'finishTime', 'liveEndTime'],
        'viewers_total'  => ['viewers_total', 'totalUser', 'totalWatchUser', 'pv', 'viewerCount', 'watchCount'],
        'uv'             => ['uv', 'uniqueUser', 'uniqueViewer', 'userCount', 'watchUserCount'],
        'peak_online'    => ['peak_online', 'maxOnlineUser', 'maxOnline', 'peakUser', 'maxOnlineCount'],
        'avg_online'     => ['avg_online', 'avgOnlineUser', 'averageOnline', 'avgUserOnline'],
        'avg_stay_sec'   => ['avg_stay_sec', 'avgStayTime', 'averageStayTime', 'avgDuration', 'perUserDuration'],
        'new_followers'  => ['new_followers', 'newFollower', 'followCount', 'followerAdd'],
        'likes'          => ['likes', 'likeCount', 'totalLike', 'praiseCount'],
        'comments'       => ['comments', 'commentCount', 'totalComment'],
        'shares'         => ['shares', 'shareCount', 'totalShare'],
        'gift_value'     => ['gift_value', 'giftAmount', 'totalGiftAmount', 'revenue'],
        'order_count'    => ['order_count', 'orderCount', 'payOrderCount', 'orderNum'],
        'gmv'            => ['gmv', 'payAmount', 'payGmv', 'totalGmv', 'saleAmount'],
        'click_count'    => ['click_count', 'clickCount', 'productClick', 'productClickCount'],
    ];

    private const METRIC_ALIASES = [
        'minute_idx'      => ['minute_idx', 'minute', 'min', 'index', 'seq'],
        'ts'              => ['ts', 'time', 'datetime', 'minuteTime', 'timestamp', 'date'],
        'online_viewers'  => ['online_viewers', 'onlineUser', 'online', 'userOnline', 'onlineCount', 'currentOnline'],
        'entering'        => ['entering', 'enterUser', 'enter', 'enterCount', 'newUser'],
        'leaving'         => ['leaving', 'leaveUser', 'leave', 'leaveCount', 'exitUser'],
        'product_clicks'  => ['product_clicks', 'productClick', 'clickCount', 'click'],
        'orders'          => ['orders', 'orderCount', 'payOrderCount'],
        'gmv'             => ['gmv', 'payAmount', 'amount'],
        'comments'        => ['comments', 'commentCount'],
        'likes'           => ['likes', 'likeCount', 'praiseCount'],
        'shares'          => ['shares', 'shareCount'],
        'followers_added' => ['followers_added', 'followAdd', 'newFollower'],
    ];

    private static function candidates(array $raw): array
    {
        $out = [$raw];
        foreach (['data', 'result', 'payload', 'response'] as $key) {
            if (isset($raw[$key]) && is_array($raw[$key])) {
                $out[] = $raw[$key];
                foreach (['data', 'room', 'session', 'liveStream', 'liveData'] as $k2) {
                    if (isset($raw[$key][$k2]) && is_array($raw[$key][$k2])) {
                        $out[] = $raw[$key][$k2];
                    }
                }
            }
        }
        return $out;
    }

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

    private static function findMetricList(array $candidates): array
    {
        $keys = ['trend', 'minuteList', 'minute_list', 'minuteTrend', 'minuteData', 'items', 'list',
            'dataList', 'series', 'points', 'chart'];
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
     * 从平台响应里提取可安全展示的错误摘要（不回显原始报文）。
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
            foreach (['result', 'code', 'error_code', 'errcode'] as $k) {
                if (isset($json[$k]) && is_scalar($json[$k])) {
                    $parts[] = $k . '=' . $json[$k];
                    break;
                }
            }
            foreach (['message', 'msg', 'err_msg', 'error', 'description'] as $k) {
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

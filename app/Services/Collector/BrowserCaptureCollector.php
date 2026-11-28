<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 授权浏览器导出采集器（L2 通道，默认关闭）。
 *
 * 定位：官方 API 拿不到的字段（例如后台页面才展示的分钟级在线曲线），
 * 由运营人员在自己**有权限的后台页面**（如抖音创作者中心 / 巨量百应大屏、快手小店罗盘）
 * 手动导出 JSON 后上传。系统只做结构校验与入库，不做任何抓取。
 *
 * 合规底线（默认 enabled=false，就是为了强制走一次人工确认为什么要开）：
 *   1) 只采本企业自有直播间，且 payload.authorization 必须写明授权人与授权时间；
 *   2) 不采观众个人级数据（昵称 / 头像 / 手机号 / 收货地址 / 设备号等）；
 *   3) 不绕过任何鉴权：不逆向 x-bogus / a_bogus 等签名，不做模拟登录与高频自动抓取；
 *   4) 数据不得转售、不得对外提供。
 *
 * 未开启时 collect() 直接抛异常，说明原因与开启方式，绝不返回任何数据。
 */
final class BrowserCaptureCollector implements Collector
{
    public const FORMAT = 'live-insight-browser-capture';

    public const VERSION = 1;

    public const COMPLIANCE = [
        '只采本企业自有直播间，并在 authorization 中写明授权人、授权时间与授权范围',
        '不采观众个人级数据（昵称、头像、手机号、收货地址、设备号等）',
        '不绕过任何鉴权：不逆向 x-bogus / a_bogus 等签名，不做模拟登录与高频自动抓取',
        '数据仅限本企业内部使用，不得转售或对外提供',
    ];

    public static function code(): string
    {
        return 'browser';
    }

    public static function label(): string
    {
        return '授权浏览器导出（JSON 上传）';
    }

    public static function description(): string
    {
        return '接收运营人员从自有后台页面人工导出的 JSON（含授权信息）。默认关闭，'
            . '必须在明确授权后手动开启；系统只做结构校验与入库，不发起任何网络抓取。';
    }

    public static function configFields(): array
    {
        return [
            ['key' => 'enabled', 'label' => '启用该通道', 'type' => 'checkbox', 'required' => false,
                'default' => 0, 'help' => '默认关闭。开启即表示你确认已完成下方的「授权确认」。'],
            ['key' => 'confirm_authorized', 'label' => '授权确认', 'type' => 'checkbox', 'required' => false,
                'default' => 0, 'help' => '我已取得该直播间的数据导出授权，且数据不含观众个人级信息'],
            ['key' => 'authorized_by', 'label' => '授权人', 'type' => 'text', 'required' => false,
                'placeholder' => '例如：运营负责人-张三',
                'help' => '写入 payload.authorization；文件内已有 granted_by 时以文件为准'],
            ['key' => 'path', 'label' => '导出文件路径', 'type' => 'text', 'required' => false,
                'placeholder' => 'D:\\exports\\douyin-20261110.json'],
            ['key' => 'content', 'label' => '导出内容（JSON 文本）', 'type' => 'textarea', 'required' => false,
                'help' => '与 path 二选一；填写 content 时优先使用 content'],
            ['key' => 'platform', 'label' => '平台', 'type' => 'select', 'required' => false,
                'default' => 'douyin', 'options' => Support::platformOptions()],
        ];
    }

    public static function sampleConfig(): array
    {
        return [
            'enabled'            => 0,
            'confirm_authorized' => 0,
            'authorized_by'      => '运营负责人-张三',
            'path'               => 'D:\\exports\\douyin-20261110.json',
            'content'            => '',
            'platform'           => 'douyin',
        ];
    }

    // ------------------------------------------------------------------ 采集

    public static function collect(array $config): array
    {
        self::assertEnabled($config);

        $raw = self::readSource($config);
        $data = self::decodeJson($raw);

        $payload = self::mapExport($data, $config);

        if ($payload['session']['started_at'] === '') {
            throw new \RuntimeException(
                '授权导出文件缺少「session.started_at」（开播时间，格式 Y-m-d H:i:s）。'
                . '导出结构示例见 docs/DATA-SOURCES.md「授权浏览器导出」一节。'
            );
        }

        $payload['session']['source'] = 'browser';
        $payload['session']['source_ref'] = 'browser:' . substr(hash('sha256', $raw), 0, 16);
        $payload['session']['raw'] = (string) json_encode($data, JSON_UNESCAPED_UNICODE);
        $payload['session']['browser_capture'] = [
            'format'     => self::FORMAT,
            'version'    => self::VERSION,
            'authorized' => is_array($data['authorization'] ?? null) ? $data['authorization'] : [],
            'compliance' => self::COMPLIANCE,
        ];

        return $payload;
    }

    public static function selfTest(array $config): array
    {
        if (!Support::bool($config, 'enabled', false)) {
            return [
                'ok'      => false,
                'message' => '授权导出通道当前关闭（enabled=false）——这是默认的安全状态：该通道需要人工从'
                    . '自有后台导出数据，系统默认关闭以避免未经授权采集。',
                'log'     => [
                    '合规要求：' . implode('；', self::COMPLIANCE) . '。',
                    '开启方式：把 config.enabled 置为 true，并勾选 confirm_authorized（命令行等价写法：'
                        . '--config=\'{"enabled":true,"confirm_authorized":true,"path":"..."}\'）。',
                    '替代方案：优先使用官方 API 通道；CSV 通道为保底主通道。',
                ],
            ];
        }

        $log = ['通道已开启（enabled=true）。'];
        if (!Support::bool($config, 'confirm_authorized', false)) {
            $log[] = '注意：confirm_authorized 未勾选，collect() 会拒绝执行。';
        }
        try {
            $data = self::decodeJson(self::readSource($config));
            $payload = self::mapExport($data, $config);
            $log[] = '导出结构校验通过：metrics ' . count($payload['metrics']) . ' 行，authorization='
                . json_encode(
                    $payload['session']['browser_capture']['authorized'] ?? [],
                    JSON_UNESCAPED_UNICODE
                );
            $log[] = '合规要求：' . implode('；', self::COMPLIANCE) . '。';
            return ['ok' => true, 'message' => '授权导出通道可用（结构校验通过）', 'log' => $log];
        } catch (\Throwable $e) {
            $log[] = '结构校验失败：' . $e->getMessage();
            return [
                'ok'      => false,
                'message' => '授权导出通道已开启，但样例数据校验失败：' . $e->getMessage(),
                'log'     => $log,
            ];
        }
    }

    // ------------------------------------------------------------------ 结构与样例

    /** 导出 JSON 的结构定义（文档据此生成说明） */
    public static function schema(): array
    {
        return [
            'format'        => self::FORMAT,
            'version'       => self::VERSION,
            'exported_at'   => '导出时间，Y-m-d H:i:s',
            'authorization' => [
                'granted_by' => '授权人（真实姓名或工号）',
                'granted_at' => '授权时间 Y-m-d',
                'scope'      => '授权范围，例如：本企业自有抖音直播间 7123****',
                'proof'      => '授权凭据说明（合同编号 / 邮件主题等）',
            ],
            'room'    => ['platform', 'room_id', 'room_name', 'anchor_name', 'category', 'follow_count'],
            'session' => [
                'title', 'started_at', 'ended_at', 'viewers_total', 'uv', 'peak_online', 'avg_online',
                'avg_stay_sec', 'new_followers', 'likes', 'comments', 'shares', 'gift_value',
                'order_count', 'gmv', 'click_count',
            ],
            'metrics' => [[
                'minute_idx', 'ts', 'online_viewers', 'entering', 'leaving', 'product_clicks',
                'orders', 'gmv', 'comments', 'likes', 'shares', 'followers_added',
            ]],
        ];
    }

    /** 可直接上传的样例（含授权信息与 3 行分钟数据） */
    public static function template(): array
    {
        return [
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'exported_at' => '2026-11-10 23:10:00',
            'authorization' => [
                'granted_by' => '运营负责人-张三',
                'granted_at' => '2026-11-01',
                'scope'      => '本企业自有直播间 7123456789012345678',
                'proof'      => '内部授权邮件《直播数据导出授权》2026-11-01',
            ],
            'room' => [
                'platform'     => 'douyin',
                'room_id'      => '7123456789012345678',
                'room_name'    => '冬季羽绒服专场',
                'anchor_name'  => '小助手',
                'category'     => '服饰',
                'follow_count' => 128000,
            ],
            'session' => [
                'title'         => '冬季羽绒服专场',
                'started_at'    => '2026-11-10 20:00:00',
                'ended_at'      => '2026-11-10 20:03:00',
                'peak_online'   => 4200,
                'uv'            => 9600,
                'avg_stay_sec'  => 186,
                'gmv'           => 18400.00,
                'order_count'   => 96,
                'click_count'   => 1500,
                'new_followers' => 320,
            ],
            'metrics' => [
                ['minute_idx' => 0, 'ts' => '2026-11-10 20:00:00', 'online_viewers' => 2600,
                    'entering' => 2600, 'leaving' => 0, 'product_clicks' => 210, 'orders' => 8,
                    'gmv' => 1520.00, 'comments' => 45, 'likes' => 180, 'shares' => 12, 'followers_added' => 30],
                ['minute_idx' => 1, 'ts' => '2026-11-10 20:01:00', 'online_viewers' => 3600,
                    'entering' => 1400, 'leaving' => 400, 'product_clicks' => 380, 'orders' => 26,
                    'gmv' => 4980.00, 'comments' => 62, 'likes' => 240, 'shares' => 18, 'followers_added' => 44],
                ['minute_idx' => 2, 'ts' => '2026-11-10 20:02:00', 'online_viewers' => 4200,
                    'entering' => 1200, 'leaving' => 600, 'product_clicks' => 420, 'orders' => 33,
                    'gmv' => 6100.00, 'comments' => 71, 'likes' => 260, 'shares' => 21, 'followers_added' => 51],
            ],
        ];
    }

    // ------------------------------------------------------------------ 内部

    /** 未开启时抛出带合规说明的异常 */
    private static function assertEnabled(array $config): void
    {
        if (!Support::bool($config, 'enabled', false)) {
            throw new \RuntimeException(
                '授权浏览器导出通道未开启（enabled=false），已拒绝导入。原因：该通道需要人工从自有后台'
                . '导出数据，系统默认关闭以避免未经授权采集。合规要求：'
                . implode('；', self::COMPLIANCE)
                . '。开启方式：把 config.enabled 置为 true 并勾选 confirm_authorized，'
                . '命令行示例：--config=\'{"enabled":true,"confirm_authorized":true,"path":"D:\\\\exports\\\\room.json"}\'。'
                . '若尚未取得授权，请改用官方 API 通道或 CSV 通道。'
            );
        }
        if (!Support::bool($config, 'confirm_authorized', false)) {
            throw new \RuntimeException(
                '授权浏览器导出通道缺少授权确认（confirm_authorized=false）。请先确认：'
                . implode('；', self::COMPLIANCE)
                . '。确认后把 config.confirm_authorized 置为 true。'
            );
        }
    }

    /** 读取 path 或 content（content 优先） */
    private static function readSource(array $config): string
    {
        $content = Support::str($config, 'content');
        if ($content !== '') {
            return $content;
        }
        $path = Support::str($config, 'path');
        if ($path === '') {
            throw new \RuntimeException(
                '授权导出通道缺少数据：请在配置中填写 path（导出文件路径）或 content（JSON 文本）。'
            );
        }
        if (!is_file($path)) {
            throw new \RuntimeException('授权导出文件不存在：' . $path);
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('授权导出文件读取失败：' . $path . '（检查路径与文件权限）');
        }
        return $raw;
    }

    private static function decodeJson(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new \RuntimeException('授权导出内容为空');
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('授权导出内容不是合法 JSON：' . json_last_error_msg());
        }
        return $data;
    }

    /** 导出 JSON → §1.1 归一化载荷 */
    private static function mapExport(array $data, array $config): array
    {
        $format = (string) Support::pick($data, ['format'], self::FORMAT);
        if ($format !== self::FORMAT) {
            throw new \RuntimeException(
                '授权导出文件的 format 字段应为 "' . self::FORMAT . '"，实际为 "' . $format
                . '"。请按 docs/DATA-SOURCES.md 的结构导出。'
            );
        }
        $version = (int) Support::pick($data, ['version'], self::VERSION);
        if ($version > self::VERSION) {
            throw new \RuntimeException(
                '授权导出文件版本 ' . $version . ' 高于本系统支持的 ' . self::VERSION
                . '，请升级系统或降级导出格式。'
            );
        }

        // 授权信息：优先取文件内，其次取配置
        $auth = is_array($data['authorization'] ?? null) ? $data['authorization'] : [];
        $authorized = [
            'granted_by' => (string) Support::pick(
                $auth,
                ['granted_by', 'authorized_by'],
                Support::str($config, 'authorized_by')
            ),
            'granted_at' => (string) Support::pick($auth, ['granted_at', 'granted_date']),
            'scope'      => (string) Support::pick($auth, ['scope']),
            'proof'      => (string) Support::pick($auth, ['proof', 'evidence']),
        ];
        if ($authorized['granted_by'] === '' || $authorized['granted_at'] === '') {
            throw new \RuntimeException(
                '授权导出文件缺少 authorization（granted_by 授权人 / granted_at 授权时间）。'
                . '合规要求：必须能追溯到明确的导出授权，故拒绝导入。'
            );
        }

        $room = Support::payloadSkeleton()['room'];
        $roomIn = is_array($data['room'] ?? null) ? $data['room'] : [];
        $room['platform'] = Support::platform((string) Support::pick(
            $roomIn,
            ['platform'],
            Support::str($config, 'platform', 'other')
        ));
        $room['room_id'] = (string) Support::pick($roomIn, ['room_id', 'roomId'], '');
        $room['room_name'] = (string) Support::pick($roomIn, ['room_name', 'roomName', 'title'], '');
        $room['anchor_name'] = (string) Support::pick($roomIn, ['anchor_name', 'anchorName'], '');
        $room['category'] = (string) Support::pick($roomIn, ['category'], '');
        $n = Support::numOrNull(Support::pick($roomIn, ['follow_count', 'follower_count']));
        $room['follow_count'] = $n === null ? 0 : (int) round(max(0.0, $n));
        if ($room['room_id'] === '') {
            throw new \RuntimeException('授权导出文件缺少 room.room_id（平台侧直播间编号）');
        }

        $session = Support::payloadSkeleton()['session'];
        $sIn = is_array($data['session'] ?? null) ? $data['session'] : [];
        $session['title'] = (string) Support::pick($sIn, ['title'], $room['room_name']);
        $session['started_at'] = (string) (Support::timeOrNull(Support::pick($sIn, ['started_at', 'start_time'])) ?? '');
        $session['ended_at'] = Support::timeOrNull(Support::pick($sIn, ['ended_at', 'end_time']));
        foreach ([
            'viewers_total', 'uv', 'peak_online', 'avg_online', 'avg_stay_sec', 'new_followers',
            'likes', 'comments', 'shares', 'order_count', 'click_count',
        ] as $k) {
            $v = Support::numOrNull(Support::pick($sIn, [$k]));
            $session[$k] = $v === null ? 0 : (int) round(max(0.0, $v));
        }
        foreach (['gift_value', 'gmv'] as $k) {
            $v = Support::numOrNull(Support::pick($sIn, [$k]));
            $session[$k] = $v === null ? 0.0 : round(max(0.0, $v), 2);
        }

        $metrics = [];
        $rows = $data['metrics'] ?? [];
        if (!is_array($rows)) {
            throw new \RuntimeException('授权导出文件的 metrics 必须是数组');
        }
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('授权导出文件 metrics[' . $i . '] 不是对象');
            }
            // 白名单裁剪：只保留契约字段，任何额外键（可能是个人级信息）一律丢弃
            $clean = Support::metricDefaults();
            foreach (Support::METRIC_FIELDS as $field) {
                if (array_key_exists($field, $row)) {
                    $clean[$field] = $row[$field];
                }
            }
            $metrics[] = $clean;
        }

        $payload = Support::normalizePayload([
            'room'    => $room,
            'session' => $session,
            'metrics' => $metrics,
        ], 'browser');
        $payload['session']['browser_capture'] = ['authorized' => $authorized];

        return $payload;
    }
}

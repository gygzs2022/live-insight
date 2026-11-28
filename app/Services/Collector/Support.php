<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 采集器公共工具：配置读取、数值/时间解析、表头归一化、载荷骨架。
 * 只做纯函数处理，不触库、不联网。
 */
final class Support
{
    /** 平台白名单 */
    private const PLATFORMS = ['douyin' => '抖音', 'kuaishou' => '快手', 'other' => '其他'];

    /** 分钟级指标字段（归一化载荷 metrics 行的合法键） */
    public const METRIC_FIELDS = [
        'minute_idx', 'ts', 'online_viewers', 'entering', 'leaving',
        'product_clicks', 'orders', 'gmv', 'comments', 'likes',
        'shares', 'followers_added',
    ];

    /** 场次级字段（归一化载荷 session 的合法键） */
    public const SESSION_FIELDS = [
        'title', 'started_at', 'ended_at', 'duration_sec', 'viewers_total', 'uv',
        'peak_online', 'avg_online', 'avg_stay_sec', 'new_followers',
        'likes', 'comments', 'shares', 'gift_value', 'order_count', 'gmv',
        'click_count', 'end_date',
    ];

    /** 读取配置：不存在或为 null / 空字符串时返回默认值 */
    public static function cfg(array $config, string $key, $default = null)
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return $default;
        }
        if (is_string($config[$key]) && trim($config[$key]) === '' && $default !== null) {
            return $default;
        }
        return $config[$key];
    }

    public static function str(array $config, string $key, string $default = ''): string
    {
        $v = self::cfg($config, $key, $default);
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public static function int(array $config, string $key, int $default = 0): int
    {
        $v = self::cfg($config, $key, $default);
        if (is_int($v)) {
            return $v;
        }
        if (is_numeric($v)) {
            return (int) $v;
        }
        return $default;
    }

    public static function float(array $config, string $key, float $default = 0.0): float
    {
        $v = self::cfg($config, $key, $default);
        if (is_numeric($v)) {
            return (float) $v;
        }
        return $default;
    }

    /** 布尔：支持 true/false/1/0/yes/no/on/off */
    public static function bool(array $config, string $key, bool $default = false): bool
    {
        $v = self::cfg($config, $key, $default);
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return $v != 0;
        }
        $s = strtolower(trim((string) $v));
        if (in_array($s, ['1', 'true', 'yes', 'on', 'y'], true)) {
            return true;
        }
        if (in_array($s, ['0', 'false', 'no', 'off', 'n', ''], true)) {
            return false;
        }
        return $default;
    }

    /** 平台代码校验：非法值回落到 douyin */
    public static function platform(string $raw): string
    {
        $p = strtolower(trim($raw));
        $alias = [
            '抖音' => 'douyin', 'douyin' => 'douyin', 'dy' => 'douyin',
            '快手' => 'kuaishou', 'kuaishou' => 'kuaishou', 'ks' => 'kuaishou',
            'other' => 'other', '其他' => 'other',
        ];
        return $alias[$p] ?? (isset(self::PLATFORMS[$p]) ? $p : 'douyin');
    }

    public static function platformOptions(): array
    {
        return self::PLATFORMS;
    }

    /**
     * 解析时间字符串为 'Y-m-d H:i:s'；无法识别返回 null。
     * 兼容：2026-11-10 20:00:00 / 2026-11-10 20:00 / 2026/11/10 20:00
     *       2026-11-10T20:00:00 / 2026-11-10T20:00:00+08:00 / 2026-11-10
     */
    public static function parseDateTime($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            $s = trim((string) $raw);
            // 13 位毫秒时间戳 / 10 位秒时间戳
            if (preg_match('/^\d{13}$/', $s)) {
                return date('Y-m-d H:i:s', (int) intdiv((int) $s, 1000));
            }
            if (preg_match('/^\d{10}$/', $s)) {
                return date('Y-m-d H:i:s', (int) $s);
            }
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '-' || $s === '—' || strcasecmp($s, 'null') === 0) {
            return null;
        }
        $s = str_replace(['T', '/', '．'], [' ', '-', '.'], $s);
        // 去掉毫秒与 +08:00 之类的时区后缀
        $s = preg_replace('/\.\d+$/', '', $s);
        $s = preg_replace('/([+-]\d{2}:?\d{2}|Z)$/', '', $s);
        $s = trim((string) $s);
        $formats = ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'Y-m-d H:i:s.u'];
        foreach ($formats as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $s);
            if ($dt instanceof \DateTimeImmutable) {
                $check = $dt->format($fmt);
                if ($check === $s || ltrim($check, '0') === ltrim($s, '0')) {
                    return $dt->format('Y-m-d H:i:s');
                }
            }
        }
        $ts = strtotime($s);
        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }

    /**
     * 解析数值文本。规则对齐需求基线 AC-ING-06：
     *   "1,234" → 1234、"12%" → 0.12、"3.5万" → 35000、"abc" → 无效
     *
     * @return array{value:?float, kind:string, note:string}
     *         kind ∈ number|percent|empty|invalid
     */
    public static function parseNumber($raw): array
    {
        if ($raw === null) {
            return ['value' => null, 'kind' => 'empty', 'note' => ''];
        }
        if (is_int($raw) || is_float($raw)) {
            return ['value' => (float) $raw, 'kind' => 'number', 'note' => ''];
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '-' || $s === '--' || $s === '—' || $s === '空'
            || strcasecmp($s, 'null') === 0 || strcasecmp($s, 'n/a') === 0 || $s === '/') {
            return ['value' => null, 'kind' => 'empty', 'note' => ''];
        }
        $kind = 'number';
        $note = '';
        // 百分号：12% → 0.12
        if (mb_substr($s, -1) === '%' || mb_substr($s, -1) === '％') {
            $kind = 'percent';
            $s = mb_substr($s, 0, -1);
        }
        // 万 / 亿 / k / w
        $mult = 1.0;
        $last = mb_substr($s, -1);
        if ($last === '万') {
            $mult = 10000.0;
            $s = mb_substr($s, 0, -1);
        } elseif ($last === '亿') {
            $mult = 100000000.0;
            $s = mb_substr($s, 0, -1);
        } elseif (in_array(strtolower($last), ['k'], true)) {
            $mult = 1000.0;
            $s = mb_substr($s, 0, -1);
        } elseif (in_array(strtolower($last), ['w'], true)) {
            $mult = 10000.0;
            $s = mb_substr($s, 0, -1);
        }
        // 货币符号、千分位、空格、全角
        $s = str_replace(
            ['¥', '￥', '$', '€', '£', '元', ',', '，', ' ', "\u{00a0}", '　', '_'],
            '',
            $s
        );
        $s = mb_convert_kana($s, 'n', 'UTF-8'); // 全角数字/小数点 → 半角
        if ($s === '' || !is_numeric($s)) {
            return ['value' => null, 'kind' => 'invalid', 'note' => '不是数字：' . (string) $raw];
        }
        return ['value' => ((float) $s) * $mult, 'kind' => $kind, 'note' => $note];
    }

    /** 表头/字典键归一化：小写、去空白、去括号说明、去下划线 */
    public static function normalizeKey(string $raw): string
    {
        $s = trim($raw);
        $s = str_replace(["\u{feff}", "\u{3000}"], '', $s);
        $s = preg_replace('/[（(][^）)]*[）)]/u', '', $s) ?? $s; // 去掉 (人)/(%vol) 之类的说明
        $s = mb_strtolower($s);
        $s = preg_replace('/[\s_\-·\x{00a0}]+/u', '', $s) ?? $s;
        return trim($s);
    }

    /** 时间加分钟 */
    public static function addMinutes(string $dt, int $minutes): string
    {
        $ts = strtotime($dt);
        return date('Y-m-d H:i:s', ($ts === false ? time() : $ts) + $minutes * 60);
    }

    /** 两个时间点相差秒数（非负） */
    public static function diffSeconds(string $from, string $to): int
    {
        $a = strtotime($from);
        $b = strtotime($to);
        if ($a === false || $b === false) {
            return 0;
        }
        return max(0, $b - $a);
    }

    /** 带范围的整数截断 */
    public static function clampInt(float $v, int $min, int $max): int
    {
        $n = (int) round($v);
        return max($min, min($max, $n));
    }

    /** 载荷骨架：保证 §1.1 的所有键都存在 */
    public static function payloadSkeleton(): array
    {
        return [
            'room'    => [
                'platform'     => 'douyin',
                'room_id'      => '',
                'room_name'    => '',
                'anchor_name'  => '',
                'category'     => '',
                'follow_count' => 0,
            ],
            'session' => [
                'title'         => '',
                'started_at'    => '',
                'ended_at'      => null,
                'duration_sec'  => null,
                'viewers_total' => 0,
                'uv'            => 0,
                'peak_online'   => null,
                'avg_online'    => null,
                'avg_stay_sec'  => 0,
                'new_followers' => 0,
                'likes'         => 0,
                'comments'      => 0,
                'shares'        => 0,
                'gift_value'    => 0.0,
                'order_count'   => 0,
                'gmv'           => 0.0,
                'click_count'   => 0,
                'source'        => '',
                'source_ref'    => '',
            ],
            'metrics' => [],
        ];
    }

    /** 分钟行默认值 */
    public static function metricDefaults(): array
    {
        return [
            'minute_idx'      => 0,
            'ts'              => '',
            'online_viewers'  => 0,
            'entering'        => 0,
            'leaving'         => 0,
            'product_clicks'  => 0,
            'orders'          => 0,
            'gmv'             => 0.0,
            'comments'        => 0,
            'likes'           => 0,
            'shares'          => 0,
            'followers_added' => 0,
        ];
    }

    /** 把任意结构补成合法载荷（缺键补默认，多余键丢弃） */
    public static function normalizePayload(array $payload, string $source): array
    {
        $out = self::payloadSkeleton();
        foreach (['platform', 'room_id', 'room_name', 'anchor_name', 'category', 'follow_count'] as $k) {
            if (isset($payload['room'][$k])) {
                $out['room'][$k] = $payload['room'][$k];
            }
        }
        $out['room']['platform'] = self::platform((string) $out['room']['platform']);
        $out['room']['room_id'] = (string) $out['room']['room_id'];
        $out['room']['follow_count'] = self::clampInt((float) $out['room']['follow_count'], 0, 100000000);

        if (isset($payload['session']) && is_array($payload['session'])) {
            foreach (self::SESSION_FIELDS as $k) {
                if (array_key_exists($k, $payload['session'])) {
                    $out['session'][$k] = $payload['session'][$k];
                }
            }
        }
        $out['session']['source'] = (string) ($payload['session']['source'] ?? $source);
        $out['session']['source_ref'] = (string) ($payload['session']['source_ref'] ?? '');

        $metrics = $payload['metrics'] ?? [];
        if (is_array($metrics)) {
            foreach ($metrics as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = self::metricDefaults();
                foreach (self::METRIC_FIELDS as $k) {
                    if (array_key_exists($k, $row)) {
                        $item[$k] = $row[$k];
                    }
                }
                $out['metrics'][] = $item;
            }
        }
        return $out;
    }

    /** 合规提示（浏览器通道与 API 通道共用的标准文案） */
    public static function complianceNote(): string
    {
        return '仅可采集本企业自有直播间、且经平台授权或本企业后台导出的数据；'
            . '不得绕过平台鉴权、不得采集用户级个人信息、不得转售。';
    }

    // ------------------------------------------------------------------ 官方 API 映射用

    /**
     * 从数组里按候选键取第一个有值的字段（值为 null/空串/空数组时跳过）。
     * 支持嵌套取值：键名里带 "." 时按路径下钻，如 'author.nickname'。
     */
    public static function pick(array $src, array $keys, $default = null)
    {
        foreach ($keys as $key) {
            $cur = $src;
            $ok = true;
            foreach (explode('.', $key) as $seg) {
                if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                    $ok = false;
                    break;
                }
                $cur = $cur[$seg];
            }
            if (!$ok || $cur === null || $cur === '' || $cur === []) {
                continue;
            }
            return $cur;
        }
        return $default;
    }

    /**
     * 把平台返回的值转成数字（兼容 "1,234" / "12%" / "3.5万" / 数字字符串）。
     * 无法识别或为空时返回 null，绝不用 0 冒充缺失值。
     */
    public static function numOrNull($v): ?float
    {
        if ($v === null || $v === '' || is_bool($v)) {
            return null;
        }
        $p = self::parseNumber($v);
        return $p['value'];
    }

    /** 把平台返回的时间（秒/毫秒时间戳或时间字符串）转成 'Y-m-d H:i:s'，失败返回 null */
    public static function timeOrNull($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return self::parseDateTime($v);
    }

    /** 列出缺失的配置项（返回配置键名数组，保持传入顺序） */
    public static function missing(array $config, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            if (self::str($config, $key) === '') {
                $out[] = $key;
            }
        }
        return $out;
    }
}

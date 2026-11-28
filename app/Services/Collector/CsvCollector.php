<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * CSV 导入采集器（L0 保底主通道）。
 *
 * 支持：
 * - path（服务器本地路径）或 content（直接贴文本/上传后的字符串）；
 * - UTF-8（含 BOM）、GBK/GB18030 自动识别转码；
 * - 中英文表头别名（在线人数 / online_viewers / 在线 …），未知列自动忽略；
 * - 缺列容错：只要「开播时间或时间列 + 直播间ID」能确定，其余列缺失按 0 处理；
 * - 逐行错误收集（文件行号 + 原因），有效行 ≥ 40% 才成功，否则抛出异常并附前 5 条错误；
 * - 两种形态：分钟明细（含「分钟/时间」列）与场次汇总（单行，只有 GMV/订单/UV 等）。
 *
 * 合规：CSV 必须来自本企业后台自有直播间的导出，不得包含观众昵称/手机号等个人信息列
 * （出现时只做忽略并给出提示，不入库）。
 */
final class CsvCollector implements Collector
{
    /** 有效行占比门槛（对齐需求基线 AC-ING-04） */
    public const MIN_VALID_RATIO = 0.4;

    /** 单文件大小上限 20MB */
    private const MAX_BYTES = 20971520;

    /** 个人信息列：识别到直接忽略，不入库（合规红线 C3） */
    private const PII_KEYS = [
        '昵称', '用户昵称', '用户名', '手机号', '手机', '电话', '身份证', '微信号',
        '收货人', '收货地址', '地址', 'avatar', 'nickname', 'mobile', 'phone', 'email', 'userid',
    ];

    public static function code(): string
    {
        return 'csv';
    }

    public static function label(): string
    {
        return 'CSV 导入';
    }

    public static function description(): string
    {
        return '从本企业直播后台导出的 CSV 导入（UTF-8/GBK 自动识别，中英文表头，缺列容错）。保底主通道。';
    }

    public static function configFields(): array
    {
        return [
            ['key' => 'path', 'label' => 'CSV 文件路径', 'type' => 'text', 'required' => false,
                'placeholder' => 'D:\\exports\\session-20261110.csv',
                'help' => '服务器本地绝对路径；与「文件内容」二选一'],
            ['key' => 'content', 'label' => 'CSV 文件内容', 'type' => 'textarea', 'required' => false,
                'placeholder' => '分钟,在线人数,进入人数,...',
                'help' => '网页上传后把文本直接传进来；与「文件路径」二选一'],
            ['key' => 'platform', 'label' => '平台', 'type' => 'select', 'required' => false,
                'options' => Support::platformOptions(), 'default' => 'douyin',
                'help' => '文件里没有「平台」列时使用此值'],
            ['key' => 'room_id', 'label' => '直播间ID', 'type' => 'text', 'required' => false,
                'placeholder' => 'room-001', 'help' => '文件里没有「直播间ID」列时必须填写'],
            ['key' => 'room_name', 'label' => '直播间名称', 'type' => 'text', 'required' => false],
            ['key' => 'anchor', 'label' => '主播昵称', 'type' => 'text', 'required' => false],
            ['key' => 'started_at', 'label' => '开播时间', 'type' => 'text', 'required' => false,
                'placeholder' => '2026-11-10 20:00:00',
                'help' => '文件里没有「开播时间」列时的兜底值，格式 Y-m-d H:i:s'],
            ['key' => 'encoding', 'label' => '编码', 'type' => 'select', 'required' => false,
                'options' => ['auto' => '自动识别', 'utf-8' => 'UTF-8', 'gbk' => 'GBK/GB18030'],
                'default' => 'auto'],
            ['key' => 'delimiter', 'label' => '分隔符', 'type' => 'select', 'required' => false,
                'options' => ['auto' => '自动识别', ',' => '逗号 ,', ';' => '分号 ;', "\t" => '制表符 \\t'],
                'default' => 'auto'],
            ['key' => 'on_error', 'label' => '坏行处理', 'type' => 'select', 'required' => false,
                'options' => ['skip' => '跳过并记录', 'fail' => '立即失败'],
                'default' => 'skip',
                'help' => '默认跳过坏行（有效行 ≥ 40% 仍算成功）'],
        ];
    }

    public static function sampleConfig(): array
    {
        return [
            'path'      => 'D:\\exports\\demo-session.csv',
            'content'   => '',
            'platform'  => 'douyin',
            'room_id'   => 'room-001',
            'started_at' => date('Y-m-d') . ' 20:00:00',
            'encoding'  => 'auto',
            'delimiter' => 'auto',
            'on_error'  => 'skip',
        ];
    }

    /** 标准 CSV 模板（含 2 行样例数据，文档与「下载模板」共用） */
    public static function template(): string
    {
        $head = '分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注';
        $rows = [
            '0,2026-11-10 20:00:00,1820,1820,0,210,3,596.00,18,96,4,12',
            '1,2026-11-10 20:01:00,2110,520,230,265,5,1043.00,24,132,7,15',
            '2,2026-11-10 20:02:00,2390,610,330,331,9,1877.00,31,180,11,22',
        ];
        return $head . "\n" . implode("\n", $rows) . "\n";
    }

    public static function collect(array $config): array
    {
        $text = self::readInput($config);
        $result = self::parse($text, $config);

        if ($result['errors'] !== [] && Support::str($config, 'on_error', 'skip') === 'fail') {
            throw new \RuntimeException(
                'CSV 第 ' . $result['errors'][0]['line'] . ' 行解析失败：' . $result['errors'][0]['reason']
            );
        }
        if ($result['rows'] === 0) {
            throw new \RuntimeException(
                'CSV 没有可导入的数据行（共 ' . $result['total'] . ' 行数据，' . count($result['errors']) . ' 行无效）'
                . ($result['errors'] !== [] ? '；首条错误：第 ' . $result['errors'][0]['line'] . ' 行 ' . $result['errors'][0]['reason'] : '')
            );
        }

        $payload = Support::normalizePayload(
            ['room' => $result['room'], 'session' => $result['session'], 'metrics' => $result['metrics']],
            'csv'
        );
        $payload['session']['source'] = 'csv';
        $payload['session']['source_ref'] = self::text($result['source_ref'], 191);
        // 解析报告：让入库层能把「文件总行数 / 被拒行数 / 逐行错误」写进 ingest_job，
        // 这样 AC-ING-01（行数=文件数据行数）与坏行审计在数据库里也能看到。
        $payload['report'] = [
            'rows_total' => (int) $result['total'],
            'rows_ok'    => (int) $result['rows'],
            'errors'     => $result['errors'],
            'encoding'   => $result['encoding'],
            'delimiter'  => $result['delimiter'],
            'ignored'    => $result['ignored'] ?? [],
        ];

        return $payload;
    }

    public static function selfTest(array $config): array
    {
        $log = [];
        if (!extension_loaded('mbstring')) {
            return ['ok' => false, 'message' => '缺少 mbstring 扩展，无法做 GBK 转码', 'log' => $log];
        }
        $log[] = 'mbstring 已加载，可识别 GBK/GB18030 并转 UTF-8。';

        $okCount = 0;
        foreach (['utf-8' => 'UTF-8', 'gbk' => 'GBK'] as $mode => $label) {
            $sample = self::template();
            if ($mode === 'gbk') {
                $sample = mb_convert_encoding($sample, 'GB18030', 'UTF-8');
            }
            try {
                $r = self::parse($sample, ['room_id' => 'selftest-1', 'started_at' => '2026-11-10 20:00:00']);
                $log[] = $label . ' 样例：解析 ' . $r['total'] . ' 行，有效 ' . $r['rows'] . ' 行，无效 ' . count($r['errors'])
                    . ' 行，识别编码 ' . $r['encoding'] . '，分隔符 ' . ($r['delimiter'] === "\t" ? '制表符' : $r['delimiter']);
                if ($r['rows'] === 3) {
                    $okCount++;
                }
            } catch (\Throwable $e) {
                $log[] = $label . ' 样例解析失败：' . $e->getMessage();
            }
        }

        $log[] = '表头别名支持：在线人数 / online_viewers / 在线 / 实时在线；开播时间 / start_time / 开始时间。';
        $log[] = '缺列容错：仅需「分钟或时间」列 + 「直播间ID」，其余列缺失按 0 处理。';

        return [
            'ok'    => $okCount === 2,
            'message' => $okCount === 2
                ? 'CSV 通道可用：UTF-8 与 GBK 样例均解析成功'
                : 'CSV 通道自检未通过：部分样例解析失败',
            'log'   => $log,
        ];
    }

    // ------------------------------------------------------------------ 读取与解码

    private static function readInput(array $config): string
    {
        $content = Support::str($config, 'content');
        $path = Support::str($config, 'path');

        if ($content !== '') {
            if (strlen($content) > self::MAX_BYTES) {
                throw new \RuntimeException('CSV 内容超过 20MB 上限，请拆分后导入');
            }
            return $content;
        }
        if ($path === '') {
            throw new \RuntimeException('CSV 采集缺少输入：请提供文件路径（path）或文件内容（content）');
        }
        // 安全约束：只允许读取 storage 目录内的文件，防止 path 被用来读取 /etc/passwd 等任意文件。
        // 例外：命令行（CLI）下允许系统临时目录，仅用于自动化测试与运维脚本；
        // 该例外不生效于任何 Web 请求，因此不会成为读取任意文件的口子。
        $real = realpath($path);
        $base = realpath(STORAGE_PATH);
        if ($real === false || $base === false) {
            throw new \RuntimeException('CSV 文件不存在或路径无法解析：' . basename($path));
        }
        $allowed = strpos($real, $base . DIRECTORY_SEPARATOR) === 0;
        if (!$allowed && PHP_SAPI === 'cli') {
            $tmp = realpath(sys_get_temp_dir());
            $allowed = $tmp !== false && strpos($real, $tmp . DIRECTORY_SEPARATOR) === 0;
        }
        if (!$allowed) {
            throw new \RuntimeException('CSV 文件必须位于 storage 目录内（当前路径不在允许范围）');
        }
        $path = $real;
        if (!is_file($path)) {
            throw new \RuntimeException('CSV 文件不存在：' . basename($path));
        }
        if (!is_readable($path)) {
            throw new \RuntimeException('CSV 文件不可读（请检查权限）：' . basename($path));
        }
        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_BYTES) {
            throw new \RuntimeException('CSV 文件超过 20MB 上限：' . basename($path));
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            throw new \RuntimeException('CSV 文件读取失败或为空：' . basename($path));
        }
        return $raw;
    }

    /**
     * 解码为 UTF-8。UTF-8 直接返回；非法 UTF-8 按 GB18030（GBK 超集）转码。
     *
     * @return array{0:string,1:string} [utf8 文本, 识别出的编码]
     */
    public static function decode(string $raw, string $preferred = 'auto'): array
    {
        // 去掉 UTF-8 BOM / UTF-16 BOM 误判
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        $preferred = strtolower(trim($preferred));
        if ($preferred === 'utf-8' || $preferred === 'utf8') {
            if (!mb_check_encoding($raw, 'UTF-8')) {
                throw new \RuntimeException('按 UTF-8 读取失败：文件含非法 UTF-8 字节，请改选「自动识别」或「GBK/GB18030」');
            }
            return [$raw, 'utf-8'];
        }
        if ($raw === '') {
            return ['', 'empty'];
        }
        if (mb_check_encoding($raw, 'UTF-8')) {
            return [$raw, 'utf-8'];
        }
        if ($preferred === 'gbk' || $preferred === 'gb18030' || $preferred === 'auto') {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'GB18030');
            if (is_string($converted) && $converted !== '' && mb_check_encoding($converted, 'UTF-8')) {
                return [$converted, 'gb18030'];
            }
        }
        throw new \RuntimeException('无法识别 CSV 编码（既非 UTF-8 也非 GBK/GB18030），请另存为 UTF-8 后重试');
    }

    // ------------------------------------------------------------------ 解析主体

    /**
     * 解析 CSV 文本为归一化载荷片段。
     *
     * @return array{room:array,session:array,metrics:array,rows:int,total:int,errors:array,encoding:string,delimiter:string,source_ref:string,ignored:array}
     */
    public static function parse(string $raw, array $config = []): array
    {
        [$text, $encoding] = self::decode($raw, Support::str($config, 'encoding', 'auto'));
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (trim($text) === '') {
            throw new \RuntimeException('CSV 内容为空');
        }

        $delimiter = self::detectDelimiter($text, Support::str($config, 'delimiter', 'auto'));
        $records = self::records($text, $delimiter);
        if (count($records) < 2) {
            throw new \RuntimeException('CSV 至少需要表头 + 1 行数据，当前只有 ' . count($records) . ' 行');
        }

        $header = array_shift($records);
        $map = self::mapHeader($header['cells']);
        if ($map['fields'] === []) {
            throw new \RuntimeException(
                '未识别到任何可用表头。表头示例：分钟,时间,在线人数,进入人数,商品点击,订单数,成交金额；当前表头：'
                . implode('|', array_slice($header['cells'], 0, 12))
            );
        }
        $hasTime = isset($map['fields']['ts']) || isset($map['fields']['minute_idx']);
        $isMinuteMode = $hasTime;

        $errors = [];
        $metrics = [];
        $sessionValues = [];
        $total = 0;
        $seenIdx = [];
        // 场次级列在每行都会重复，取第一个非空值即可。
        // 注意：除了身份/时间列，官方后台导出的「观看人次 / 访客数 / 人均停留」也是每行重复的
        // 场次级数字（不是逐分钟值），分钟模式下必须一起收，否则 UV=0 会让转化率、点击率全变 0。
        $sessionCols = [
            'started_at', 'ended_at', 'room_id', 'room_name', 'anchor_name', 'title', 'platform', 'category', 'follow_count',
            'viewers_total', 'uv', 'avg_stay_sec', 'click_count', 'gift_value', 'peak_online', 'avg_online',
        ];

        foreach ($records as $rec) {
            $cells = $rec['cells'];
            if (self::isBlankRow($cells)) {
                continue;
            }
            $total++;
            $line = $rec['line'];

            // 场次级列（开播时间/直播间/主播…）在每行都会重复，取第一个非空值即可
            foreach ($sessionCols as $k) {
                if (!isset($map['fields'][$k]) || isset($sessionValues[$k])) {
                    continue;
                }
                $val = trim((string) ($cells[$map['fields'][$k]] ?? ''));
                if ($val !== '') {
                    $sessionValues[$k] = $val;
                }
            }

            try {
                if ($isMinuteMode) {
                    $row = self::minuteRow($cells, $map['fields'], $line);
                    // 只有时间列时 minute_idx 为 null，去重键要退回时间，否则每行都被判成「重复的空序号」
                    $key = $row['minute_idx'] !== null ? 'm' . $row['minute_idx'] : 't' . (string) ($row['ts'] ?? '');
                    if (isset($seenIdx[$key])) {
                        throw new \RuntimeException(
                            $row['minute_idx'] !== null
                                ? '分钟序号重复：' . $row['minute_idx']
                                : '时间重复：' . (string) $row['ts']
                        );
                    }
                    $seenIdx[$key] = true;
                    $metrics[] = $row;
                } else {
                    // 场次汇总模式：一行里放 GMV/订单/UV 等
                    foreach ($map['fields'] as $field => $col) {
                        $val = trim((string) ($cells[$col] ?? ''));
                        if ($val !== '' && !isset($sessionValues[$field])) {
                            $sessionValues[$field] = $val;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = ['line' => $line, 'reason' => $e->getMessage()];
            }
        }

        if ($total === 0) {
            throw new \RuntimeException('CSV 没有数据行（只有表头）');
        }

        $session = self::buildSession($sessionValues, $metrics, $config, $errors);
        $rows = $isMinuteMode ? count($metrics) : ($sessionValues === [] ? 0 : 1);

        if ($rows === 0) {
            throw new \RuntimeException('CSV 没有一行有效数据：' . self::errorBrief($errors));
        }
        $ratio = $rows / $total;
        if ($ratio < self::MIN_VALID_RATIO) {
            throw new \RuntimeException(sprintf(
                'CSV 有效行不足：有效 %d / 共 %d 行（%.1f%%，要求 ≥ %d%%）。前 %d 条错误：%s',
                $rows,
                $total,
                $ratio * 100,
                (int) round(self::MIN_VALID_RATIO * 100),
                min(5, count($errors)),
                self::errorBrief($errors, 5)
            ));
        }

        // 身份类字段以「文件里的列」为准，配置只作兜底（页面上写的是「文件缺列时兜底」）。
        // 否则采集器的 sampleConfig（room-001 之类占位值）会把真实 room_id 覆盖掉。
        $pick = static function (string $fileKey, string $configKey, string $default = '') use ($sessionValues, $config): string {
            $fileVal = trim((string) ($sessionValues[$fileKey] ?? ''));
            if ($fileVal !== '') {
                return $fileVal;
            }
            return Support::str($config, $configKey, $default);
        };

        $room = [
            'platform'     => Support::platform($pick('platform', 'platform', 'douyin')),
            'room_id'      => $pick('room_id', 'room_id'),
            'room_name'    => $pick('room_name', 'room_name'),
            'anchor_name'  => $pick('anchor_name', 'anchor'),
            'category'     => $pick('category', 'category'),
            'follow_count' => Support::int($config, 'follow_count', (int) ($session['_follow_count'] ?? 0)),
        ];
        unset($session['_follow_count']);

        if ($room['room_id'] === '') {
            throw new \RuntimeException('CSV 未提供「直播间ID」列，且配置中也没有填写 room_id；无法确定数据归属直播间');
        }
        if ($session['started_at'] === null || $session['started_at'] === '') {
            throw new \RuntimeException(
                'CSV 未提供「开播时间」列且无法从时间列推导，配置中也没有填写 started_at；'
                . '请在文件中增加列「开播时间」或在采集配置里填写'
            );
        }

        return [
            'room'       => $room,
            'session'    => $session,
            'metrics'    => $metrics,
            'rows'       => $rows,
            'total'      => $total,
            'errors'     => $errors,
            'encoding'   => $encoding,
            'delimiter'  => $delimiter,
            'ignored'    => $map['ignored'],
            'source_ref' => 'csv:' . $encoding . ':' . $total . 'rows:' . substr(md5($text), 0, 12),
        ];
    }

    // ------------------------------------------------------------------ 表头映射

    /**
     * 表头 → 字段映射。
     *
     * @return array{fields:array<string,int>, ignored:array<string>}
     */
    private static function mapHeader(array $cells): array
    {
        $alias = self::aliasTable();
        $fields = [];
        $ignored = [];
        foreach ($cells as $i => $cell) {
            $key = Support::normalizeKey((string) $cell);
            if ($key === '') {
                continue;
            }
            if (in_array($key, self::PII_KEYS, true)) {
                $ignored[] = (string) $cell;          // 个人信息列：不读、不入库
                continue;
            }
            $field = $alias[$key] ?? null;
            if ($field === null) {
                $ignored[] = (string) $cell;
                continue;
            }
            if (!isset($fields[$field])) {
                $fields[$field] = $i;
            }
        }
        return ['fields' => $fields, 'ignored' => $ignored];
    }

    /** 中英文表头别名表（键为 Support::normalizeKey 归一化后的形式） */
    private static function aliasTable(): array
    {
        $groups = [
            'minute_idx' => ['分钟', '分钟序号', '第几分钟', '分钟数', 'minute', 'minutes', 'minuteidx', 'minuteindex', 'min', 'idx'],
            'ts' => ['时间', '时间点', '分钟时间', '采集时间', '时间戳', 'ts', 'time', 'datetime', 'timestamp', '日期时间'],
            'online_viewers' => ['在线', '在线人数', '在线观众', '在线观众数', '当前在线', '实时在线', '在线数', 'online', 'onlineviewers', 'onlinecount', 'viewers', 'currentonline'],
            'entering' => ['进入', '进入人数', '进场', '进场人数', '新进', '新进人数', '进房', '进房人数', 'entering', 'enter', 'newviewers'],
            'leaving' => ['离开', '离开人数', '离场', '离场人数', '退出', '退出人数', '流失', '流失人数', 'leaving', 'leave', 'exit'],
            'product_clicks' => ['商品点击', '商品点击人数', '商品点击数', '点击', '点击人数', '点击量', 'productclicks', 'clicks', 'click'],
            'orders' => ['订单', '订单数', '成交订单', '成交订单数', '成交单量', '下单数', '下单量', 'orders', 'ordercount', 'order'],
            'gmv' => ['成交金额', '销售额', 'gmv', '交易额', '支付金额', '成交额', '金额', 'gmv金额'],
            'comments' => ['评论', '评论数', '弹幕', '弹幕数', '评论人数', 'comments', 'comment'],
            'likes' => ['点赞', '点赞数', '赞', 'likes', 'like'],
            'shares' => ['分享', '分享数', '转发', '转发数', 'shares', 'share'],
            'followers_added' => ['新增关注', '涨粉', '涨粉数', '新增粉丝', '新增关注数', '关注', 'followersadded', 'newfollowers', 'newfans'],
            'started_at' => ['开播时间', '开始时间', '场次开始时间', '直播开始时间', 'startedat', 'starttime', 'sessionstart'],
            'ended_at' => ['结束时间', '下播时间', '场次结束时间', '直播结束时间', 'endedat', 'endtime', 'sessionend'],
            'room_id' => ['直播间id', '直播间编号', '房间号', '房间id', 'roomid', 'liveid', 'room'],
            'room_name' => ['直播间名称', '直播间', '房间名称', '直播名称', 'roomname', 'livename'],
            'anchor_name' => ['主播', '主播昵称', '主播名称', '主播名', 'anchor', 'anchorname', 'host'],
            'platform' => ['平台', 'platform', 'channel'],
            'title' => ['场次标题', '标题', 'title', 'sessiontitle'],
            'viewers_total' => ['观看人次', '累计观看', '累计观看人次', '观看人数', '总观看人数', '观看pv', 'viewerstotal', 'totalviewers', 'pv'],
            'uv' => ['uv', '独立访客', '访客数', '观看uv', '独立用户', 'uniquevisitors'],
            'peak_online' => ['最高在线', '峰值在线', '最高在线人数', '在线峰值', 'peaks', 'peakonline', 'maxonline'],
            'avg_online' => ['平均在线', '平均在线人数', '在线均值', '平均在线数', 'avgonline', 'averageonline'],
            'avg_stay_sec' => ['人均停留', '平均停留', '人均停留时长', '平均停留时长', '人均观看时长', 'avgstay', 'avgstaysec', 'avgduration'],
            'gift_value' => ['礼物价值', '礼物收入', '打赏金额', '音浪', 'giftvalue', 'gift'],
            'click_count' => ['点击总人数', '商品点击总人数', '累计点击人数', 'clickcount'],
            'new_followers' => ['新增粉丝数', '新增关注人数'],
            'category' => ['品类', '类目', '分类', 'category', 'cate'],
            'follow_count' => ['粉丝数', '账号粉丝数', '关注数', 'followerscount', 'fanscount', 'followers'],
        ];
        $out = [];
        foreach ($groups as $field => $list) {
            foreach ($list as $name) {
                $k = Support::normalizeKey($name);
                if ($k !== '' && !isset($out[$k])) {
                    $out[$k] = $field;
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ 行解析

    /** 分钟明细行 → metric_fact 结构 */
    private static function minuteRow(array $cells, array $fields, int $line): array
    {
        $row = [
            'minute_idx'      => null,
            'ts'              => null,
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

        $nonEmpty = 0;
        foreach ($fields as $field => $col) {
            if (!array_key_exists($field, $row)) {
                continue;
            }
            $raw = $cells[$col] ?? '';
            if (trim((string) $raw) === '') {
                continue;
            }
            $nonEmpty++;
            if ($field === 'minute_idx') {
                $p = Support::parseNumber($raw);
                if ($p['kind'] === 'invalid' || $p['value'] === null) {
                    throw new \RuntimeException('分钟序号「' . $raw . '」不是数字');
                }
                $idx = (int) $p['value'];
                if ($idx < 0 || $idx >= 1440) {
                    throw new \RuntimeException('分钟序号超出范围 0~1439：' . $idx);
                }
                $row['minute_idx'] = $idx;
                continue;
            }
            if ($field === 'ts') {
                $ts = Support::parseDateTime($raw);
                if ($ts === null) {
                    throw new \RuntimeException('时间「' . $raw . '」无法解析（支持 2026-11-10 20:00 / 2026/11/10 20:00:00）');
                }
                $row['ts'] = $ts;
                continue;
            }
            $p = Support::parseNumber($raw);
            if ($p['kind'] === 'invalid') {
                throw new \RuntimeException(self::fieldLabel($field) . '「' . $raw . '」不是数字');
            }
            if ($p['value'] === null) {
                continue;
            }
            if ($p['value'] < 0) {
                throw new \RuntimeException(self::fieldLabel($field) . ' 不能为负数：「' . $raw . '」');
            }
            $row[$field] = $field === 'gmv' ? round($p['value'], 2) : (int) round($p['value']);
        }

        if ($nonEmpty === 0) {
            throw new \RuntimeException('该行没有任何指标数据');
        }
        if ($row['minute_idx'] === null && $row['ts'] === null) {
            throw new \RuntimeException('缺少「分钟」或「时间」列的值');
        }
        return $row;
    }

    /** 汇总场次级 session（含从时间列推导 started_at） */
    private static function buildSession(array $values, array $metrics, array $config, array &$errors): array
    {
        $session = Support::payloadSkeleton()['session'];

        $session['title'] = Support::str($config, 'title', (string) ($values['title'] ?? ''));
        $session['source'] = 'csv';

        // 数值型场次字段
        $map = [
            'viewers_total' => 'count', 'uv' => 'count', 'peak_online' => 'count',
            'avg_online' => 'count', 'avg_stay_sec' => 'count', 'new_followers' => 'count',
            'likes' => 'count', 'comments' => 'count', 'shares' => 'count',
            'gift_value' => 'money', 'order_count' => 'count', 'gmv' => 'money',
            'click_count' => 'count',
        ];
        $session['_follow_count'] = 0;
        foreach ($map as $field => $kind) {
            if (!array_key_exists($field, $values) || trim((string) $values[$field]) === '') {
                continue;
            }
            $raw = $values[$field];
            $p = Support::parseNumber($raw);
            if ($p['kind'] === 'invalid') {
                $errors[] = ['line' => 1, 'reason' => self::fieldLabel($field) . '「' . $raw . '」不是数字（已忽略）'];
                continue;
            }
            if ($p['value'] === null) {
                continue;
            }
            $v = max(0.0, $p['value']);
            // 分钟明细模式下 online_viewers 是逐分钟值，不能当场次字段
            if ($field === 'online_viewers' && $metrics !== []) {
                continue;
            }
            $session[$field] = $kind === 'money' ? round($v, 2) : (int) round($v);
        }

        if (isset($values['follow_count']) && trim((string) $values['follow_count']) !== '') {
            $p = Support::parseNumber($values['follow_count']);
            if ($p['value'] !== null) {
                $session['_follow_count'] = (int) round(max(0.0, $p['value']));
            }
        }

        // 时间：列 → 配置 → 由时间列 + 分钟序号反推
        $started = Support::parseDateTime($values['started_at'] ?? null);
        if ($started === null) {
            $started = Support::parseDateTime(Support::str($config, 'started_at') ?: null);
        }
        if ($started === null && $metrics !== []) {
            $first = null;
            foreach ($metrics as $m) {
                if ($m['ts'] === null) {
                    continue;
                }
                if ($first === null || strtotime($m['ts']) < strtotime($first['ts'])) {
                    $first = $m;
                }
            }
            if ($first !== null) {
                $started = Support::addMinutes($first['ts'], -(int) ($first['minute_idx'] ?? 0));
            }
        }
        $session['started_at'] = $started ?? '';

        $ended = Support::parseDateTime($values['ended_at'] ?? null);
        if ($ended === null && $metrics !== []) {
            $last = null;
            $lastIdx = -1;
            foreach ($metrics as $m) {
                $idx = (int) ($m['minute_idx'] ?? 0);
                if ($m['ts'] !== null && $idx >= $lastIdx) {
                    $lastIdx = $idx;
                    $last = $m['ts'];
                }
            }
            if ($last !== null) {
                $ended = Support::addMinutes($last, 1);
            }
        }
        $session['ended_at'] = $ended;

        // 场次汇总模式：单行 CSV 里出现「在线人数」但没有「平均在线」时，按平均在线处理
        if ($metrics === [] && !isset($values['avg_online']) && isset($values['online_viewers'])) {
            $p = Support::parseNumber($values['online_viewers']);
            if ($p['value'] !== null) {
                $session['avg_online'] = (int) round($p['value']);
            }
        }

        $session['source_ref'] = 'csv';
        return $session;
    }

    // ------------------------------------------------------------------ 底层工具

    /** 分隔符识别：看表头行三种候选谁出现最多 */
    private static function detectDelimiter(string $text, string $preferred): string
    {
        if ($preferred !== '' && $preferred !== 'auto') {
            return $preferred === '\\t' ? "\t" : $preferred;
        }
        $head = strtok($text, "\n");
        if ($head === false) {
            return ',';
        }
        $best = ',';
        $bestN = 0;
        foreach ([',', "\t", ';', '|'] as $d) {
            $n = substr_count($head, $d);
            if ($n > $bestN) {
                $bestN = $n;
                $best = $d;
            }
        }
        return $best;
    }

    /**
     * 逐字符扫描 CSV（支持引号包裹、引号内换行、"" 转义），返回带行号的记录。
     *
     * @return array<int,array{line:int,cells:array<int,string>}>
     */
    private static function records(string $text, string $delimiter): array
    {
        $records = [];
        $cells = [];
        $buf = '';
        $inQuotes = false;
        $line = 1;
        $rowLine = 1;
        $len = strlen($text);
        $d = $delimiter;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuotes) {
                if ($ch === '"') {
                    if ($i + 1 < $len && $text[$i + 1] === '"') {
                        $buf .= '"';
                        $i++;
                        continue;
                    }
                    $inQuotes = false;
                    continue;
                }
                if ($ch === "\n") {
                    $line++;
                }
                $buf .= $ch;
                continue;
            }
            if ($ch === '"' && trim($buf) === '') {
                $buf = '';
                $inQuotes = true;
                continue;
            }
            if ($ch === $d) {
                $cells[] = $buf;
                $buf = '';
                continue;
            }
            if ($ch === "\n") {
                $cells[] = $buf;
                $records[] = ['line' => $rowLine, 'cells' => $cells];
                $cells = [];
                $buf = '';
                $line++;
                $rowLine = $line;
                continue;
            }
            $buf .= $ch;
        }
        if ($buf !== '' || $cells !== []) {
            $cells[] = $buf;
            $records[] = ['line' => $rowLine, 'cells' => $cells];
        }
        return $records;
    }

    private static function isBlankRow(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }
        return true;
    }

    private static function fieldLabel(string $field): string
    {
        $labels = [
            'online_viewers' => '在线人数', 'entering' => '进入人数', 'leaving' => '离开人数',
            'product_clicks' => '商品点击', 'orders' => '订单数', 'gmv' => '成交金额',
            'comments' => '评论数', 'likes' => '点赞数', 'shares' => '分享数',
            'followers_added' => '新增关注', 'minute_idx' => '分钟', 'ts' => '时间',
            'viewers_total' => '观看人次', 'uv' => 'UV', 'peak_online' => '最高在线',
            'avg_online' => '平均在线', 'avg_stay_sec' => '人均停留', 'gift_value' => '礼物价值',
            'order_count' => '订单数', 'click_count' => '点击人数', 'follow_count' => '粉丝数',
        ];
        return $labels[$field] ?? $field;
    }

    private static function errorBrief(array $errors, int $limit = 5): string
    {
        if ($errors === []) {
            return '（无具体错误信息）';
        }
        $parts = [];
        foreach (array_slice($errors, 0, $limit) as $e) {
            $parts[] = '第 ' . $e['line'] . ' 行 ' . $e['reason'];
        }
        if (count($errors) > $limit) {
            $parts[] = '…另有 ' . (count($errors) - $limit) . ' 条错误';
        }
        return implode('；', $parts);
    }

    private static function text(string $s, int $max): string
    {
        $s = trim($s);
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }
}

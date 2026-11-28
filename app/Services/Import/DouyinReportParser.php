<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Collector\XlsxReader;
use RuntimeException;

/**
 * 抖音（抖店）后台「直播间详情页 → 整场数据下载」XLSX 报表解析器。
 *
 * 报表结构（实测 2026-11，6 个工作表）：
 *   基本信息            达人昵称 / 直播时间 / 直播时长 / 达人号 …
 *   整体看板            观看人数 / 平均在线 / 最高在线 / 商品点击人数 / 人均观看时长 / 新增粉丝 …
 *   流量分析-流量转化    两列 key-value：曝光人数 / 进入人数 / 商品曝光 / 商品点击 / 成交人数 …
 *   流量分析-渠道分析    表格：渠道名称 / 观看次数 / 观看人数 / 用户支付金额 / 成交订单数 / 千川消耗 …
 *   流量分析-短视频引流  可为空（只有一句提示）
 *   商品分析-商品明细    每 3 行重复一次表头（商品名 / 金额 / 成交件数 / 点击 / 退款 …）
 *
 * 重要：该报表**只有场次级汇总**，没有分钟级明细。因此这里产出的载荷不带 metrics，
 * 入库后只能做场次级分析（在线曲线/异常/峰谷/时段分层会是空态），页面与 AI 结论会明确提示。
 */
final class DouyinReportParser
{
    /** 报表特征工作表（命中任意两个即认为是抖音整场数据报表） */
    private const FINGERPRINTS = ['整体看板', '基本信息', '流量分析-流量转化', '流量分析-渠道分析', '商品分析-商品明细'];

    public static function supports(string $path): bool
    {
        if (!XlsxReader::looksLikeXlsx($path)) {
            return false;
        }
        try {
            $reader = new XlsxReader($path);
        } catch (\Throwable) {
            return false;
        }
        try {
            $hit = 0;
            foreach (self::FINGERPRINTS as $name) {
                if ($reader->findName($name) !== null) {
                    $hit++;
                }
            }

            return $hit >= 2;
        } finally {
            $reader->close();
        }
    }

    /**
     * @param array{room_id?:string,room_name?:string,anchor_name?:string,title?:string,platform?:string,category?:string} $opts
     *
     * @return array{payload:array,warnings:array<int,string>,sheet_used:array<int,string>,summary:array<string,mixed>}
     */
    public static function parse(string $path, array $opts = []): array
    {
        $reader = new XlsxReader($path);
        $warnings = [];
        $used = [];

        try {
            $basic = self::keyValueRow($reader, '基本信息', $used);
            $board = self::keyValueRow($reader, '整体看板', $used);
            $flow = self::keyValuePairs($reader, '流量分析-流量转化', $used);
            $channel = self::channelTotal($reader, $used);
        } finally {
            $reader->close();
        }

        $roomId = trim((string) ($opts['room_id'] ?? ''));
        if ($roomId === '') {
            throw new RuntimeException(
                '报表里没有直播间 ID：请在表单里填写抖音直播间 ID（抖店罗盘链接里的 live_room_id，'
                . '或直播间后台「直播间 ID」），系统用它把场次挂到对应直播间。'
            );
        }

        $anchor = self::pick($basic, ['达人昵称', '主播昵称', '主播']);
        $liveTime = self::pick($basic, ['直播时间', '开播时间']);
        $liveDuration = self::pick($basic, ['直播时长']);
        [$startedAt, $endedAt] = self::splitRange($liveTime);
        if ($startedAt === '') {
            throw new RuntimeException(
                '无法从「基本信息」里解析直播时间（读到：' . ($liveTime === '' ? '(空)' : $liveTime) . '）。'
                . '请在表单里手动填写开播时间后再上传。'
            );
        }
        $durationSec = self::durationSeconds($liveDuration);
        if ($durationSec === 0 && $endedAt !== '') {
            $durationSec = max(0, strtotime($endedAt) - strtotime($startedAt));
        }

        $viewers = self::num(self::pick($board, ['直播间观看人数', '观看人数']));
        $uv = self::num(self::pick($flow, ['直播间进入人数', '进入人数']));
        if ($uv === null) {
            $uv = $viewers;
        }
        $orders = self::num(self::pick($channel, ['成交订单数', '成交订单', '支付订单数']));
        $gmv = self::num(self::pick($channel, ['用户支付金额', '直播间用户支付金额', '成交金额']));
        if ($gmv === null) {
            $gmv = self::num(self::pick($basic, ['直播间用户支付金额']));
        }
        $clicks = self::num(self::pick($board, ['商品点击人数', '商品点击人数(人数)']));
        if ($clicks === null) {
            $clicks = self::num(self::pick($flow, ['商品点击人数']));
        }
        $avgOnline = self::num(self::pick($board, ['平均在线人数']));
        $peakOnline = self::num(self::pick($board, ['最高在线人数', '峰值在线人数']));
        $stay = self::durationSeconds((string) self::pick($board, ['人均观看时长']));
        if ($stay === 0) {
            $stay = self::durationSeconds((string) self::pick($channel, ['人均观看时长']));
        }
        $followers = self::num(self::pick($board, ['新增粉丝数']));
        $deals = self::num(self::pick($flow, ['成交人数']));

        $roomName = trim((string) ($opts['room_name'] ?? ''));
        if ($roomName === '') {
            $roomName = $anchor !== '' ? $anchor : '抖音直播间 ' . $roomId;
        }
        $title = trim((string) ($opts['title'] ?? ''));
        if ($title === '') {
            $title = ($anchor !== '' ? $anchor : '抖音直播') . ' ' . substr($startedAt, 0, 10) . ' 场次';
        }

        $payload = [
            'room' => [
                'platform'    => (string) ($opts['platform'] ?? 'douyin'),
                'room_id'     => $roomId,
                'room_name'   => $roomName,
                'anchor_name' => trim((string) ($opts['anchor_name'] ?? '')) !== '' ? (string) $opts['anchor_name'] : $anchor,
                'category'    => (string) ($opts['category'] ?? ''),
            ],
            'session' => [
                'title'         => $title,
                'started_at'    => $startedAt,
                'ended_at'      => $endedAt,
                'viewers_total' => $viewers ?? $uv ?? 0,
                'uv'            => $uv ?? 0,
                'peak_online'   => $peakOnline ?? 0,
                'avg_online'    => $avgOnline ?? 0,
                'avg_stay_sec'  => $stay,
                'new_followers' => $followers ?? 0,
                'likes'         => 0,
                'comments'      => 0,
                'shares'        => 0,
                'gift_value'    => 0,
                'order_count'   => (int) round($orders ?? 0),
                'gmv'           => $gmv ?? 0,
                'click_count'   => (int) round($clicks ?? 0),
                'duration_sec'  => $durationSec,
            ],
            'metrics' => [],
            'report'  => [
                'source_file' => basename($path),
                'sheets'      => $used,
                'note'        => '抖音后台整场数据报表（场次级汇总，无分钟明细）',
            ],
        ];

        $warnings[] = '这份报表是「场次级汇总」，没有分钟级明细：在线曲线、异常点、峰谷、时段分层不会有数据；'
            . '复盘结论以场次 KPI 与 AI 文字分析为主。想要分钟曲线，请在罗盘「直播中/实时」页导出分钟明细，或使用「粘贴表格」通道导入分钟表。';
        if (($orders ?? 0) <= 0) {
            $dealsText = $deals === null ? '' : ('（报表成交人数：' . self::fmtNum($deals) . '）');
            $warnings[] = '该场成交订单数为 0' . $dealsText . '：转化率与 GMV 相关指标按 0 记录，这不是解析失败。';
        }
        if ($uv === null || $uv <= 0) {
            $warnings[] = '报表里没有读到「进入人数/观看人数」：UV 记 0，转化率与点击率将按 0 处理。';
        }
        $warnings[] = '报表未提供评论/点赞/分享的「次数」（只有人数与互动率），互动相关指标按 0 记录。';

        return [
            'payload'    => $payload,
            'warnings'   => $warnings,
            'sheet_used' => $used,
            'summary'    => [
                'started_at'    => $startedAt,
                'ended_at'      => $endedAt,
                'duration_sec'  => $durationSec,
                'viewers_total' => $viewers,
                'uv'            => $uv,
                'peak_online'   => $peakOnline,
                'avg_online'    => $avgOnline,
                'avg_stay_sec'  => $stay,
                'order_count'   => $orders,
                'gmv'           => $gmv,
                'click_count'   => $clicks,
            ],
        ];
    }

    // ------------------------------------------------------------------ 工作表读取

    /** 表头在第 1 行、数据在第 2 行 → [表头 => 值] */
    private static function keyValueRow(XlsxReader $reader, string $name, array &$used): array
    {
        $sheet = $reader->findName($name);
        if ($sheet === null) {
            return [];
        }
        $rows = $reader->rows($sheet, 8);
        if (count($rows) < 2) {
            return [];
        }
        $used[] = $sheet;
        $out = [];
        $headers = $rows[0];
        $values = $rows[1];
        foreach ($headers as $i => $header) {
            $key = self::cleanKey((string) $header);
            if ($key === '') {
                continue;
            }
            $out[$key] = trim((string) ($values[$i] ?? ''));
        }

        return $out;
    }

    /** 两列 key-value 工作表（如「流量分析-流量转化」） */
    private static function keyValuePairs(XlsxReader $reader, string $name, array &$used): array
    {
        $sheet = $reader->findName($name);
        if ($sheet === null) {
            return [];
        }
        $rows = $reader->rows($sheet, 200);
        $used[] = $sheet;
        $out = [];
        foreach ($rows as $row) {
            $key = self::cleanKey((string) ($row[0] ?? ''));
            if ($key === '') {
                continue;
            }
            $out[$key] = trim((string) ($row[1] ?? ''));
        }

        return $out;
    }

    /** 渠道分析表里「整体」那一行 → [表头 => 值] */
    private static function channelTotal(XlsxReader $reader, array &$used): array
    {
        $sheet = $reader->findName('流量分析-渠道分析', '渠道分析');
        if ($sheet === null) {
            return [];
        }
        $rows = $reader->rows($sheet, 500);
        if ($rows === []) {
            return [];
        }
        $used[] = $sheet;
        $headers = $rows[0];
        foreach (array_slice($rows, 1) as $row) {
            $label = self::cleanKey((string) ($row[0] ?? ''));
            if ($label !== '整体' && $label !== '全部' && $label !== '合计') {
                continue;
            }
            $out = [];
            foreach ($headers as $i => $header) {
                $key = self::cleanKey((string) $header);
                if ($key === '') {
                    continue;
                }
                $out[$key] = trim((string) ($row[$i] ?? ''));
            }

            return $out;
        }

        return [];
    }

    // ------------------------------------------------------------------ 值解析

    private static function pick(array $map, array $keys): string
    {
        foreach ($keys as $key) {
            $k = self::cleanKey($key);
            if (!array_key_exists($k, $map)) {
                continue;
            }
            $value = trim((string) $map[$k]);
            if ($value !== '' && $value !== '-' && $value !== '--' && $value !== '—') {
                return $value;
            }
        }

        return '';
    }

    private static function num(string $value): ?float
    {
        $value = trim($value);
        if ($value === '' || $value === '-' || $value === '--' || $value === '—' || $value === '–') {
            return null;
        }
        $clean = str_replace(['¥', '￥', '$', ',', '，', ' ', "\u{a0}"], '', $value);
        $mult = 1.0;
        if (preg_match('/^(.*?)(万|亿)$/u', $clean, $m) === 1) {
            $clean = $m[1];
            $mult = $m[2] === '亿' ? 100000000.0 : 10000.0;
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $clean) !== 1) {
            return null;
        }

        return (float) $clean * $mult;
    }

    /** '44分41秒' / '1分48秒' / '1分钟48秒' / '2小时3分' / '00:01:48' → 秒 */
    private static function durationSeconds(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-' || $value === '--' || $value === '—') {
            return 0;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $m) === 1) {
            $a = (int) $m[1];
            $b = (int) $m[2];
            $c = isset($m[3]) ? (int) $m[3] : null;

            return $c === null ? $a * 60 + $b : $a * 3600 + $b * 60 + $c;
        }
        $h = preg_match('/(\d+)\s*(?:小时|时|h)/u', $value, $m) === 1 ? (int) $m[1] : 0;
        $min = preg_match('/(\d+)\s*(?:分钟|分|m|min)/u', $value, $m) === 1 ? (int) $m[1] : 0;
        $sec = preg_match('/(\d+)\s*(?:秒|s)/u', $value, $m) === 1 ? (int) $m[1] : 0;
        if ($h === 0 && $min === 0 && $sec === 0) {
            return 0;
        }

        return $h * 3600 + $min * 60 + $sec;
    }

    /** '2026/11/15 15:21:43-2026/11/15 16:05:43' → ['2026-11-15 15:21:43','2026-11-15 16:05:43'] */
    private static function splitRange(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return ['', ''];
        }
        $pattern = '/(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?/u';
        $found = [];
        if (preg_match_all($pattern, $value, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $found[] = sprintf(
                    '%04d-%02d-%02d %02d:%02d:%02d',
                    (int) $hit[1],
                    (int) $hit[2],
                    (int) $hit[3],
                    (int) $hit[4],
                    (int) $hit[5],
                    (int) ($hit[6] ?? 0)
                );
            }
        }
        if ($found === []) {
            // 仅日期：2026/11/15（无时间）
            if (preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/', $value, $m) === 1) {
                return [sprintf('%04d-%02d-%02d 00:00:00', (int) $m[1], (int) $m[2], (int) $m[3]), ''];
            }

            return ['', ''];
        }

        return [$found[0], $found[1] ?? ''];
    }

    private static function cleanKey(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        $key = (string) preg_replace('/\s+/u', '', $key);

        return $key;
    }

    private static function fmtNum(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}

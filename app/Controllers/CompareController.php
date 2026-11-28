<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;

/**
 * 多场对比：把 2–20 场直播的核心指标并排比较，并对差异标注相对最优/最差。
 *
 * 口径说明（与指标字典一致）：
 * - 场次指标取自 live_session 聚合列（平台回传或导入时归集）；
 * - 分钟级指标取自 metric_fact（AVG(online_viewers) / SUM(gmv) / SUM(comments+likes+shares)），
 *   用于校验场次聚合值是否与分钟明细自洽；
 * - 互动率 =（评论 + 点赞 + 分享）/ UV；
 * - 所有查询均过滤 live_session.deleted_at IS NULL（软删场次不参与对比与导出）。
 */
final class CompareController
{
    private const MIN_IDS = 2;
    private const MAX_IDS = 20;

    /** GET /compare?ids[]=1&ids[]=2 或 /compare?ids=1,2 */
    public function index(array $params): void
    {
        Auth::requireLogin();

        $ids = self::parseIds(Request::query('ids', []));
        $sessions = self::loadSessions($ids);
        $facts = self::loadFactAgg($ids);
        $count = count($sessions);

        View::render('compare/index', [
            'title' => '多场对比',
            'crumb' => '场次 / 多场对比',
            'sessions' => $sessions,
            'ids' => $ids,
            'count' => $count,
            'allSessions' => self::recentSessions(),
            'facts' => $facts,
            'rows' => $count >= self::MIN_IDS ? self::buildRows($sessions, $facts) : [],
        ]);
    }

    /** GET /compare/export?ids=... —— UTF-8 BOM CSV，一行一场 */
    public function exportCsv(array $params): void
    {
        Auth::requirePerm('export');

        $ids = self::parseIds(Request::query('ids', []));
        $sessions = self::loadSessions($ids);
        if (count($sessions) < self::MIN_IDS) {
            Session::flash('warn', '至少选择 2 场（最多 ' . self::MAX_IDS . ' 场）才能导出对比表');
            Response::redirect('/compare' . ($ids ? '?ids=' . rawurlencode(implode(',', $ids)) : ''));
            return;
        }

        $lines = [];
        $lines[] = "\xEF\xBB\xBF" . implode(',', [
            '场次ID', '平台', '直播间', '开播时间', '时长分钟', '峰值在线', '平均在线', 'UV',
            'GMV', '订单', '转化率', '点击率', '互动率', '人均停留秒', '质量分', '数据等级',
        ]);
        foreach ($sessions as $s) {
            $uv = max(1, (int) $s['uv']);
            $engage = (int) $s['comments'] + (int) $s['likes'] + (int) $s['shares'];
            $lines[] = self::csvRow([
                (string) (int) $s['id'],
                platform_label((string) $s['platform']),
                (string) $s['room_name'],
                fmt_dt((string) $s['started_at'], 'Y-m-d H:i'),
                (string) (int) round(((int) $s['duration_sec']) / 60),
                (string) (int) $s['peak_online'],
                (string) (int) $s['avg_online'],
                (string) (int) $s['uv'],
                number_format((float) $s['gmv'], 2, '.', ''),
                (string) (int) $s['order_count'],
                number_format((float) $s['conversion_rate'] * 100, 2, '.', '') . '%',
                number_format((float) $s['click_rate'] * 100, 2, '.', '') . '%',
                number_format($engage / $uv * 100, 2, '.', '') . '%',
                (string) (int) $s['avg_stay_sec'],
                number_format((float) $s['quality_score'], 1, '.', ''),
                (string) ($s['data_grade'] !== '' ? $s['data_grade'] : 'B'),
            ]);
        }

        $name = sprintf('compare-%ds-%s.csv', count($sessions), date('Ymd-His'));
        $path = self::writeFile($name, implode("\r\n", $lines) . "\r\n");
        $name = basename($path);
        $fileId = Db::insert('report_file', [
            'session_id' => 0,
            'kind' => 'compare',
            'filename' => $name,
            'path' => $path,
            'size_bytes' => (int) filesize($path),
            'user_id' => Auth::id(),
        ]);
        Audit::log('compare.export', 'live_session', implode(',', $ids), [
            'file' => $name,
            'count' => count($sessions),
            'report_file' => $fileId,
        ]);

        Response::download($path, $name, 'text/csv; charset=utf-8');
    }

    // ---------------------------------------------------------------- 数据读取

    /** 归一化 ids：兼容 ids[]=1&ids[]=2 与 ids=1,2，去重、升序、截断到 20 个 */
    private static function parseIds($raw): array
    {
        $parts = [];
        if (is_array($raw)) {
            foreach ($raw as $v) {
                if (!is_array($v) && is_scalar($v)) {
                    $parts[] = (string) $v;
                }
            }
        } elseif (is_scalar($raw)) {
            $parts = explode(',', (string) $raw);
        }
        $map = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '' || !preg_match('/^\d{1,10}$/', $p)) {
                continue;
            }
            $n = (int) $p;
            if ($n > 0) {
                $map[$n] = true;
            }
        }
        $ids = array_keys($map);
        sort($ids);
        return array_slice($ids, 0, self::MAX_IDS);
    }

    /** 按 ids 顺序返回可对比场次（含直播间信息与异常计数） */
    private static function loadSessions(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT s.id, s.title, s.session_no, s.started_at, s.ended_at, s.duration_sec, s.viewers_total,
                    s.uv, s.peak_online, s.avg_online, s.avg_stay_sec, s.new_followers, s.likes, s.comments,
                    s.shares, s.order_count, s.gmv, s.click_count, s.conversion_rate, s.click_rate,
                    s.quality_score, s.source, s.data_grade,
                    COALESCE(r.platform, 'other') AS platform,
                    COALESCE(r.room_name, '') AS room_name,
                    COALESCE(r.anchor_name, '') AS anchor_name,
                    COALESCE(r.category, '') AS category,
                    (SELECT COUNT(*) FROM anomaly_event a WHERE a.session_id = s.id) AS anomaly_count
             FROM live_session s
             LEFT JOIN live_room r ON r.id = s.room_id
             WHERE s.id IN ({$ph}) AND s.deleted_at IS NULL",
            $ids
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['id']] = $r;
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($map[$id])) {
                $out[$id] = $map[$id];
            }
        }
        return $out;
    }

    /** 一条聚合查询取各场分钟级汇总 */
    private static function loadFactAgg(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT session_id, COUNT(*) AS fact_rows,
                    AVG(online_viewers) AS avg_online_fact,
                    SUM(gmv) AS gmv_fact,
                    SUM(comments + likes + shares) AS engage_fact,
                    SUM(orders) AS orders_fact
             FROM metric_fact
             WHERE session_id IN ({$ph})
             GROUP BY session_id",
            $ids
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['session_id']] = [
                'rows' => (int) $r['fact_rows'],
                'avg_online' => (float) $r['avg_online_fact'],
                'gmv' => (float) $r['gmv_fact'],
                'engage' => (int) round((float) $r['engage_fact']),
                'orders' => (int) round((float) $r['orders_fact']),
            ];
        }
        return $out;
    }

    /** 最近 60 场，供「重新选择」使用 */
    private static function recentSessions(): array
    {
        return Db::all(
            "SELECT s.id, s.title, s.started_at, s.gmv, s.peak_online, s.data_grade,
                    COALESCE(r.platform, 'other') AS platform,
                    COALESCE(r.room_name, '') AS room_name
             FROM live_session s
             LEFT JOIN live_room r ON r.id = s.room_id
             WHERE s.deleted_at IS NULL
             ORDER BY s.started_at DESC
             LIMIT 60"
        );
    }

    // ---------------------------------------------------------------- 对比表数据

    /**
     * 行=指标，列=场次。每条指标带 best/worst 值，视图据此打 .badge.good/.badge.bad。
     */
    private static function buildRows(array $sessions, array $facts): array
    {
        $rows = [];
        $add = static function (string $label, string $fmt, ?bool $higher, array $values, string $hint = '') use (&$rows): void {
            $nums = [];
            foreach ($values as $v) {
                if (is_int($v) || is_float($v)) {
                    $nums[] = (float) $v;
                }
            }
            $best = null;
            $worst = null;
            if ($higher !== null && count($nums) >= 2) {
                $max = max($nums);
                $min = min($nums);
                if (round($max, 4) !== round($min, 4)) {
                    $best = $higher ? $max : $min;
                    $worst = $higher ? $min : $max;
                }
            }
            $rows[] = [
                'label' => $label,
                'fmt' => $fmt,
                'higher' => $higher,
                'values' => $values,
                'best' => $best,
                'worst' => $worst,
                'hint' => $hint,
            ];
        };

        $vals = static function (callable $fn) use ($sessions): array {
            $out = [];
            foreach ($sessions as $id => $s) {
                $out[(int) $id] = $fn($s);
            }
            return $out;
        };
        $factVals = static function (callable $fn) use ($sessions, $facts): array {
            $out = [];
            foreach ($sessions as $id => $s) {
                $f = $facts[(int) $id] ?? ['rows' => 0, 'avg_online' => 0.0, 'gmv' => 0.0, 'engage' => 0, 'orders' => 0];
                $out[(int) $id] = $fn($f);
            }
            return $out;
        };

        $add('开播时间', 'dt', null, $vals(static fn($s) => (string) $s['started_at']), '场次开始时间');
        $add('时长', 'dur', null, $vals(static fn($s) => (int) $s['duration_sec']), '开场至结束的分钟数');
        $add('峰值在线', 'int', true, $vals(static fn($s) => (int) $s['peak_online']), '整场同时在线人数最高点');
        $add('平均在线', 'int', true, $vals(static fn($s) => (int) $s['avg_online']), '场次聚合平均在线');
        $add('UV', 'short', true, $vals(static fn($s) => (int) $s['uv']), '去重访客数');
        $add('观看人次', 'short', true, $vals(static fn($s) => (int) $s['viewers_total']), '累计观看人次（含重复进入）');
        $add('GMV', 'money', true, $vals(static fn($s) => (float) $s['gmv']), '成交金额（含退款的按下单口径）');
        $add('订单数', 'int', true, $vals(static fn($s) => (int) $s['order_count']), '成交订单笔数');
        $add('转化率', 'pct', true, $vals(static fn($s) => (float) $s['conversion_rate']), '订单数 / UV');
        $add('点击率', 'pct', true, $vals(static fn($s) => (float) $s['click_rate']), '商品点击 / 曝光');
        $add('互动率', 'pct', true, $vals(static function ($s) {
            $uv = max(1, (int) $s['uv']);
            return ((int) $s['comments'] + (int) $s['likes'] + (int) $s['shares']) / $uv;
        }), '（评论 + 点赞 + 分享）/ UV');
        $add('人均停留', 'dur', true, $vals(static fn($s) => (int) $s['avg_stay_sec']), '场次聚合人均停留秒');
        $add('人均 GMV', 'money', true, $vals(static function ($s) {
            return (float) $s['gmv'] / max(1, (int) $s['uv']);
        }), 'GMV / UV，衡量单客产出');
        $add('质量分', 'score', true, $vals(static fn($s) => (float) $s['quality_score']), '清洗质量综合分 0–100');
        $add('异常事件', 'int', false, $vals(static fn($s) => (int) $s['anomaly_count']), 'z 分数越界点，越少越稳');
        $add('数据等级', 'text', null, $vals(static fn($s) => (string) ($s['data_grade'] !== '' ? $s['data_grade'] : 'B')), 'A 实时 / B 离线 / C 手工');
        $add('数据来源', 'text', null, $vals(static fn($s) => source_label((string) $s['source'])), '导入或采集通道');

        $add('分钟数据行数', 'int', null, $factVals(static fn($f) => (int) $f['rows']), 'metric_fact 明细条数，0 表示缺分钟数据');
        $add('分钟级平均在线', 'num1', true, $factVals(static fn($f) => (float) $f['avg_online']), 'metric_fact AVG(online_viewers)');
        $add('分钟级 GMV 合计', 'money', true, $factVals(static fn($f) => (float) $f['gmv']), 'metric_fact SUM(gmv)');
        $add('分钟级互动合计', 'int', true, $factVals(static fn($f) => (int) $f['engage']), 'metric_fact SUM(comments+likes+shares)');

        return $rows;
    }

    // ---------------------------------------------------------------- 内部工具

    private static function writeFile(string $name, string $content): string
    {
        $dir = STORAGE_PATH . '/exports';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建导出目录');
        }
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            // 同一秒内重复导出时避免覆盖前一次文件
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $base = $ext === '' ? $name : substr($name, 0, -1 * (strlen($ext) + 1));
            $suffix = $ext === '' ? '' : '.' . $ext;
            for ($i = 2; $i <= 99; $i++) {
                $candidate = $dir . '/' . $base . '-' . $i . $suffix;
                if (!is_file($candidate)) {
                    $path = $candidate;
                    break;
                }
            }
        }
        if (file_put_contents($path, $content) === false) {
            throw new \RuntimeException('写入导出文件失败');
        }
        return $path;
    }

    private static function csvRow(array $cells): string
    {
        return implode(',', array_map(static function ($c) {
            $c = (string) $c;
            if ($c === '') {
                return '';
            }
            return preg_match('/[",\r\n]/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c;
        }, $cells));
    }
}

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
 * 报告导出：单场明细 CSV、单场可打印 HTML、周期聚合 HTML
 * 所有导出文件落 storage/exports 并登记 report_file，便于追溯与二次下载。
 * 所有查询均参数绑定，并过滤 live_session.deleted_at IS NULL。
 */
final class ReportController
{
    /** 周期报告最大跨度（天） */
    private const MAX_SPAN_DAYS = 92;
    /** 周期报告明细表最多列出的场次数 */
    private const PERIOD_SESSION_LIMIT = 200;
    /** 单场报告异常清单上限 */
    private const SESSION_ANOMALY_LIMIT = 30;

    public function index(array $params): void
    {
        Auth::requirePerm('export');

        $sessions = Db::all(
            "SELECT s.id, s.title, s.started_at, s.gmv, s.peak_online, s.conversion_rate, s.quality_score,
                    s.data_grade, s.source,
                    COALESCE(r.platform, 'other') AS platform, COALESCE(r.room_name, '') AS room_name
             FROM live_session s LEFT JOIN live_room r ON r.id = s.room_id
             WHERE s.deleted_at IS NULL
             ORDER BY s.started_at DESC LIMIT 40"
        );
        $files = Db::all(
            "SELECT f.*, u.display_name, s.started_at, COALESCE(r.room_name, '') AS room_name
             FROM report_file f
             LEFT JOIN app_user u ON u.id = f.user_id
             LEFT JOIN live_session s ON s.id = f.session_id
             LEFT JOIN live_room r ON r.id = s.room_id
             ORDER BY f.id DESC LIMIT 20"
        );
        $rooms = Db::all(
            "SELECT r.id, r.platform, r.room_name, r.anchor_name,
                    (SELECT COUNT(*) FROM live_session s WHERE s.room_id = r.id AND s.deleted_at IS NULL) AS session_count
             FROM live_room r ORDER BY r.id DESC LIMIT 50"
        );

        View::render('reports/index', [
            'title' => '报告导出',
            'crumb' => '报告 / 导出',
            'sessions' => $sessions,
            'files' => $files,
            'rooms' => $rooms,
            'today' => date('Y-m-d'),
            'defaultFrom' => date('Y-m-d', strtotime('-6 day')),
            'defaultTo' => date('Y-m-d'),
            'maxSpan' => self::MAX_SPAN_DAYS,
        ]);
    }

    /** GET /reports/export/{id} —— 场次明细 CSV */
    public function exportCsv(array $params): void
    {
        Auth::requirePerm('export');
        $id = (int) ($params['id'] ?? 0);
        $session = $this->loadSession($id);
        if (!$session) {
            abort(404, '场次不存在');
            return;
        }
        $csv = $this->buildSessionCsv($session);
        $name = sprintf('session-%d-%s.csv', $id, date('Ymd-His'));
        $path = $this->writeFile($name, $csv);
        $name = basename($path); // 同秒重复导出时文件名会追加 -2/-3，登记以实际文件为准
        $fileId = (int) Db::insert('report_file', [
            'session_id' => $id,
            'kind' => 'csv',
            'filename' => $name,
            'path' => $path,
            'size_bytes' => (int) filesize($path),
            'user_id' => Auth::id(),
        ]);
        Audit::log('report.export', 'live_session', (string) $id, ['file' => $name, 'report_file' => $fileId]);
        Response::download($path, $name, 'text/csv; charset=utf-8');
    }

    /** POST /reports/generate —— 生成单场可打印复盘报告（HTML） */
    public function generate(array $params): void
    {
        Auth::requirePerm('export');
        $id = (int) Request::input('session_id', 0);
        $session = $this->loadSession($id);
        if (!$session) {
            Session::flash('error', '请选择要生成报告的场次');
            Response::redirect(url('/reports'));
            return;
        }
        $html = $this->buildSessionHtml($session);
        $name = sprintf('report-%d-%s.html', $id, date('Ymd-His'));
        $path = $this->writeFile($name, $html);
        $name = basename($path);
        $fileId = (int) Db::insert('report_file', [
            'session_id' => $id,
            'kind' => 'html',
            'filename' => $name,
            'path' => $path,
            'size_bytes' => (int) filesize($path),
            'user_id' => Auth::id(),
        ]);
        Audit::log('report.generate', 'live_session', (string) $id, ['file' => $name, 'report_file' => $fileId]);
        Session::flash('success', '报告已生成：' . $name . '（可直接打印为 PDF）');
        Response::redirect(url('/reports/download/' . $fileId));
    }

    /** POST /reports/generate-period —— 周期聚合报告（HTML） */
    public function generatePeriod(array $params): void
    {
        Auth::requirePerm('export');

        $roomId = max(0, (int) Request::input('room_id', 0));
        $to = self::normalizeDate((string) Request::input('to', ''));
        $from = self::normalizeDate((string) Request::input('from', ''));
        if ($to === '') {
            $to = date('Y-m-d');
        }
        if ($from === '') {
            $from = self::normalizeDate(date('Y-m-d', strtotime($to . ' -6 day')));
        }
        if ($from === '') {
            $from = $to;
        }
        if ($from > $to) {
            $swap = $from;
            $from = $to;
            $to = $swap;
        }
        $span = (int) round((strtotime($to . ' 00:00:00') - strtotime($from . ' 00:00:00')) / 86400) + 1;
        if ($span < 1) {
            $span = 1;
        }
        if ($span > self::MAX_SPAN_DAYS) {
            Session::flash('error', '周期跨度最多 ' . self::MAX_SPAN_DAYS . ' 天，当前为 ' . $span . ' 天，请缩小起止日期');
            Response::redirect(url('/reports'));
            return;
        }

        $where = 's.deleted_at IS NULL AND s.started_at >= ? AND s.started_at <= ?';
        $args = [$from . ' 00:00:00', $to . ' 23:59:59'];
        if ($roomId > 0) {
            $where .= ' AND s.room_id = ?';
            $args[] = $roomId;
        }

        $rows = Db::all(
            "SELECT s.id, s.title, s.started_at, s.ended_at, s.duration_sec, s.gmv, s.uv, s.viewers_total,
                    s.peak_online, s.avg_online, s.avg_stay_sec, s.conversion_rate, s.quality_score,
                    s.order_count, s.data_grade, s.source,
                    COALESCE(r.platform, 'other') AS platform,
                    COALESCE(r.room_name, '') AS room_name,
                    COALESCE(r.anchor_name, '') AS anchor_name,
                    (SELECT COUNT(*) FROM metric_fact f WHERE f.session_id = s.id) AS fact_rows,
                    (SELECT COUNT(*) FROM anomaly_event a WHERE a.session_id = s.id) AS anomaly_count
             FROM live_session s LEFT JOIN live_room r ON r.id = s.room_id
             WHERE {$where}
             ORDER BY s.started_at ASC",
            $args
        );
        $levelRows = Db::all(
            "SELECT a.level, COUNT(*) AS cnt
             FROM anomaly_event a JOIN live_session s ON s.id = a.session_id
             WHERE {$where}
             GROUP BY a.level ORDER BY cnt DESC",
            $args
        );
        $anoms = Db::all(
            "SELECT a.ts, a.minute_idx, a.metric, a.value, a.baseline, a.z_score, a.direction, a.level,
                    s.id AS session_id, s.started_at, COALESCE(r.room_name, '') AS room_name
             FROM anomaly_event a
             JOIN live_session s ON s.id = a.session_id
             LEFT JOIN live_room r ON r.id = s.room_id
             WHERE {$where}
             ORDER BY a.ts DESC, a.id DESC
             LIMIT 60",
            $args
        );

        $roomLabel = '全部直播间';
        if ($roomId > 0) {
            $room = Db::one("SELECT platform, room_name, anchor_name FROM live_room WHERE id = ?", [$roomId]);
            if ($room) {
                $roomLabel = platform_label((string) $room['platform']) . ' · ' . (string) $room['room_name'];
            } else {
                $roomLabel = '直播间 #' . $roomId;
            }
        }

        $agg = self::aggregate($rows, $levelRows);
        $daily = self::dailySeries($rows, $from, $to);
        $html = $this->buildPeriodHtml([
            'from' => $from,
            'to' => $to,
            'span' => $span,
            'roomLabel' => $roomLabel,
            'roomId' => $roomId,
            'rows' => $rows,
            'agg' => $agg,
            'daily' => $daily,
            'anoms' => $anoms,
        ]);

        $name = sprintf('report-period-%s-%s-%s.html', $from, $to, date('His'));
        $path = $this->writeFile($name, $html);
        $name = basename($path);
        $fileId = (int) Db::insert('report_file', [
            'session_id' => 0,
            'kind' => 'period',
            'filename' => $name,
            'path' => $path,
            'size_bytes' => (int) filesize($path),
            'user_id' => Auth::id(),
        ]);
        Audit::log('report.period', 'live_room', (string) $roomId, [
            'file' => $name,
            'from' => $from,
            'to' => $to,
            'sessions' => (int) $agg['count'],
            'report_file' => $fileId,
        ]);
        Session::flash('success', sprintf('周期报告已生成：%s（%s 至 %s，共 %d 场）', $name, $from, $to, (int) $agg['count']));
        Response::redirect(url('/reports/download/' . $fileId));
    }

    /** GET /reports/download/{id} */
    public function download(array $params): void
    {
        Auth::requirePerm('export');
        $file = Db::one('SELECT * FROM report_file WHERE id = ?', [(int) ($params['id'] ?? 0)]);
        if (!$file) {
            abort(404, '文件不存在');
            return;
        }
        $path = (string) $file['path'];
        if (!is_file($path)) {
            abort(404, '文件已被清理，请重新生成');
            return;
        }
        $kind = (string) ($file['kind'] ?? '');
        $type = ($kind === 'csv' || $kind === 'compare') ? 'text/csv; charset=utf-8' : 'text/html; charset=utf-8';
        Response::download($path, (string) $file['filename'], $type);
    }

    // ================================================================ 数据装载

    private function loadSession(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return Db::one(
            "SELECT s.*, r.platform, r.room_name, r.anchor_name, r.category, r.room_id AS platform_room_id
             FROM live_session s JOIN live_room r ON r.id = s.room_id
             WHERE s.id = ? AND s.deleted_at IS NULL",
            [$id]
        );
    }

    /** Y-m-d 严格校验（非法日期返回空串） */
    private static function normalizeDate(string $value): string
    {
        $value = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return '';
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return '';
        }
        return $value;
    }

    /** 周期聚合：全部在 PHP 侧按同一批行计算，口径可追溯 */
    private static function aggregate(array $rows, array $levelRows): array
    {
        $count = count($rows);
        $gmv = 0.0;
        $uv = 0;
        $viewers = 0;
        $orders = 0;
        $maxPeak = 0;
        $avgOnlineSum = 0.0;
        $staySum = 0;
        $convSum = 0.0;
        $scoreSum = 0.0;
        $missing = 0;
        $grades = ['A' => 0, 'B' => 0, 'C' => 0];
        $sourceCount = [];
        $strongest = null;
        $weakest = null;

        foreach ($rows as $r) {
            $gmv += (float) $r['gmv'];
            $uv += (int) $r['uv'];
            $viewers += (int) $r['viewers_total'];
            $orders += (int) $r['order_count'];
            $maxPeak = max($maxPeak, (int) $r['peak_online']);
            $avgOnlineSum += (float) $r['avg_online'];
            $staySum += (int) $r['avg_stay_sec'];
            $convSum += (float) $r['conversion_rate'];
            $scoreSum += (float) $r['quality_score'];
            if ((int) $r['fact_rows'] <= 0) {
                $missing++;
            }
            $grade = strtoupper((string) ($r['data_grade'] !== '' ? $r['data_grade'] : 'B'));
            if (!isset($grades[$grade])) {
                $grades[$grade] = 0;
            }
            $grades[$grade]++;
            $src = (string) $r['source'];
            $sourceCount[$src] = ($sourceCount[$src] ?? 0) + 1;
            if ($strongest === null || (float) $r['gmv'] > (float) $strongest['gmv']) {
                $strongest = $r;
            }
            if ($weakest === null || (float) $r['gmv'] < (float) $weakest['gmv']) {
                $weakest = $r;
            }
        }

        $levels = [];
        $anomalyTotal = 0;
        foreach ($levelRows as $lv) {
            $levels[(string) $lv['level']] = (int) $lv['cnt'];
            $anomalyTotal += (int) $lv['cnt'];
        }

        return [
            'count' => $count,
            'gmv' => $gmv,
            'uv' => $uv,
            'viewers' => $viewers,
            'orders' => $orders,
            'max_peak' => $maxPeak,
            'avg_online' => $count > 0 ? $avgOnlineSum / $count : 0.0,
            'avg_stay' => $count > 0 ? (int) round($staySum / $count) : 0,
            'avg_conv' => $count > 0 ? $convSum / $count : 0.0,
            'weighted_conv' => $uv > 0 ? $orders / $uv : 0.0,
            'avg_score' => $count > 0 ? $scoreSum / $count : 0.0,
            'missing' => $missing,
            'grades' => $grades,
            'levels' => $levels,
            'anomaly_total' => $anomalyTotal,
            'sources' => $sourceCount,
            'strongest' => $strongest,
            'weakest' => $weakest,
        ];
    }

    /** 逐日序列（无场次的日期补 0，便于画柱状图） */
    private static function dailySeries(array $rows, string $from, string $to): array
    {
        $series = [];
        $cursor = strtotime($from . ' 00:00:00');
        $end = strtotime($to . ' 00:00:00');
        if ($cursor === false || $end === false) {
            return $series;
        }
        for ($t = $cursor; $t <= $end; $t = strtotime('+1 day', $t)) {
            $series[date('Y-m-d', $t)] = ['count' => 0, 'gmv' => 0.0, 'uv' => 0, 'peak' => 0];
        }
        foreach ($rows as $r) {
            $day = substr((string) $r['started_at'], 0, 10);
            if (!isset($series[$day])) {
                $series[$day] = ['count' => 0, 'gmv' => 0.0, 'uv' => 0, 'peak' => 0];
            }
            $series[$day]['count']++;
            $series[$day]['gmv'] += (float) $r['gmv'];
            $series[$day]['uv'] += (int) $r['uv'];
            $series[$day]['peak'] = max($series[$day]['peak'], (int) $r['peak_online']);
        }
        ksort($series);
        return $series;
    }

    // ================================================================ CSV

    private function writeFile(string $name, string $content): string
    {
        $dir = STORAGE_PATH . '/exports';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建导出目录');
        }
        $path = $dir . '/' . $name;
        if (is_file($path)) {
            // 同一秒内重复导出（双击按钮 / 并发请求）时避免互相覆盖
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

    private function buildSessionCsv(array $s): string
    {
        $id = (int) $s['id'];
        $lines = [];
        $lines[] = "\xEF\xBB\xBF"; // UTF-8 BOM，Excel 友好
        $lines[] = '场次信息';
        $lines[] = '字段,值';
        $rows = [
            '场次号' => $id,
            '平台' => platform_label((string) $s['platform']),
            '直播间' => (string) $s['room_name'],
            '直播间ID' => (string) $s['platform_room_id'],
            '主播' => (string) $s['anchor_name'],
            '标题' => (string) $s['title'],
            '开播时间' => (string) $s['started_at'],
            '结束时间' => (string) $s['ended_at'],
            '时长(分钟)' => round(((int) $s['duration_sec']) / 60),
            '观看人次' => (int) $s['viewers_total'],
            '访客数UV' => (int) $s['uv'],
            '峰值在线' => (int) $s['peak_online'],
            '平均在线' => (int) $s['avg_online'],
            '人均停留(秒)' => (int) $s['avg_stay_sec'],
            '新增关注' => (int) $s['new_followers'],
            '点赞' => (int) $s['likes'],
            '评论' => (int) $s['comments'],
            '分享' => (int) $s['shares'],
            '订单数' => (int) $s['order_count'],
            'GMV' => (float) $s['gmv'],
            '转化率' => round((float) $s['conversion_rate'] * 100, 2) . '%',
            '点击率' => round((float) $s['click_rate'] * 100, 2) . '%',
            '质量分' => (float) $s['quality_score'],
            '数据等级' => (string) ($s['data_grade'] !== '' ? $s['data_grade'] : 'B'),
            '来源' => source_label((string) $s['source']),
        ];
        foreach ($rows as $k => $v) {
            $lines[] = $this->csvRow([$k, (string) $v]);
        }
        $lines[] = '';
        $lines[] = '分钟级明细';
        $lines[] = $this->csvRow(['分钟', '时间', '在线人数', '进入', '离开', '商品点击', '下单', 'GMV', '评论', '点赞', '分享', '新增关注']);
        foreach (Db::all('SELECT * FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC', [$id]) as $f) {
            $lines[] = $this->csvRow([
                (string) $f['minute_idx'], (string) $f['ts'], (string) $f['online_viewers'], (string) $f['entering'],
                (string) $f['leaving'], (string) $f['product_clicks'], (string) $f['orders'], (string) $f['gmv'],
                (string) $f['comments'], (string) $f['likes'], (string) $f['shares'], (string) $f['followers_added'],
            ]);
        }
        $anoms = Db::all('SELECT * FROM anomaly_event WHERE session_id = ? ORDER BY minute_idx ASC', [$id]);
        if ($anoms) {
            $lines[] = '';
            $lines[] = '异常事件';
            $lines[] = $this->csvRow(['分钟', '时间', '指标', '数值', '基线', 'z分数', '方向', '级别']);
            foreach ($anoms as $a) {
                $lines[] = $this->csvRow([(string) $a['minute_idx'], (string) $a['ts'], (string) $a['metric'], (string) $a['value'], (string) $a['baseline'], (string) $a['z_score'], (string) $a['direction'], (string) $a['level']]);
            }
        }
        $peaks = Db::all('SELECT * FROM peak_valley WHERE session_id = ? ORDER BY minute_idx ASC', [$id]);
        if ($peaks) {
            $lines[] = '';
            $lines[] = '峰谷';
            $lines[] = $this->csvRow(['类型', '分钟', '时间', '数值', '突出度', '宽度']);
            foreach ($peaks as $p) {
                $lines[] = $this->csvRow([(string) $p['type'], (string) $p['minute_idx'], (string) $p['ts'], (string) $p['value'], (string) $p['prominence'], (string) $p['width']]);
            }
        }
        $segments = Db::all('SELECT * FROM segment_result WHERE session_id = ? ORDER BY segment_no ASC', [$id]);
        if ($segments) {
            $lines[] = '';
            $lines[] = '时段价值分层';
            $lines[] = $this->csvRow(['档位', '区间(分钟)', '占比', '平均在线', '平均GMV', '标签']);
            foreach ($segments as $g) {
                $lines[] = $this->csvRow([(string) $g['bucket'], $g['minute_from'] . '-' . $g['minute_to'], round((float) $g['share'] * 100, 2) . '%', (string) $g['avg_online'], (string) $g['avg_gmv'], (string) $g['label']]);
            }
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    private function csvRow(array $cells): string
    {
        return implode(',', array_map(static function ($c) {
            $c = (string) $c;
            if ($c === '') {
                return '';
            }
            return preg_match('/[",\r\n]/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c;
        }, $cells));
    }

    // ================================================================ HTML 公共件

    /** 打印友好样式：A4 分页、表头重复、行不断裂、白底黑字 */
    private static function docCss(): string
    {
        return 'body{font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;'
            . 'color:#1b2130;background:#fff;margin:32px;line-height:1.6;font-size:13px}'
            . 'h1{font-size:22px;margin:0 0 6px}'
            . 'h2{font-size:15px;margin:26px 0 10px;padding-left:8px;border-left:3px solid #4c7bff}'
            . '.meta{color:#697386;font-size:12px;margin-bottom:16px}'
            . '.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px}'
            . '.k{border:1px solid #e6e9f0;border-radius:8px;padding:10px 12px;background:#fcfdff}'
            . '.kl{font-size:11px;color:#697386}.kv{font-size:18px;font-weight:700;line-height:1.3}'
            . '.ks{font-size:11px;color:#8a93a5;margin-top:2px}'
            . 'table{width:100%;border-collapse:collapse;font-size:12px;margin-top:4px}'
            . 'th,td{border:1px solid #e6e9f0;padding:5px 7px;text-align:left;vertical-align:top}'
            . 'th{background:#f5f7fb;font-weight:600;color:#3a4356}'
            . 'td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}'
            . '.tag{display:inline-block;padding:1px 6px;border-radius:4px;font-size:11px;background:#eef2ff;color:#3452c9}'
            . '.grade{display:inline-block;padding:1px 6px;border-radius:4px;font-size:11px;font-weight:600}'
            . '.grade-A{background:#e7f6ec;color:#157347}.grade-B{background:#e8f0ff;color:#2a52be}.grade-C{background:#eceff3;color:#5a6273}'
            . '.lv{display:inline-block;padding:1px 6px;border-radius:4px;font-size:11px}'
            . '.lv-critical{background:#fdecec;color:#b42318}.lv-warn{background:#fff4e5;color:#a15c00}.lv-info{background:#eceff3;color:#5a6273}'
            . '.note{color:#697386;font-size:12px;margin:8px 0}'
            . '.axis-note{color:#8a93a5;font-size:11px;margin-top:4px}'
            . '.bar-bg{height:8px;border-radius:4px;background:#eceff5;overflow:hidden;min-width:80px}'
            . '.bar-fg{height:8px;border-radius:4px;background:#4c7bff}'
            . '.foot{margin-top:26px;color:#8a93a5;font-size:11px;border-top:1px solid #e6e9f0;padding-top:10px}'
            . '.foot p{margin:2px 0}'
            . 'svg.rp-chart{width:100%;height:auto;max-width:960px;display:block;margin:6px 0 0}'
            . '@page{size:A4;margin:12mm 10mm}'
            . '@media print{'
            . 'body{margin:0;font-size:11.5pt;line-height:1.5}'
            . 'h1{font-size:18pt}h2{font-size:12.5pt;margin:16pt 0 6pt}'
            . '.k{border-color:#cfd5e2}'
            . 'table{font-size:9.5pt}th,td{padding:3pt 5pt}'
            . 'thead{display:table-header-group}'
            . 'tr{break-inside:avoid;page-break-inside:avoid}'
            . 'h2,h1{break-after:avoid;page-break-after:avoid}'
            . '.kpis,.k{break-inside:avoid;page-break-inside:avoid}'
            . '.foot{break-inside:avoid;page-break-inside:avoid}'
            . 'svg.rp-chart{max-width:100%}'
            . 'a{color:inherit;text-decoration:none}'
            . '.note{color:#5a6273}'
            . '.print-break{break-before:page;page-break-before:always}'
            . '}';
    }

    private static function docHead(string $title): string
    {
        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>' . self::docCss() . '</style></head><body>';
    }

    private static function docFoot(string $inner): string
    {
        return '<div class="foot">' . $inner . '</div></body></html>';
    }

    /** 数据等级徽标（A 绿 / B 蓝 / C 灰） */
    private static function gradeBadge(string $grade): string
    {
        $grade = trim($grade) !== '' ? strtoupper(trim($grade)) : 'B';
        if (!in_array($grade, ['A', 'B', 'C'], true)) {
            $grade = 'B';
        }
        $label = ['A' => 'A 实时', 'B' => 'B 离线', 'C' => 'C 手工'][$grade];
        return '<span class="grade grade-' . $grade . '">' . $label . '</span>';
    }

    /** 数据等级口径（与需求基线 AC-ING-08 一致） */
    private static function gradeRule(): string
    {
        return '数据等级：<b>A</b> 实时/准实时（分钟数据缺失 &lt; 2%）；<b>B</b> 离线 T+1（缺失 2%–10%）；<b>C</b> 手工录入或缺失 &gt; 10%。';
    }

    private static function levelLabel(string $level): string
    {
        $map = ['critical' => '严重', 'warn' => '警告', 'info' => '提示', 'high' => '高', 'mid' => '中', 'low' => '低'];
        return $map[$level] ?? $level;
    }

    private static function levelBadge(string $level): string
    {
        $cls = in_array($level, ['critical', 'high'], true) ? 'critical' : ($level === 'warn' || $level === 'mid' ? 'warn' : 'info');
        return '<span class="lv lv-' . $cls . '">' . htmlspecialchars(self::levelLabel($level), ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /** 纵轴刻度步长（1 / 2 / 2.5 / 5 × 10^n） */
    private static function niceStep(float $raw): float
    {
        if ($raw <= 0) {
            return 1.0;
        }
        $exp = (int) floor(log10($raw));
        $base = 10 ** $exp;
        foreach ([1.0, 2.0, 2.5, 5.0, 10.0] as $m) {
            if ($m * $base >= $raw) {
                return max(1.0, $m * $base);
            }
        }
        return max(1.0, 10.0 * $base);
    }

    private static function clock(string $ts): string
    {
        $t = strtotime($ts);
        if ($t === false) {
            return trim(substr($ts, 11, 5)) !== '' ? substr($ts, 11, 5) : $ts;
        }
        return date('H:i', $t);
    }

    /** 在线人数曲线：带 Y 轴刻度、网格线、起止与中点时间标签 */
    private static function lineChart(array $facts): string
    {
        $pts = [];
        foreach ($facts as $f) {
            $pts[] = ['mi' => (int) $f['minute_idx'], 'ts' => (string) $f['ts'], 'v' => (int) $f['online_viewers']];
        }
        $n = count($pts);
        if ($n < 2) {
            return '';
        }
        $w = 960;
        $h = 300;
        $ml = 64;
        $mr = 18;
        $mt = 18;
        $mb = 44;
        $pw = $w - $ml - $mr;
        $ph = $h - $mt - $mb;
        $mi0 = $pts[0]['mi'];
        $mi1 = $pts[$n - 1]['mi'];
        $span = max(1, $mi1 - $mi0);
        $vmaxRaw = 1;
        foreach ($pts as $p) {
            if ($p['v'] > $vmaxRaw) {
                $vmaxRaw = $p['v'];
            }
        }
        $step = self::niceStep($vmaxRaw / 4.0);
        $vmax = $step * 4;
        $px = static function (int $mi) use ($ml, $pw, $mi0, $span): float {
            return $ml + ($mi - $mi0) / $span * $pw;
        };
        $py = static function (float $v) use ($mt, $ph, $vmax): float {
            return $mt + $ph - ($v / $vmax) * $ph;
        };

        $out = [];
        $out[] = '<svg class="rp-chart" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="在线人数曲线">';
        $out[] = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
        for ($i = 0; $i <= 4; $i++) {
            $val = $step * $i;
            $yy = round($py($val), 1);
            $stroke = $i === 0 ? '#c3c9d6' : '#eceff5';
            $out[] = '<line x1="' . $ml . '" y1="' . $yy . '" x2="' . ($ml + $pw) . '" y2="' . $yy . '" stroke="' . $stroke . '" stroke-width="1"/>';
            $out[] = '<text x="' . ($ml - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#697386">'
                . htmlspecialchars(num_short((int) round($val)), ENT_QUOTES, 'UTF-8') . '</text>';
        }
        $line = [];
        foreach ($pts as $p) {
            $line[] = round($px($p['mi']), 1) . ',' . round($py((float) $p['v']), 1);
        }
        $baseY = round($py(0.0), 1);
        $area = 'M' . round($px($mi0), 1) . ',' . $baseY . ' L' . implode(' L', $line)
            . ' L' . round($px($mi1), 1) . ',' . $baseY . ' Z';
        $out[] = '<path d="' . $area . '" fill="#4c7bff" fill-opacity="0.12" stroke="none"/>';
        $out[] = '<polyline fill="none" stroke="#4c7bff" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" points="'
            . implode(' ', $line) . '"/>';
        $out[] = '<line x1="' . $ml . '" y1="' . $mt . '" x2="' . $ml . '" y2="' . ($mt + $ph) . '" stroke="#c3c9d6" stroke-width="1"/>';

        $t0 = self::clock($pts[0]['ts']);
        $t1 = self::clock($pts[$n - 1]['ts']);
        $mid = $pts[(int) floor(($n - 1) / 2)];
        $out[] = '<text x="' . $ml . '" y="' . ($h - 16) . '" text-anchor="start" font-size="11" fill="#697386">'
            . htmlspecialchars($t0, ENT_QUOTES, 'UTF-8') . '</text>';
        $out[] = '<text x="' . round($ml + $pw / 2, 1) . '" y="' . ($h - 16) . '" text-anchor="middle" font-size="11" fill="#8a93a5">'
            . htmlspecialchars(self::clock($mid['ts']), ENT_QUOTES, 'UTF-8') . '</text>';
        $out[] = '<text x="' . ($ml + $pw) . '" y="' . ($h - 16) . '" text-anchor="end" font-size="11" fill="#697386">'
            . htmlspecialchars($t1, ENT_QUOTES, 'UTF-8') . '</text>';
        $out[] = '<text x="' . $ml . '" y="' . ($h - 2) . '" text-anchor="start" font-size="10" fill="#a3aab8">'
            . 'Y 轴：同时在线人数（' . htmlspecialchars(num_short((int) round($vmax)), ENT_QUOTES, 'UTF-8') . ' 封顶） · X 轴：场次内时间</text>';
        return implode('', $out) . '</svg>';
    }

    /** 每日柱状图（Y 轴刻度 + 日期标签） */
    private static function barChart(array $daily, string $valueKey = 'gmv', string $unitLabel = 'GMV（元）'): string
    {
        $keys = array_keys($daily);
        $n = count($keys);
        if ($n < 1) {
            return '';
        }
        $vals = [];
        $vmaxRaw = 1.0;
        foreach ($keys as $day) {
            $v = (float) ($daily[$day][$valueKey] ?? 0);
            $vals[$day] = $v;
            if ($v > $vmaxRaw) {
                $vmaxRaw = $v;
            }
        }
        $w = 960;
        $h = 280;
        $ml = 64;
        $mr = 18;
        $mt = 18;
        $mb = 48;
        $pw = $w - $ml - $mr;
        $ph = $h - $mt - $mb;
        $step = self::niceStep($vmaxRaw / 4.0);
        $vmax = $step * 4;
        $slot = $pw / $n;
        $bw = max(2.0, $slot * 0.62);

        $out = [];
        $out[] = '<svg class="rp-chart" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="每日趋势柱状图">';
        $out[] = '<rect x="0" y="0" width="' . $w . '" height="' . $h . '" fill="#ffffff"/>';
        for ($i = 0; $i <= 4; $i++) {
            $val = $step * $i;
            $yy = round($mt + $ph - ($val / $vmax) * $ph, 1);
            $stroke = $i === 0 ? '#c3c9d6' : '#eceff5';
            $out[] = '<line x1="' . $ml . '" y1="' . $yy . '" x2="' . ($ml + $pw) . '" y2="' . $yy . '" stroke="' . $stroke . '" stroke-width="1"/>';
            $label = $valueKey === 'gmv' ? num_short((int) round($val)) : num_short((int) round($val));
            $out[] = '<text x="' . ($ml - 8) . '" y="' . ($yy + 4) . '" text-anchor="end" font-size="11" fill="#697386">'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</text>';
        }
        $every = (int) max(1, ceil($n / 14));
        foreach ($keys as $i => $day) {
            $v = (float) $vals[$day];
            $bh = $vmax > 0 ? ($v / $vmax) * $ph : 0.0;
            $x = round($ml + $slot * $i + ($slot - $bw) / 2, 1);
            $y = round($mt + $ph - $bh, 1);
            $out[] = '<rect x="' . $x . '" y="' . $y . '" width="' . round($bw, 1) . '" height="' . round(max(0.0, $bh), 1)
                . '" fill="#4c7bff" fill-opacity="0.85"/>';
            if ($i % $every === 0 || $i === $n - 1) {
                $out[] = '<text x="' . round($ml + $slot * ($i + 0.5), 1) . '" y="' . ($h - 22) . '" text-anchor="middle" font-size="9.5" fill="#697386">'
                    . htmlspecialchars(substr($day, 5), ENT_QUOTES, 'UTF-8') . '</text>';
            }
        }
        $out[] = '<text x="' . $ml . '" y="' . ($h - 4) . '" text-anchor="start" font-size="10" fill="#a3aab8">'
            . 'Y 轴：' . htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8') . ' · X 轴：日期（月-日）</text>';
        return implode('', $out) . '</svg>';
    }

    // ================================================================ 单场报告

    /** 可打印 HTML 报告（自带内联样式，A4 分页友好，无外部依赖） */
    private function buildSessionHtml(array $s): string
    {
        $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $id = (int) $s['id'];
        $facts = Db::all('SELECT minute_idx, ts, online_viewers, entering, leaving, product_clicks, orders, gmv, comments, likes, shares, is_filled FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC', [$id]);
        $anoms = Db::all('SELECT * FROM anomaly_event WHERE session_id = ? ORDER BY minute_idx ASC LIMIT ' . self::SESSION_ANOMALY_LIMIT, [$id]);
        $anomTotal = (int) Db::value('SELECT COUNT(*) FROM anomaly_event WHERE session_id = ?', [$id], 0);
        $peaks = Db::all("SELECT * FROM peak_valley WHERE session_id = ? AND type = 'peak' ORDER BY value DESC LIMIT 6", [$id]);
        $valleys = Db::all("SELECT * FROM peak_valley WHERE session_id = ? AND type = 'valley' ORDER BY value ASC LIMIT 6", [$id]);
        $segments = Db::all('SELECT * FROM segment_result WHERE session_id = ? ORDER BY segment_no ASC', [$id]);
        $forecast = Db::one('SELECT * FROM forecast_result WHERE session_id = ? ORDER BY id DESC LIMIT 1', [$id]);
        $ai = Db::one("SELECT * FROM ai_summary WHERE session_id = ? AND status = 'done' ORDER BY id DESC LIMIT 1", [$id]);
        $aiJson = $ai ? (json_decode((string) $ai['content_json'], true) ?: []) : [];

        $grade = (string) ($s['data_grade'] !== '' ? $s['data_grade'] : 'B');
        $source = source_label((string) $s['source']);
        $factRows = count($facts);
        $expected = max(1, (int) round(((int) $s['duration_sec']) / 60));
        $missingPct = $factRows > 0 ? max(0.0, (1 - $factRows / $expected) * 100) : 100.0;

        $chart = self::lineChart($facts);

        $kpi = [
            ['峰值在线', num_short((int) $s['peak_online']), '最高同时在线'],
            ['平均在线', num_short((int) $s['avg_online']), '整场平均同时在线'],
            ['GMV', fmt_money_short((float) $s['gmv']), '成交金额'],
            ['订单数', num_short((int) $s['order_count']), '成交订单笔数'],
            ['转化率', fmt_pct((float) $s['conversion_rate']), '订单数 / UV'],
            ['人均停留', fmt_duration((int) $s['avg_stay_sec']), '人均观看时长'],
            ['观看人次', num_short((int) $s['viewers_total']), '含重复进入'],
            ['质量分', (string) round((float) $s['quality_score'], 1), '清洗质量综合分'],
        ];
        $kpiHtml = '';
        foreach ($kpi as $k) {
            $kpiHtml .= '<div class="k"><div class="kl">' . $h($k[0]) . '</div><div class="kv">' . $h($k[1]) . '</div>'
                . '<div class="ks">' . $h($k[2]) . '</div></div>';
        }

        $user = Auth::user();
        $who = (string) ($user['display_name'] ?? ($user['username'] ?? ''));

        $html = self::docHead('直播复盘报告 · 场次#' . $id);
        $html .= '<h1>直播复盘报告</h1>';
        $html .= '<div class="meta">' . $h(platform_label((string) $s['platform'])) . ' · ' . $h((string) $s['room_name'])
            . ' · 主播 ' . $h((string) $s['anchor_name'])
            . ' · ' . $h(fmt_dt((string) $s['started_at'])) . ' 至 ' . $h(fmt_dt((string) ($s['ended_at'] ?? '—')))
            . ' · 场次#' . $id . ' · ' . self::gradeBadge($grade)
            . '<br>生成时间 ' . $h(date('Y-m-d H:i')) . ($who !== '' ? ' · 生成人 ' . $h($who) : '')
            . ' · 数据来源 ' . $h($source) . '</div>';
        $html .= '<div class="kpis">' . $kpiHtml . '</div>';

        if ($aiJson) {
            $html .= '<h2>一句话结论</h2><p><b>' . $h((string) ($aiJson['headline'] ?? '')) . '</b></p>';
            if (!empty($aiJson['risks'])) {
                $html .= '<h2>核心风险</h2><table><thead><tr><th>风险</th><th>详情</th><th>等级</th></tr></thead><tbody>';
                foreach (array_slice($aiJson['risks'], 0, 6) as $r) {
                    $html .= '<tr><td>' . $h((string) ($r['title'] ?? '')) . '</td><td>' . $h((string) ($r['detail'] ?? '')) . '</td><td>' . $h((string) ($r['level'] ?? '')) . '</td></tr>';
                }
                $html .= '</tbody></table>';
            }
            if (!empty($aiJson['recommendations'])) {
                $html .= '<h2>行动建议</h2><table><thead><tr><th>动作</th><th>原因</th><th>预期</th><th>负责</th></tr></thead><tbody>';
                foreach (array_slice($aiJson['recommendations'], 0, 8) as $r) {
                    $html .= '<tr><td>' . $h((string) ($r['action'] ?? '')) . '</td><td>' . $h((string) ($r['reason'] ?? '')) . '</td><td>' . $h((string) ($r['expected'] ?? '')) . '</td><td>' . $h((string) ($r['owner'] ?? '')) . '</td></tr>';
                }
                $html .= '</tbody></table>';
            }
        }

        $html .= '<h2>在线人数曲线</h2>';
        if ($chart !== '') {
            $html .= $chart;
            $html .= '<div class="axis-note">共 ' . $h((string) $factRows) . ' 个分钟采样点，'
                . $h(self::clock((string) $facts[0]['ts'])) . ' 至 ' . $h(self::clock((string) $facts[$factRows - 1]['ts']))
                . '；纵轴刻度为同时在线人数，横轴为场次内时间。</div>';
        } else {
            $html .= '<div class="note">该场次没有足够的分钟级数据（至少需要 2 个采样点）绘制曲线。</div>';
        }

        $html .= '<h2>峰值与谷值</h2>';
        if ($peaks || $valleys) {
            $html .= '<table><thead><tr><th>类型</th><th>时间</th><th class="num">在线人数</th></tr></thead><tbody>';
            foreach ($peaks as $p) {
                $html .= '<tr><td><span class="tag">峰值</span></td><td>' . $h(fmt_dt((string) $p['ts'])) . '</td><td class="num">' . $h(num_short((int) $p['value'])) . '</td></tr>';
            }
            foreach ($valleys as $v) {
                $html .= '<tr><td><span class="tag">谷值</span></td><td>' . $h(fmt_dt((string) $v['ts'])) . '</td><td class="num">' . $h(num_short((int) $v['value'])) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            $html .= '<div class="note">峰值按在线人数从高到低取前 6 个，谷值按在线人数从低到高取前 6 个；完整峰谷序列见场次 CSV 明细。</div>';
        } else {
            $html .= '<div class="note">未检测到峰谷点（需先完成趋势分析）。</div>';
        }

        $html .= '<h2>异常事件</h2>';
        if ($anoms) {
            $html .= '<table><thead><tr><th>时间</th><th>指标</th><th class="num">数值</th><th class="num">基线</th><th class="num">z 分数</th><th>级别</th></tr></thead><tbody>';
            foreach ($anoms as $a) {
                $html .= '<tr><td>' . $h(fmt_dt((string) $a['ts'])) . '</td><td>' . $h((string) $a['metric']) . '</td><td class="num">' . $h((string) $a['value'])
                    . '</td><td class="num">' . $h((string) $a['baseline']) . '</td><td class="num">' . $h((string) $a['z_score']) . '</td><td>'
                    . self::levelBadge((string) $a['level']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            if ($anomTotal > count($anoms)) {
                $html .= '<div class="note">按时间正序列出前 ' . $h((string) count($anoms)) . ' 条（共 ' . $h((string) $anomTotal) . ' 条），全量见 CSV 明细。</div>';
            }
        } else {
            $html .= '<div class="note">该场次未检出异常事件。</div>';
        }

        if ($segments) {
            $html .= '<h2>时段价值分层</h2><table><thead><tr><th>档位</th><th>区间(分钟)</th><th class="num">时间占比</th><th class="num">平均在线</th><th class="num">平均GMV</th><th>标签</th></tr></thead><tbody>';
            foreach ($segments as $g) {
                $html .= '<tr><td>' . $h((string) $g['bucket']) . '</td><td>' . $h($g['minute_from'] . '-' . $g['minute_to']) . '</td><td class="num">'
                    . $h(round((float) $g['share'] * 100, 1) . '%') . '</td><td class="num">' . $h((string) $g['avg_online']) . '</td><td class="num">'
                    . $h((string) $g['avg_gmv']) . '</td><td>' . $h((string) $g['label']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        if ($forecast) {
            $html .= '<h2>下一场预测</h2><p>预测峰值在线 <b>' . $h(num_short((int) $forecast['pred_value'])) . '</b>（区间 '
                . $h(num_short((int) $forecast['lower_bound'])) . ' – ' . $h(num_short((int) $forecast['upper_bound'])) . '），模型 '
                . $h((string) $forecast['model']) . '，MAPE ' . $h((string) $forecast['mape']) . '%。</p>';
        }

        $html .= '<h2>数据质量与口径</h2><table><thead><tr><th>项目</th><th>值</th><th>说明</th></tr></thead><tbody>';
        $html .= '<tr><td>数据等级</td><td>' . self::gradeBadge($grade) . '</td><td>' . self::gradeRule() . '</td></tr>';
        $html .= '<tr><td>数据来源</td><td>' . $h($source) . '</td><td>场次聚合指标的采集/导入通道</td></tr>';
        $html .= '<tr><td>分钟级采样</td><td class="num">' . $h((string) $factRows) . ' / 预计 ' . $h((string) $expected) . '</td><td>缺失率 '
            . $h(number_format($missingPct, 2)) . '%（预计分钟数按场次时长折算）</td></tr>';
        $html .= '<tr><td>异常事件</td><td class="num">' . $h((string) $anomTotal) . ' 条</td><td>z 分数越界点，已按级别标注</td></tr>';
        $html .= '<tr><td>指标口径</td><td>—</td><td>峰值为同时在线最高点；人均停留 = 总停留时长 / UV；转化率 = 订单数 / UV；互动率 =（评论 + 点赞 + 分享）/ UV；质量分为清洗流程综合评分。</td></tr>';
        $html .= '</tbody></table>';

        if ($facts) {
            $html .= '<h2>分钟级明细（前 60 行）</h2><table><thead><tr><th>分钟</th><th>时间</th><th class="num">在线</th><th class="num">进入</th><th class="num">离开</th><th class="num">点击</th><th class="num">下单</th><th class="num">GMV</th></tr></thead><tbody>';
            foreach (array_slice($facts, 0, 60) as $f) {
                $html .= '<tr><td>' . $h((string) $f['minute_idx']) . '</td><td>' . $h((string) $f['ts']) . '</td><td class="num">' . $h((string) $f['online_viewers'])
                    . '</td><td class="num">' . $h((string) $f['entering']) . '</td><td class="num">' . $h((string) $f['leaving']) . '</td><td class="num">'
                    . $h((string) $f['product_clicks']) . '</td><td class="num">' . $h((string) $f['orders']) . '</td><td class="num">' . $h((string) $f['gmv']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            if ($factRows > 60) {
                $html .= '<div class="note">仅列出前 60 行，完整个分钟明细请下载场次 CSV。</div>';
            }
        }

        $html .= self::docFoot(
            '<p>数据来源：' . $h($source) . ' · 本场数据等级：' . self::gradeBadge($grade) . '</p>'
            . '<p>' . self::gradeRule() . '</p>'
            . '<p>报告口径：场次#' . $id . ' · 生成时间 ' . $h(date('Y-m-d H:i')) . ($who !== '' ? ' · 生成人 ' . $h($who) : '')
            . ' · 本报告由「直播访客行为数据挖掘与趋势研判系统」生成，仅含场内聚合指标，不含任何用户级个人信息。</p>'
        );
        return $html;
    }

    // ================================================================ 周期报告

    private function buildPeriodHtml(array $ctx): string
    {
        $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $from = (string) $ctx['from'];
        $to = (string) $ctx['to'];
        $span = (int) $ctx['span'];
        $roomLabel = (string) $ctx['roomLabel'];
        $rows = (array) $ctx['rows'];
        $agg = (array) $ctx['agg'];
        $daily = (array) $ctx['daily'];
        $anoms = (array) $ctx['anoms'];
        $count = (int) $agg['count'];

        $user = Auth::user();
        $who = (string) ($user['display_name'] ?? ($user['username'] ?? ''));

        $kpi = [
            ['场次数', num_short($count) . ' 场', '区间内未删除场次'],
            ['总 GMV', fmt_money_short((float) $agg['gmv']), '各场 GMV 之和'],
            ['总 UV', num_short((int) $agg['uv']), '各场 UV 之和'],
            ['峰值最高', num_short((int) $agg['max_peak']), '区间内单场峰值最大值'],
            ['平均在线均值', num_short((int) round((float) $agg['avg_online'])), '场均平均在线的算术均值'],
            ['平均停留均值', fmt_duration((int) $agg['avg_stay']), '场均人均停留的算术均值'],
            ['平均转化率', fmt_pct((float) $agg['avg_conv']), '场均转化率的算术均值'],
            ['质量分均值', number_format((float) $agg['avg_score'], 1), '清洗质量综合分均值'],
        ];
        $kpiHtml = '';
        foreach ($kpi as $k) {
            $kpiHtml .= '<div class="k"><div class="kl">' . $h($k[0]) . '</div><div class="kv">' . $h($k[1]) . '</div>'
                . '<div class="ks">' . $h($k[2]) . '</div></div>';
        }

        $html = self::docHead('直播周期复盘报告 · ' . $from . ' 至 ' . $to);
        $html .= '<h1>直播周期复盘报告</h1>';
        $html .= '<div class="meta">' . $h($roomLabel) . ' · ' . $h($from) . ' 至 ' . $h($to) . '（' . $h((string) $span) . ' 天）'
            . ' · 共 ' . $h((string) $count) . ' 场'
            . '<br>生成时间 ' . $h(date('Y-m-d H:i')) . ($who !== '' ? ' · 生成人 ' . $h($who) : '') . '</div>';
        $html .= '<div class="kpis">' . $kpiHtml . '</div>';

        if ($count === 0) {
            $html .= '<div class="note">该区间（' . $h($roomLabel) . '）内没有可统计的场次，请调整起止日期或直播间后重新生成。</div>';
            $html .= '<div class="note">可能原因：该区间没有开播记录、场次已被软删，或直播间筛选过窄。空区间同样按下面的口径统计（结果为 0），不代表数据缺失。</div>';
            $html .= self::periodRuleHtml();
            $html .= self::docFoot(
                '<p>数据来源：live_session / metric_fact / anomaly_event（均过滤软删场次）</p>'
                . '<p>报告口径：区间按开播时间 started_at 归属；生成时间 ' . $h(date('Y-m-d H:i')) . '。</p>'
            );
            return $html;
        }

        // ---- 汇总 KPI 表
        $html .= '<h2>汇总 KPI</h2><table><thead><tr><th>指标</th><th class="num">值</th><th>口径</th></tr></thead><tbody>';
        $kpiRows = [
            ['场次数', $h((string) $count) . ' 场', '区间内 started_at 命中且未软删的场次'],
            ['总 GMV', $h(fmt_money((float) $agg['gmv'])), 'SUM(live_session.gmv)'],
            ['总 UV', $h(fmt_int((int) $agg['uv'])), 'SUM(live_session.uv)，按场累加不去重'],
            ['总观看人次', $h(fmt_int((int) $agg['viewers'])), 'SUM(live_session.viewers_total)'],
            ['总订单数', $h(fmt_int((int) $agg['orders'])), 'SUM(live_session.order_count)'],
            ['峰值最高', $h(fmt_int((int) $agg['max_peak'])), 'MAX(live_session.peak_online)'],
            ['平均在线均值', $h(fmt_int((int) round((float) $agg['avg_online']))), '场均 avg_online 的算术均值'],
            ['平均停留均值', $h(fmt_duration((int) $agg['avg_stay'])), '场均 avg_stay_sec 的算术均值'],
            ['平均转化率', $h(fmt_pct((float) $agg['avg_conv'])), '场均 conversion_rate 的算术均值'],
            ['加权转化率', $h(fmt_pct((float) $agg['weighted_conv'])), '总订单数 / 总 UV（规模加权）'],
            ['质量分均值', $h(number_format((float) $agg['avg_score'], 1)), '场均 quality_score 的算术均值'],
            ['异常事件', $h(fmt_int((int) $agg['anomaly_total'])) . ' 条', '区间内各场异常事件合计'],
            ['缺分钟数据场次', $h((string) (int) $agg['missing']) . ' / ' . $h((string) $count) . ' 场', 'metric_fact 无任何行的场次'],
            ['数据等级分布', 'A ' . $h((string) ($agg['grades']['A'] ?? 0)) . ' · B ' . $h((string) ($agg['grades']['B'] ?? 0))
                . ' · C ' . $h((string) ($agg['grades']['C'] ?? 0)), '按 live_session.data_grade 计数'],
        ];
        foreach ($kpiRows as $kr) {
            $html .= '<tr><td>' . $h($kr[0]) . '</td><td class="num">' . $kr[1] . '</td><td>' . $h($kr[2]) . '</td></tr>';
        }
        $html .= '</tbody></table>';

        // ---- 每日趋势
        $html .= '<h2>每日趋势（GMV）</h2>';
        $bar = self::barChart($daily, 'gmv', 'GMV（元）');
        $html .= $bar !== '' ? $bar : '<div class="note">没有可绘制的日期序列。</div>';
        $html .= '<table><thead><tr><th>日期</th><th class="num">场次</th><th class="num">峰值最高</th><th class="num">UV</th><th class="num">GMV</th></tr></thead><tbody>';
        foreach ($daily as $day => $d) {
            $html .= '<tr><td>' . $h((string) $day) . '</td><td class="num">' . $h((string) (int) $d['count']) . '</td><td class="num">'
                . $h(fmt_int((int) $d['peak'])) . '</td><td class="num">' . $h(fmt_int((int) $d['uv'])) . '</td><td class="num">'
                . $h(fmt_money((float) $d['gmv'])) . '</td></tr>';
        }
        $html .= '</tbody></table>';

        // ---- 最强 / 最弱场
        $strong = $agg['strongest'];
        $weak = $agg['weakest'];
        if ($strong && $weak) {
            $html .= '<h2>周期内最强 / 最弱场（按 GMV）</h2>';
            $html .= '<table><thead><tr><th>位次</th><th>开播时间</th><th>直播间</th><th class="num">GMV</th><th class="num">峰值在线</th>'
                . '<th class="num">UV</th><th class="num">转化率</th><th>等级</th></tr></thead><tbody>';
            $pairs = [['最强', $strong], ['最弱', $weak]];
            foreach ($pairs as $p) {
                $label = $p[0];
                $r = $p[1];
                $html .= '<tr><td><span class="tag">' . $h($label) . '</span></td><td>' . $h(fmt_dt((string) $r['started_at']))
                    . '</td><td>' . $h(platform_label((string) $r['platform'])) . ' · ' . $h((string) $r['room_name'])
                    . '</td><td class="num">' . $h(fmt_money((float) $r['gmv'])) . '</td><td class="num">' . $h(fmt_int((int) $r['peak_online']))
                    . '</td><td class="num">' . $h(fmt_int((int) $r['uv'])) . '</td><td class="num">' . $h(fmt_pct((float) $r['conversion_rate']))
                    . '</td><td>' . self::gradeBadge((string) ($r['data_grade'] !== '' ? $r['data_grade'] : 'B')) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            $html .= '<div class="note">最强场 #' . $h((string) (int) $strong['id']) . '（' . $h(fmt_dt((string) $strong['started_at']))
                . '），最弱场 #' . $h((string) (int) $weak['id']) . '（' . $h(fmt_dt((string) $weak['started_at']))
                . '）。场次ID 与上方异常清单、下方场次明细中的编号一致。</div>';
        }

        // ---- 异常概览与清单
        $html .= '<h2>异常事件</h2>';
        $levels = (array) $agg['levels'];
        if ($levels) {
            $html .= '<table><thead><tr><th>级别</th><th class="num">条数</th><th class="num">占比</th></tr></thead><tbody>';
            $total = max(1, (int) $agg['anomaly_total']);
            foreach ($levels as $lv => $cnt) {
                $html .= '<tr><td>' . self::levelBadge((string) $lv) . '</td><td class="num">' . $h(fmt_int((int) $cnt))
                    . '</td><td class="num">' . $h(number_format($cnt / $total * 100, 1)) . '%</td></tr>';
            }
            $html .= '</tbody></table>';
        } else {
            $html .= '<div class="note">区间内未检出异常事件。</div>';
        }
        if ($anoms) {
            $html .= '<table><thead><tr><th>时间</th><th>场次</th><th>指标</th><th class="num">数值</th><th class="num">基线</th>'
                . '<th class="num">z 分数</th><th>方向</th><th>级别</th></tr></thead><tbody>';
            foreach ($anoms as $a) {
                $html .= '<tr><td>' . $h(fmt_dt((string) $a['ts'])) . '</td><td>#' . $h((string) (int) $a['session_id']) . ' · '
                    . $h((string) $a['room_name']) . '</td><td>' . $h((string) $a['metric']) . '</td><td class="num">' . $h((string) $a['value'])
                    . '</td><td class="num">' . $h((string) $a['baseline']) . '</td><td class="num">' . $h((string) $a['z_score'])
                    . '</td><td>' . $h((string) $a['direction']) . '</td><td>' . self::levelBadge((string) $a['level']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
            $html .= '<div class="note">按时间倒序列出前 ' . $h((string) count($anoms)) . ' 条，共 '
                . $h((string) (int) $agg['anomaly_total']) . ' 条。</div>';
        }

        // ---- 数据质量与缺失声明
        $missing = (int) $agg['missing'];
        $missingPct = $count > 0 ? $missing / $count * 100 : 0;
        $html .= '<h2>数据质量与缺失声明</h2><table><thead><tr><th>项目</th><th>值</th><th>说明</th></tr></thead><tbody>';
        $html .= '<tr><td>缺分钟数据场次</td><td class="num">' . $h((string) $missing) . ' / ' . $h((string) $count) . ' 场</td><td>占比 '
            . $h(number_format($missingPct, 1)) . '%，这些场次只有聚合指标、没有分钟级明细，相关曲线与分钟级校验为空</td></tr>';
        $html .= '<tr><td>数据等级分布</td><td>A ' . $h((string) ($agg['grades']['A'] ?? 0)) . ' · B ' . $h((string) ($agg['grades']['B'] ?? 0))
            . ' · C ' . $h((string) ($agg['grades']['C'] ?? 0)) . '</td><td>' . self::gradeRule() . '</td></tr>';
        $srcParts = [];
        foreach ((array) $agg['sources'] as $src => $cnt) {
            $srcParts[] = $h(source_label((string) $src)) . ' ' . $h((string) (int) $cnt) . ' 场';
        }
        $html .= '<tr><td>数据来源构成</td><td>' . ($srcParts ? implode('、', $srcParts) : '—') . '</td><td>按 live_session.source 计数</td></tr>';
        $html .= '<tr><td>未纳入统计</td><td>软删场次</td><td>所有查询均排除 deleted_at 非空的场次，口径一致</td></tr>';
        $html .= '</tbody></table>';

        // ---- 场次明细
        $html .= '<h2>场次明细</h2>';
        $listRows = array_slice($rows, 0, self::PERIOD_SESSION_LIMIT);
        $html .= '<table><thead><tr><th class="num">场次ID</th><th>开播时间</th><th>直播间</th><th class="num">时长</th>'
            . '<th class="num">峰值在线</th><th class="num">平均在线</th><th class="num">UV</th><th class="num">GMV</th>'
            . '<th class="num">订单</th><th class="num">转化率</th><th class="num">停留</th><th class="num">质量分</th>'
            . '<th>等级</th><th class="num">异常</th></tr></thead><tbody>';
        foreach ($listRows as $r) {
            $html .= '<tr><td class="num">#' . $h((string) (int) $r['id']) . '</td><td>' . $h(fmt_dt((string) $r['started_at'])) . '</td><td>'
                . $h(platform_label((string) $r['platform'])) . ' · ' . $h((string) $r['room_name']) . '</td><td class="num">'
                . $h(fmt_duration((int) $r['duration_sec'])) . '</td><td class="num">' . $h(fmt_int((int) $r['peak_online'])) . '</td><td class="num">'
                . $h(fmt_int((int) $r['avg_online'])) . '</td><td class="num">' . $h(fmt_int((int) $r['uv'])) . '</td><td class="num">'
                . $h(fmt_money((float) $r['gmv'])) . '</td><td class="num">' . $h(fmt_int((int) $r['order_count'])) . '</td><td class="num">'
                . $h(fmt_pct((float) $r['conversion_rate'])) . '</td><td class="num">' . $h(fmt_duration((int) $r['avg_stay_sec']))
                . '</td><td class="num">' . $h(number_format((float) $r['quality_score'], 1)) . '</td><td>'
                . self::gradeBadge((string) ($r['data_grade'] !== '' ? $r['data_grade'] : 'B')) . '</td><td class="num">'
                . $h(fmt_int((int) $r['anomaly_count'])) . '</td></tr>';
        }
        $html .= '</tbody></table>';
        if ($count > count($listRows)) {
            $html .= '<div class="note">明细仅列出前 ' . $h((string) self::PERIOD_SESSION_LIMIT) . ' 场（共 ' . $h((string) $count) . ' 场）。</div>';
        }

        // ---- 口径声明 + 页脚
        $html .= self::periodRuleHtml();

        $html .= self::docFoot(
            '<p>数据来源：live_session / live_room / metric_fact / anomaly_event · 区间 ' . $h($from) . ' 至 ' . $h($to)
            . ' · 直播间：' . $h($roomLabel) . '</p>'
            . '<p>' . self::gradeRule() . '</p>'
            . '<p>本报告由「直播访客行为数据挖掘与趋势研判系统」生成 · 生成时间 ' . $h(date('Y-m-d H:i'))
            . ($who !== '' ? ' · 生成人 ' . $h($who) : '') . ' · 仅含场内聚合指标，不含任何用户级个人信息。</p>'
        );
        return $html;
    }

    /** 周期报告的「口径声明」表（空区间与非空区间共用） */
    private static function periodRuleHtml(): string
    {
        return '<h2>口径声明</h2><table><thead><tr><th>口径</th><th>定义</th></tr></thead><tbody>'
            . '<tr><td>周期归属</td><td>按场次开播时间 started_at 落区间归属，跨日场次计入开播日</td></tr>'
            . '<tr><td>GMV</td><td>SUM(live_session.gmv)，按下单口径统计，未扣除退款</td></tr>'
            . '<tr><td>UV / 观看人次</td><td>UV 按场内去重后逐场累加（跨场不去重）；观看人次含重复进入</td></tr>'
            . '<tr><td>平均在线均值</td><td>先取每场 avg_online，再对场次取算术平均，场次权重相同</td></tr>'
            . '<tr><td>平均停留均值</td><td>先取每场 avg_stay_sec，再对场次取算术平均</td></tr>'
            . '<tr><td>平均转化率</td><td>先取每场 conversion_rate，再对场次取算术平均；规模加权口径见「加权转化率」</td></tr>'
            . '<tr><td>质量分均值</td><td>先取每场 quality_score，再对场次取算术平均</td></tr>'
            . '<tr><td>异常事件</td><td>清洗阶段基于滑动基线 z 分数检出，level 为 critical / warn</td></tr>'
            . '<tr><td>数据缺失</td><td>分钟级缺失不补零，缺数据的场次在质量声明中单列，不参与曲线绘制</td></tr>'
            . '<tr><td>软删数据</td><td>所有查询均过滤 deleted_at IS NULL，已软删场次不进入任何汇总</td></tr>'
            . '</tbody></table>';
    }
}

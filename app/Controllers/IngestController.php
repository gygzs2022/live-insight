<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Log;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Services\Collector\XlsxReader;
use App\Services\Import\DouyinReportParser;
use App\Services\SessionIngestor;
use App\Services\SourceSync;

/**
 * 数据接入：数据源同步 / CSV 上传 / 手工录入（模拟通道默认关闭，仅开发演示环境）
 * 所有入口最终都走 SessionIngestor::ingest(归一化载荷)
 *
 * V1.2 加固：
 * - 读/写全部 requirePerm('ingest')；任务状态与失败原因在 UI 可见（label / error_detail）
 * - 新增 /ingest/jobs 分页（20/页）与 /ingest/template 模板下载
 * - jobDetail 对 token/secret/password 等敏感串打码
 * - 手工录入反馈「有效 N 行 / 跳过 M 行」并回填旧输入；CSV 表头不匹配给出映射建议
 */
final class IngestController
{
    /** 任务状态中文文案（ingest_job 没有 label 列，统一在 PHP 派生） */
    public const STATUS_LABELS = [
        'pending' => '排队中',
        'running' => '进行中',
        'done'    => '已完成',
        'failed'  => '失败',
    ];

    /**
     * 敏感串打码（key=value 形态）。
     * 任务书给的正则是 /(token|secret|password|sign|access_key)=([^&\s]+)/i；
     * 这里把引号/括号/逗号也排除，避免把 detail 里 JSON 的收尾引号和大括号一起吃掉，
     * 使打码后的 detail 仍是可解析的 JSON。
     */
    private const SENSITIVE_RE = '/(token|secret|password|sign|access_key)=([^&\s"\'<>{}()\[\]，。、；）】]+)/i';

    /** 敏感串打码（JSON 形态 "token":"..."） */
    private const SENSITIVE_JSON_RE = '/("(?:token|secret|password|sign|access_key)"\s*:\s*")([^"]+)"/i';

    /** 手工录入表单字段（失败时整体回填） */
    private const MANUAL_FIELDS = [
        'platform', 'room_id', 'room_name', 'anchor_name', 'title', 'category',
        'started_at', 'ended_at', 'viewers_total', 'uv', 'avg_stay_sec', 'new_followers',
        'likes', 'comments', 'shares', 'order_count', 'gmv', 'gift_value', 'metrics_text',
    ];

    /** 「常见列名映射表」：运营导出的中文列名 → 系统字段 */
    public const CSV_COLUMN_MAP = [
        '分钟'     => 'minute_idx（分钟序号，建议从 0 开始）',
        '时间'     => 'ts（分钟对应时间，YYYY-MM-DD HH:MM）',
        '在线人数' => 'online_viewers',
        '进入人数' => 'entering',
        '离开人数' => 'leaving',
        '商品点击' => 'product_clicks',
        '订单数'   => 'orders',
        '成交金额' => 'gmv',
        '评论数'   => 'comments',
        '点赞数'   => 'likes',
        '分享数'   => 'shares',
        '新增关注' => 'followers_added',
    ];

    public function index(array $params): void
    {
        Auth::requirePerm('ingest');

        $jobs = Db::all('SELECT * FROM ingest_job ORDER BY id DESC LIMIT 12');
        foreach ($jobs as &$j) {
            $j = self::decorateJob($j);
        }
        unset($j);

        View::render('ingest/index', $this->buildPageData($jobs, null));
    }

    /**
     * GET /ingest/jobs —— 导入任务全量分页（20/页）。
     * 复用数据接入视图（任务卡改为全量列表 + 分页器），避免新增模板文件。
     */
    public function jobs(array $params): void
    {
        Auth::requirePerm('ingest');

        $perPage = 20;
        $page = max(1, (int) Request::query('page', 1));
        $status = (string) Request::query('status', '');
        $where = '';
        $bind = [];
        if (isset(self::STATUS_LABELS[$status])) {
            $where = ' WHERE status = ?';
            $bind[] = $status;
        }
        $total = (int) Db::value('SELECT COUNT(*) FROM ingest_job' . $where, $bind);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $jobs = Db::all(
            'SELECT * FROM ingest_job' . $where . ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $bind
        );
        foreach ($jobs as &$j) {
            $j = self::decorateJob($j);
        }
        unset($j);

        $data = $this->buildPageData($jobs, [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'per_page' => $perPage,
            'status' => $status,
        ]);
        $data['title'] = '导入任务';
        $data['crumb'] = '数据接入 / 任务明细';
        View::render('ingest/index', $data);
    }

    /** 数据接入页与导入任务页共用的视图数据 */
    private function buildPageData(array $jobs, ?array $jobsPage): array
    {
        $collectors = self::collectors();

        $sources = Db::all('SELECT * FROM data_source ORDER BY id DESC');
        $byCode = [];
        foreach ($sources as $s) {
            $s['code'] = (string) $s['type'];
            $s['label'] = (string) $s['name'];
            $byCode[$s['code']] = $s;
        }

        $channels = [];
        foreach ($collectors as $code => $c) {
            $row = $byCode[$code] ?? null;
            $enabled = $row !== null && (int) $row['enabled'] === 1;
            if ($code === 'mock' || $code === 'csv') {
                $statusLabel = '已可用';
                $tone = 'good';
            } elseif ($code === 'browser') {
                $statusLabel = $enabled ? '已启用（已授权）' : '未配置';
                $tone = $enabled ? 'good' : 'muted';
            } else {
                $statusLabel = $enabled ? '已配置' : '未配置';
                $tone = $enabled ? 'good' : 'muted';
            }
            $lastOk = $row !== null ? trim((string) ($row['last_ok_at'] ?? '')) : '';
            $lastRun = $row !== null ? trim((string) ($row['last_run_at'] ?? '')) : '';
            $channels[$code] = [
                'code' => $code,
                'label' => $code === 'browser' ? '授权导出 JSON' : (string) $c['label'],
                'description' => (string) $c['description'],
                'fields' => $c['fields'],
                'sample' => $c['sample'],
                'row' => $row,
                'enabled' => $enabled,
                'status_label' => $statusLabel,
                'status_tone' => $tone,
                'last_sync' => $lastOk !== '' ? $lastOk : $lastRun,
                'anchor' => ['mock' => '#mock', 'csv' => '#csv', 'manual' => '#manual'][$code] ?? null,
            ];
        }
        // 兜底：即使浏览器采集器类缺失，「授权导出 JSON」通道的合规说明也必须可见
        if (!isset($channels['browser'])) {
            $row = $byCode['browser'] ?? null;
            $channels['browser'] = [
                'code' => 'browser',
                'label' => '授权导出 JSON',
                'description' => '仅接收运营人工从平台后台导出的 JSON 文件，系统不发起任何抓取。',
                'fields' => [],
                'sample' => [],
                'row' => $row,
                'enabled' => $row !== null && (int) $row['enabled'] === 1,
                'status_label' => ($row !== null && (int) $row['enabled'] === 1) ? '已启用（已授权）' : '未配置',
                'status_tone' => ($row !== null && (int) $row['enabled'] === 1) ? 'good' : 'muted',
                'last_sync' => '',
                'anchor' => null,
            ];
        }

        $rooms = Db::all(
            'SELECT r.id, r.platform, r.room_id, r.room_name, r.anchor_name,'
            . ' (SELECT MAX(s.started_at) FROM live_session s WHERE s.room_id = r.id AND s.deleted_at IS NULL) AS last_session_at,'
            . ' (SELECT s.data_grade FROM live_session s WHERE s.room_id = r.id AND s.deleted_at IS NULL'
            . '  ORDER BY s.started_at DESC, s.id DESC LIMIT 1) AS data_grade'
            . ' FROM live_room r ORDER BY r.id DESC LIMIT 60'
        );

        // 表头不匹配提示 / 手工录入失败回填（读一次即清，避免到处重复出现）
        $csvHeaders = Session::get('csv_headers', []);
        $csvHeaders = is_array($csvHeaders) ? array_values(array_filter(array_map('strval', $csvHeaders), static fn($v) => $v !== '')) : [];
        if ($csvHeaders !== []) {
            Session::forget('csv_headers');
        }
        $old = Session::get('ingest_old', []);
        $old = is_array($old) ? $old : [];
        if ($old !== []) {
            Session::forget('ingest_old');
        }

        return [
            'title' => '数据接入',
            'crumb' => '采集 / 导入 / 校验',
            'collectors' => $collectors,
            'channels' => $channels,
            'sources' => $sources,
            'jobs' => $jobs,
            'jobsPage' => $jobsPage,
            // 兼容任务书约定的 $data 键名（total / page / pages / stats）
            'total' => $jobsPage['total'] ?? count($jobs),
            'page' => $jobsPage['page'] ?? 1,
            'pages' => $jobsPage['pages'] ?? 1,
            'rooms' => $rooms,
            'netSources' => SourceSync::enabledNetworkSources(),
            'csvHeaders' => $csvHeaders,
            'csvColumnMap' => self::CSV_COLUMN_MAP,
            'old' => $old,
            'jobStatusLabels' => self::STATUS_LABELS,
            'stats' => [
                'sessions' => (int) Db::value('SELECT COUNT(*) FROM live_session'),
                'facts' => (int) Db::value('SELECT COUNT(*) FROM metric_fact'),
                'last_job' => $jobs[0] ?? null,
                'job_counts' => self::jobStats(),
            ],
            // layout.php 只渲染 $flashes，而当前没有任何地方注入它 —— 这里显式带上，
            // 否则本页所有 Session::flash 提示都不可见。
            'flashes' => flashes(),
        ];
    }

    /** 已实现且可用的采集器（按 Collector 接口反射发现，避免硬编码） */
    public static function collectors(): array
    {
        $out = [];
        foreach (glob(APP_PATH . '/Services/Collector/*Collector.php') ?: [] as $file) {
            $code = basename($file, '.php');
            $class = 'App\\Services\\Collector\\' . $code;
            if (!class_exists($class) || !interface_exists('App\\Services\\Collector\\Collector')) {
                continue;
            }
            $ref = new \ReflectionClass($class);
            if (!$ref->implementsInterface('App\\Services\\Collector\\Collector') || $ref->isAbstract()) {
                continue;
            }
            // 模拟通道默认不进生产界面（config('collect.enable_mock') 可临时放开）
            if ($class === 'App\\Services\\Collector\\MockCollector' && !\App\Services\Collector\MockCollector::enabled()) {
                continue;
            }
            try {
                $key = (string) $class::code();
                $fields = $class::configFields();
                // 统一 options 形态为 ['value' => 'label']（部分采集器用 [['value'=>..,'label'=>..]]）
                foreach ($fields as &$f) {
                    $opts = $f['options'] ?? null;
                    if (!is_array($opts) || $opts === []) {
                        $f['options'] = [];
                        continue;
                    }
                    $first = reset($opts);
                    if (is_array($first)) {
                        $map = [];
                        foreach ($opts as $o) {
                            $val = (string) ($o['value'] ?? $o['key'] ?? '');
                            $map[$val] = (string) ($o['label'] ?? $o['name'] ?? $val);
                        }
                        $f['options'] = $map;
                    } else {
                        $f['options'] = array_map('strval', $opts);
                    }
                }
                unset($f);
                $out[$key] = [
                    'code' => $key,
                    'class' => $class,
                    'label' => (string) $class::label(),
                    'description' => (string) $class::description(),
                    'fields' => $fields,
                    'sample' => $class::sampleConfig(),
                ];
            } catch (\Throwable $e) {
                Log::warn('collector load failed: ' . $class . ' ' . $e->getMessage());
            }
        }
        // 抖店订单归因：不是 Collector（不产出场次载荷），但同样需要凭据配置与自检卡片
        if (class_exists('App\\Services\\Shop\\DouyinShopChannel')) {
            $shop = \App\Services\Shop\DouyinShopChannel::meta();
            if (!isset($out[$shop['code']])) {
                $out[$shop['code']] = $shop;
            }
        }

        $order = ['mock' => 0, 'csv' => 1, 'douyin_api' => 2, 'kuaishou_api' => 3, 'douyin_shop' => 4, 'browser' => 9];
        uksort($out, static fn($a, $b) => ($order[$a] ?? 5) <=> ($order[$b] ?? 5));
        return $out;
    }

    /** 任务状态中文文案 */
    public static function jobStatusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? ($status !== '' ? $status : '未知');
    }

    /** 采集通道文案（browser 在本系统统一叫「授权导出 JSON」） */
    public static function sourceText(string $code): string
    {
        if ($code === 'browser') {
            return '授权导出 JSON';
        }
        return source_label($code);
    }

    /** 敏感串打码：token/secret/password/sign/access_key 的取值一律替换为 *** */
    public static function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }
        $out = (string) preg_replace(self::SENSITIVE_RE, '$1=***', $text);
        $out = (string) preg_replace(self::SENSITIVE_JSON_RE, '$1***', $out);
        return $out;
    }

    /** 给 ingest_job 行补 label / error_detail / 耗时等派生字段（表里没有这些列） */
    public static function decorateJob(array $job): array
    {
        $status = (string) ($job['status'] ?? '');
        $detail = json_decode((string) ($job['detail'] ?? ''), true);
        if (!is_array($detail)) {
            $detail = [];
        }
        $errors = [];
        foreach ((array) ($detail['errors'] ?? []) as $line) {
            if (is_string($line) && trim($line) !== '') {
                $errors[] = self::redact($line);
            }
        }
        $message = self::redact((string) ($job['message'] ?? ''));
        $errorDetail = '';
        if ($errors !== []) {
            $errorDetail = implode("\n", array_slice($errors, 0, 5));
        } elseif ($status === 'failed') {
            $errorDetail = $message !== '' ? $message : '任务失败，未记录详细原因';
        }

        $elapsedMs = (int) ($detail['elapsed_ms'] ?? 0);
        $job['label'] = self::jobStatusLabel($status);
        $job['status_tone'] = $status === 'done' ? 'good' : ($status === 'failed' ? 'bad' : ($status === 'running' ? 'info' : 'muted'));
        $job['message'] = $message;
        $job['error_detail'] = $errorDetail;
        $job['error_count'] = (int) ($detail['error_count'] ?? count($errors));
        $job['elapsed_ms'] = $elapsedMs;
        $job['elapsed_text'] = $elapsedMs > 0 ? number_format($elapsedMs / 1000, 1) . ' 秒' : '—';
        $job['source_label'] = self::sourceText((string) ($job['source'] ?? ''));
        $job['detail'] = self::redact((string) ($job['detail'] ?? ''));
        // 纯场次级导入（如抖音整场报表）没有分钟行，显示 0/0 会让人以为解析失败
        $rowsTotal = (int) ($job['rows_total'] ?? 0);
        $job['rows_text'] = ($rowsTotal === 0 && (int) ($job['session_id'] ?? 0) > 0)
            ? '场次级'
            : fmt_int((int) ($job['rows_ok'] ?? 0)) . '/' . fmt_int($rowsTotal);
        return $job;
    }

    /** 各状态任务计数 */
    private static function jobStats(): array
    {
        $out = ['pending' => 0, 'running' => 0, 'done' => 0, 'failed' => 0, 'total' => 0];
        try {
            foreach (Db::all('SELECT status, COUNT(*) AS c FROM ingest_job GROUP BY status') as $row) {
                $key = (string) $row['status'];
                $out[$key] = (int) $row['c'];
                $out['total'] += (int) $row['c'];
            }
        } catch (\Throwable $e) {
            Log::warn('job stats failed: ' . $e->getMessage());
        }
        return $out;
    }

    /** POST /ingest/mock —— 生成一场演示数据（默认关闭，仅供开发/演示环境） */
    public function mock(array $params): void
    {
        Auth::requirePerm('ingest');
        if (!\App\Services\Collector\MockCollector::enabled()) {
            Session::flash('error', '模拟通道已关闭。生产系统只接受平台官方接口、授权导出文件与 CSV/手工录入的数据。');
            Response::redirect(url('/ingest'));
            return;
        }
        $collector = self::collectors()['mock'] ?? null;
        if (!$collector) {
            Session::flash('error', '模拟采集器未就绪');
            Response::redirect(url('/ingest'));
            return;
        }
        $cfg = $collector['sample'];
        foreach ($collector['fields'] as $f) {
            $k = (string) $f['key'];
            $v = Request::input($k, null);
            if ($v !== null && $v !== '') {
                $cfg[$k] = $v;
            }
        }
        if (empty($cfg['room_id'])) {
            $cfg['room_id'] = 'demo-room-' . substr((string) microtime(true), -6);
        }
        try {
            $payload = $collector['class']::collect($cfg);
            $res = SessionIngestor::ingest($payload, 'mock', ['note' => '模拟生成', 'user_id' => Auth::id()]);
            Audit::log('ingest.mock', 'session', (string) ($res['session_id'] ?? ''), ['rows' => $res['rows'] ?? 0]);
            Session::flash('success', (string) ($res['message'] ?? '导入成功'));
            Response::redirect(url('/sessions/' . (int) $res['session_id']));
        } catch (\Throwable $e) {
            Log::error('mock ingest failed: ' . $e->getMessage());
            Session::flash('error', '生成失败：' . $e->getMessage());
            Response::redirect(url('/ingest'));
        }
    }

    /** GET /ingest/template —— 下载 3 行示例 CSV（UTF-8 with BOM，Excel 直接可打开） */
    public function template(array $params): void
    {
        Auth::requirePerm('ingest');

        $class = 'App\\Services\\Collector\\CsvCollector';
        $csv = '';
        if (class_exists($class) && method_exists($class, 'template')) {
            try {
                $csv = (string) $class::template();
            } catch (\Throwable $e) {
                Log::warn('csv template failed: ' . $e->getMessage());
            }
        }
        if (trim($csv) === '') {
            $csv = "分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注\n"
                . "0,2026-11-10 20:00:00,1820,120,40,18,1,68.00,6,32,2,3\n"
                . "1,2026-11-10 20:01:00,1904,150,52,25,2,129.00,9,41,3,4\n"
                . "2,2026-11-10 20:02:00,1878,96,74,15,1,66.00,5,28,1,2\n";
        }

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="ingest-template.csv"; filename*=UTF-8\'\'' . rawurlencode('数据接入模板.csv'));
        header('X-Content-Type-Options: nosniff');
        echo "\xEF\xBB\xBF" . $csv;
        exit;
    }

    /** POST /ingest/csv —— 上传 CSV（格式见 docs/DATA-SOURCES.md） */
    /**
     * 处理已经落盘的 .xlsx：
     *  1) 抖音后台「直播间详情页 → 整场数据下载」报表（多工作表）→ DouyinReportParser 组装场次级载荷；
     *  2) 其它表格型 xlsx → 取行数最多的工作表转 TSV，复用 CsvCollector 的中文列名映射。
     * 两条路最终都走 SessionIngestor::ingest()，与 CSV/粘贴通道同一套入库逻辑。
     */
    private function ingestXlsxFile(string $target, string $origName): void
    {
        if (DouyinReportParser::supports($target)) {
            try {
                $parsed = DouyinReportParser::parse($target, [
                    'room_id'     => trim((string) Request::input('room_id', '')),
                    'room_name'   => trim((string) Request::input('room_name', '')),
                    'anchor_name' => trim((string) Request::input('anchor_name', '')),
                    'title'       => trim((string) Request::input('title', '')),
                    'platform'    => (string) Request::input('platform', 'douyin'),
                ]);
            } catch (\Throwable $e) {
                Log::warn('xlsx report parse failed: ' . $e->getMessage(), ['file' => basename($target)]);
                Session::flash('error', '抖音报表解析失败：' . $e->getMessage());
                Response::redirect(url('/ingest#csv'));
                return;
            }

            try {
                $res = SessionIngestor::ingest($parsed['payload'], 'csv', [
                    'note'    => 'XLSX 报表导入（抖音整场数据）',
                    'user_id' => Auth::id(),
                    'file'    => basename($target),
                ]);
            } catch (\Throwable $e) {
                Log::error('xlsx report ingest failed: ' . $e->getMessage(), ['file' => basename($target)]);
                Session::flash('error', '入库失败：' . $e->getMessage());
                Response::redirect(url('/ingest#csv'));
                return;
            }

            Audit::log('ingest.xlsx', 'session', (string) ($res['session_id'] ?? ''), [
                'file'   => basename($target),
                'sheets' => implode('/', $parsed['sheet_used']),
            ]);
            foreach ($parsed['warnings'] as $warning) {
                Session::flash('warn', $warning);
            }
            Session::flash(
                'success',
                '已导入抖音后台报表《' . $origName . '》' . (string) ($res['message'] ?? '导入成功')
            );
            Response::redirect(url('/sessions/' . (int) $res['session_id']));
            return;
        }

        // ---- 其它 xlsx：转 TSV 复用 CSV 解析
        try {
            $reader = new XlsxReader($target);
            try {
                $sheet = $reader->widestSheet();
                if ($sheet === null) {
                    throw new \RuntimeException('工作簿里没有找到可用的数据表');
                }
                $tsv = $reader->toTsv($sheet);
            } finally {
                $reader->close();
            }
            if (trim($tsv) === '') {
                throw new \RuntimeException('工作表「' . $sheet . '」是空的');
            }
        } catch (\Throwable $e) {
            Log::warn('xlsx convert failed: ' . $e->getMessage(), ['file' => basename($target)]);
            Session::flash('error', '读取 Excel 失败：' . $e->getMessage());
            Response::redirect(url('/ingest#csv'));
            return;
        }

        $collector = self::collectors()['csv'] ?? null;
        if ($collector === null) {
            Session::flash('error', 'CSV 解析器未就绪，请改用「手工录入」或到「数据源」页配置官方接口');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        $cfg = ['content' => $tsv, 'delimiter' => 'auto', 'encoding' => 'auto', 'on_error' => 'skip'];
        foreach (['platform', 'room_id', 'room_name', 'anchor_name', 'title', 'started_at'] as $key) {
            $value = Request::input($key, null);
            if ($value !== null && $value !== '') {
                $cfg[$key] = $value;
            }
        }
        try {
            $payload = $collector['class']::collect($cfg);
        } catch (\Throwable $e) {
            Log::warn('xlsx table parse failed: ' . $e->getMessage(), ['file' => basename($target)]);
            $message = $e->getMessage();
            if (strpos($message, '未识别到任何可用表头') !== false) {
                Session::flash(
                    'error',
                    'Excel 表头无法识别（工作表「' . $sheet . '」）。请把首行表头改成系统列名（分钟/时间/在线人数…），'
                    . '或先把该表导出成 CSV 再上传。'
                );
            } else {
                Session::flash('error', 'Excel 解析失败：' . $message);
            }
            Response::redirect(url('/ingest#csv'));
            return;
        }

        try {
            $res = SessionIngestor::ingest($payload, 'csv', [
                'note'    => 'XLSX 表格导入（工作表：' . ($sheet ?? '') . '）',
                'user_id' => Auth::id(),
                'file'    => basename($target),
            ]);
        } catch (\Throwable $e) {
            Log::error('xlsx table ingest failed: ' . $e->getMessage(), ['file' => basename($target)]);
            Session::flash('error', '入库失败：' . $e->getMessage());
            Response::redirect(url('/ingest#csv'));
            return;
        }

        Audit::log('ingest.xlsx', 'session', (string) ($res['session_id'] ?? ''), [
            'file'  => basename($target),
            'sheet' => (string) ($sheet ?? ''),
        ]);
        Session::flash('success', (string) ($res['message'] ?? '导入成功') . '（来自 Excel 工作表「' . ($sheet ?? '') . '」）');
        Response::redirect(url('/sessions/' . (int) $res['session_id']));
    }

    public function uploadCsv(array $params): void
    {
        Auth::requirePerm('ingest');
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            Session::flash('error', '请选择要上传的 CSV 文件（上传失败代码：' . (int) ($file['error'] ?? -1) . '）');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        if (($file['size'] ?? 0) > 8 * 1024 * 1024) {
            Session::flash('error', '文件过大（上限 8MB），请按场次拆分后再上传');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        $origName = (string) ($file['name'] ?? '');
        if (!preg_match('/\.(csv|txt|xlsx|xls)$/i', $origName, $extMatch)) {
            Session::flash('error', '仅支持 .csv / .txt / .xlsx 文件');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        $ext = strtolower($extMatch[1]);
        if ($ext === 'xls') {
            Session::flash(
                'error',
                '暂不支持 .xls（Excel 97-2003 旧格式）。请在 Excel 里「另存为 .xlsx」或「CSV UTF-8」后重新上传。'
            );
            Response::redirect(url('/ingest#csv'));
            return;
        }
        $tmpName = (string) ($file['tmp_name'] ?? '');
        $isXlsx = $ext === 'xlsx';
        if ($isXlsx) {
            if (!XlsxReader::looksLikeXlsx($tmpName)) {
                Session::flash('error', '这个 .xlsx 打不开：可能不是 Excel 文件，或文件已损坏、被加密。请重新导出后再试。');
                Response::redirect(url('/ingest#csv'));
                return;
            }
        } else {
            $mime = self::detectMime($tmpName);
            if ($mime !== '' && stripos($mime, 'text/') !== 0 && !in_array($mime, ['application/csv', 'application/vnd.ms-excel'], true)) {
                Session::flash('error', '文件类型校验未通过（检测到 ' . $mime . '）：请上传纯文本 CSV（Excel 请「另存为 CSV UTF-8」或直接上传 .xlsx）');
                Response::redirect(url('/ingest#csv'));
                return;
            }
        }

        $dir = STORAGE_PATH . '/imports';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            Session::flash('error', '无法创建导入目录');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        $target = $dir . '/' . ($isXlsx ? 'xlsx' : 'csv') . '-' . date('Ymd-His') . '-'
            . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . $ext;
        if (!move_uploaded_file($tmpName, $target)) {
            Session::flash('error', '保存上传文件失败，请检查 storage 目录权限');
            Response::redirect(url('/ingest#csv'));
            return;
        }

        if ($isXlsx) {
            $this->ingestXlsxFile($target, $origName);
            return;
        }

        $collector = self::collectors()['csv'] ?? null;
        if (!$collector) {
            Session::flash('error', 'CSV 采集器未就绪，请改用「手工录入」或到「数据源」页配置官方接口');
            Response::redirect(url('/ingest#csv'));
            return;
        }
        // 只继承「结构性默认值」，不继承 sampleConfig 里的示例身份字段
        // （room-001 / 四季青女装旗舰店 这类占位值会盖掉文件里的真实直播间）
        $cfg = [];
        foreach (['encoding', 'delimiter', 'on_error'] as $k) {
            if (isset($collector['sample'][$k])) {
                $cfg[$k] = $collector['sample'][$k];
            }
        }
        foreach ($collector['fields'] as $f) {
            $k = (string) $f['key'];
            $v = Request::input($k, null);
            if ($v !== null && $v !== '') {
                $cfg[$k] = $v;
            }
        }
        // 文件路径交给采集器：优先 key 含 file/path 的字段
        $assigned = false;
        foreach (['file', 'filepath', 'file_path', 'csv_file', 'path'] as $k) {
            if (array_key_exists($k, $cfg) || array_key_exists($k, $collector['sample'])) {
                $cfg[$k] = $target;
                $assigned = true;
                break;
            }
        }
        if (!$assigned) {
            $cfg['file'] = $target;
            $cfg['path'] = $target;
        }
        try {
            $payload = $collector['class']::collect($cfg);
        } catch (\Throwable $e) {
            Log::error('csv parse failed: ' . $e->getMessage(), ['file' => $target]);
            $message = $e->getMessage();
            if (strpos($message, '未识别到任何可用表头') !== false) {
                // 表头兜底：把首行表头留在 Session 里，页面上给出「中文列名 → 系统字段」映射建议
                $cells = self::readCsvHeader($target);
                if ($cells !== []) {
                    Session::set('csv_headers', $cells);
                }
                Session::flash('error', 'CSV 表头无法识别，本次未入库。请把首行表头改成系统列名（分钟/时间/在线人数…），'
                    . '或直接下载模板后按模板填写；映射见下方「常见列名映射表」。');
            } else {
                Session::flash('error', 'CSV 解析失败：' . $message);
            }
            Response::redirect(url('/ingest#csv'));
            return;
        }

        Session::forget('csv_headers');

        try {
            $res = SessionIngestor::ingest($payload, 'csv', ['note' => 'CSV 上传', 'user_id' => Auth::id(), 'file' => basename($target)]);
            Audit::log('ingest.csv', 'session', (string) ($res['session_id'] ?? ''), ['rows' => $res['rows'] ?? 0, 'file' => basename($target)]);
            Session::flash('success', (string) ($res['message'] ?? '导入成功') . '（文件已归档：' . basename($target) . '）');
            Response::redirect(url('/sessions/' . (int) $res['session_id']));
        } catch (\Throwable $e) {
            Log::error('csv ingest failed: ' . $e->getMessage(), ['file' => $target]);
            Session::flash('error', '入库失败：' . $e->getMessage());
            Response::redirect(url('/ingest#csv'));
        }
    }

    /** POST /ingest/manual —— 手工录入（场次级 + 可选的分钟级） */
    /**
     * POST /ingest/paste —— 把页面表格（抖店罗盘 / 快手小店数据 / 后台报表页）复制粘贴后导入。
     *
     * 边界说明（重要）：系统**不访问任何页面、不发起抓取**。这里的数据完全来自使用者
     * 在自己浏览器里手工"选中表格 → 复制"的内容，等价于把导出的文件内容粘贴进来。
     * 解析复用 CsvCollector（TSV/CSV/带中文表头均可），所以列名映射与 CSV 通道一致。
     */
    public function paste(array $params): void
    {
        Auth::requirePerm('ingest');

        $text = (string) Request::input('table_text', '');
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            Session::flash('error', '请在页面里选中含表头的整块表格复制，再粘贴到输入框');
            Response::redirect(url('/ingest#paste'));
            return;
        }
        if (strlen($text) > 512 * 1024) {
            Session::flash('error', '粘贴内容过大（上限 512KB），请按场次/按小时分批粘贴');
            Response::redirect(url('/ingest#paste'));
            return;
        }
        if (substr_count($text, "\n") < 1) {
            Session::flash('error', '至少需要「表头 + 1 行数据」。如果只复制到一行，请重新全选整块表格再复制');
            Response::redirect(url('/ingest#paste'));
            return;
        }

        $collector = self::collectors()['csv'] ?? null;
        if (!$collector) {
            Session::flash('error', '表格解析器未就绪（CSV 采集器缺失），请改用「手工录入」或使用 CSV 上传');
            Response::redirect(url('/ingest#paste'));
            return;
        }

        $cfg = [
            'content'   => $text,
            'delimiter' => 'auto',
            'encoding'  => 'auto',
            'on_error'  => 'skip',
        ];
        foreach (['platform', 'room_id', 'room_name', 'anchor_name', 'title'] as $k) {
            $v = trim((string) Request::input($k, ''));
            if ($v !== '') {
                $cfg[$k] = $v;
            }
        }
        if (($cfg['platform'] ?? '') === '') {
            unset($cfg['platform']);
        }
        $startedRaw = trim((string) Request::input('started_at', ''));
        if ($startedRaw !== '') {
            $started = self::normalizeLocalDt($startedRaw);
            if ($started === '') {
                Session::flash('error', '开播时间格式不正确：请填 YYYY-MM-DD HH:MM（例如 2026-11-15 20:00）');
                Response::redirect(url('/ingest#paste'));
                return;
            }
            $cfg['started_at'] = $started;
        }

        try {
            $payload = $collector['class']::collect($cfg);
        } catch (\Throwable $e) {
            Log::error('paste parse failed: ' . $e->getMessage());
            $message = $e->getMessage();
            if (strpos($message, '未识别到任何可用表头') !== false) {
                $firstLine = (string) strtok($text, "\n");
                $cells = preg_split('/\t+|\|+|\s{2,}/u', $firstLine) ?: [];
                $cells = array_values(array_filter(array_map('trim', $cells), static fn($v) => $v !== ''));
                if ($cells !== []) {
                    Session::set('csv_headers', $cells);
                }
                Session::flash('error', '表头无法识别，本次未入库。请把列名改成系统能识别的写法（在线人数 / 进入人数 / 成交金额 / 订单数…），'
                    . '或直接下载 CSV 模板对照；映射见下方「常见列名映射表」。');
            } else {
                Session::flash('error', '粘贴内容解析失败：' . $message);
            }
            Response::redirect(url('/ingest#paste'));
            return;
        }

        Session::forget('csv_headers');

        try {
            $res = SessionIngestor::ingest($payload, 'csv', ['note' => '粘贴表格导入', 'user_id' => Auth::id()]);
            Audit::log('ingest.paste', 'session', (string) ($res['session_id'] ?? ''), ['rows' => $res['rows'] ?? 0]);
            Session::flash('success', (string) ($res['message'] ?? '导入成功'));
            Response::redirect(url('/sessions/' . (int) $res['session_id']));
        } catch (\Throwable $e) {
            Log::error('paste ingest failed: ' . $e->getMessage());
            Session::flash('error', '入库失败：' . $e->getMessage());
            Response::redirect(url('/ingest#paste'));
        }
    }

    public function manual(array $params): void
    {
        Auth::requirePerm('ingest');

        $raw = [];
        foreach (self::MANUAL_FIELDS as $k) {
            $raw[$k] = Request::string($k);
        }
        if (!in_array($raw['platform'], ['douyin', 'kuaishou'], true)) {
            $raw['platform'] = 'douyin';
        }

        $startedAt = self::normalizeLocalDt($raw['started_at']);
        if ($raw['room_id'] === '' || $startedAt === '') {
            Session::set('ingest_old', $raw);
            Session::flash('error', '直播间 ID 与开播时间为必填，已保留你填写的内容');
            Response::redirect(url('/ingest#manual'));
            return;
        }

        $parsed = self::parseManualMetrics($raw['metrics_text']);
        if ($parsed['total'] > 0 && $parsed['valid'] === 0) {
            Session::set('ingest_old', $raw);
            Session::flash('error', '分钟明细 ' . $parsed['total'] . ' 行全部无法解析，已保留你填写的内容。原因：'
                . implode('；', array_slice($parsed['reasons'], 0, 5)));
            Response::redirect(url('/ingest#manual'));
            return;
        }

        $metrics = $parsed['rows'];
        $endedAt = self::normalizeLocalDt($raw['ended_at']);
        if ($endedAt === '' && $metrics !== []) {
            $endedAt = $startedAt;
        }

        $payload = [
            'room' => [
                'platform' => $raw['platform'],
                'room_id' => $raw['room_id'],
                'room_name' => $raw['room_name'] !== '' ? $raw['room_name'] : $raw['room_id'],
                'anchor_name' => $raw['anchor_name'],
                'category' => $raw['category'],
            ],
            'session' => [
                'title' => $raw['title'],
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'viewers_total' => (int) $raw['viewers_total'],
                'uv' => (int) $raw['uv'],
                'avg_stay_sec' => (int) $raw['avg_stay_sec'],
                'new_followers' => (int) $raw['new_followers'],
                'likes' => (int) $raw['likes'],
                'comments' => (int) $raw['comments'],
                'shares' => (int) $raw['shares'],
                'gift_value' => (float) $raw['gift_value'],
                'order_count' => (int) $raw['order_count'],
                'gmv' => (float) $raw['gmv'],
                'source' => 'manual',
                'source_ref' => 'manual:' . (Auth::user()['username'] ?? ''),
            ],
            'metrics' => $metrics,
        ];

        try {
            $res = SessionIngestor::ingest($payload, 'manual', ['note' => '手工录入', 'user_id' => Auth::id()]);
            Session::forget('ingest_old');
            Audit::log('ingest.manual', 'session', (string) ($res['session_id'] ?? ''), [
                'rows' => $res['rows'] ?? 0,
                'minutes_ok' => $parsed['valid'],
                'minutes_skipped' => $parsed['skipped'],
            ]);
            Session::flash('success', (string) ($res['message'] ?? '录入成功'));
            if ($parsed['total'] > 0) {
                Session::flash(
                    $parsed['skipped'] > 0 ? 'warn' : 'info',
                    '分钟明细：有效 ' . $parsed['valid'] . ' 行，跳过 ' . $parsed['skipped'] . ' 行'
                    . ($parsed['skipped'] > 0 ? '（' . implode('；', array_slice($parsed['reasons'], 0, 5)) . '）' : '')
                );
            }
            Response::redirect(url('/sessions/' . (int) $res['session_id']));
        } catch (\Throwable $e) {
            Log::error('manual ingest failed: ' . $e->getMessage());
            Session::set('ingest_old', $raw);
            Session::flash('error', '录入失败：' . $e->getMessage() . '（已保留你填写的内容）');
            Response::redirect(url('/ingest#manual'));
        }
    }

    /** POST /ingest/run —— 用已保存的数据源同步 */
    public function runSource(array $params): void
    {
        Auth::requirePerm('ingest');
        $id = (int) Request::input('source_id', 0);
        $source = $id > 0 ? Db::one('SELECT * FROM data_source WHERE id = ?', [$id]) : null;
        if (!$source) {
            Session::flash('error', '数据源不存在');
            Response::redirect(url('/ingest'));
            return;
        }

        $r = SourceSync::syncSource($source);
        if ($r['ok']) {
            Session::flash('success', '同步完成：' . $r['message']);
            Response::redirect(url('/sessions/' . (int) $r['session_id']));
            return;
        }
        Session::flash('error', '同步失败：' . $r['error']);
        Response::redirect(url('/ingest'));
    }

    /** POST /ingest/sync-all —— 一键同步所有已启用的官方接口通道 */
    public function syncAll(array $params): void
    {
        Auth::requirePerm('ingest');
        $res = SourceSync::syncAll();

        if ($res['total'] === 0) {
            Session::flash('warn', '没有已启用的官方接口数据源。请先到「数据源」页填写抖音/快手凭据并启用。');
            Response::redirect(url('/ingest'));
            return;
        }
        $parts = [];
        foreach ($res['results'] as $r) {
            $tag = $r['ok'] ? '✔' : '✘';
            $parts[] = $tag . ' ' . $r['label'] . ($r['ok'] ? '（' . num_short($r['rows']) . ' 行）' : '（' . mb_substr((string) $r['error'], 0, 80) . '）');
        }
        $msg = sprintf('同步 %d 个数据源：成功 %d，失败 %d；共写入 %s 行。', $res['total'], $res['success'], $res['failed'], num_short($res['rows']));
        Session::flash($res['failed'] === 0 ? 'success' : 'warn', $msg . ' ' . implode('；', $parts));
        Response::redirect(url('/ingest'));
    }

    /** GET /ingest/job/{id} —— 任务轮询（敏感串已打码） */
    public function jobDetail(array $params): void
    {
        Auth::requirePerm('ingest');
        $job = Db::one('SELECT * FROM ingest_job WHERE id = ?', [(int) ($params['id'] ?? 0)]);
        if (!$job) {
            self::jsonOut(['ok' => false, 'error' => '任务不存在'], 404);
            return;
        }
        self::jsonOut(['ok' => true, 'job' => self::decorateJob($job)]);
    }

    // ---------------------------------------------------------------- 内部工具

    /** JSON 输出：统一 JSON_UNESCAPED_UNICODE|JSON_HEX_TAG（Response::json 不含 HEX_TAG） */
    private static function jsonOut(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        exit;
    }

    /** datetime-local（2026-11-15T20:00）→ 数据库格式 */
    private static function normalizeLocalDt(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $value = str_replace('T', ' ', $value);
        if (strlen($value) === 16) {
            $value .= ':00';
        }
        return $value;
    }

    /**
     * 解析手工录入的分钟级文本。
     * 标准 12 列：分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注
     * 兼容 10 列旧格式（在线,进入,离开,点击,下单,GMV,评论,点赞,分享,新增关注），分钟序号自动递增。
     *
     * @return array{rows:array<int,array<string,mixed>>,valid:int,skipped:int,reasons:array<int,string>,total:int}
     */
    private static function parseManualMetrics(string $text): array
    {
        $out = ['rows' => [], 'valid' => 0, 'skipped' => 0, 'reasons' => [], 'total' => 0];
        if (trim($text) === '') {
            return $out;
        }
        $lines = preg_split('/\R/u', $text) ?: [];
        $seen = [];
        $autoIdx = 0;
        $lineNo = 0;

        foreach ($lines as $line) {
            $lineNo++;
            $line = trim($line);
            if ($line === '' || preg_match('/^(\/\/|#)/', $line)) {
                continue;
            }
            $out['total']++;
            $cols = array_map('trim', preg_split('/[,，\t;]+/u', $line) ?: []);
            $reason = null;
            $row = null;

            $legacy = count($cols) === 10 && !self::looksLikeDateTime($cols[1]);
            if (count($cols) < 3) {
                $reason = '第 ' . $lineNo . ' 行：列数不足（至少 分钟,时间,在线人数 3 列）';
            } elseif ($legacy) {
                $nums = self::numericCols($cols, 10);
                if ($nums === null) {
                    $reason = '第 ' . $lineNo . ' 行：存在非数字或负数指标值';
                } else {
                    $row = self::manualRow($autoIdx++, '', $nums);
                }
            } elseif (!is_numeric($cols[0])) {
                $reason = '第 ' . $lineNo . ' 行：首列「分钟」不是数字（' . mb_substr($cols[0], 0, 12) . '）';
            } elseif (!self::looksLikeDateTime($cols[1])) {
                $reason = '第 ' . $lineNo . ' 行：第 2 列「时间」应为 YYYY-MM-DD HH:MM（当前：' . mb_substr($cols[1], 0, 16) . '）';
            } elseif ((int) $cols[0] < 0 || (int) $cols[0] >= SessionIngestor::MAX_MINUTES) {
                $reason = '第 ' . $lineNo . ' 行：分钟序号超出范围 0~' . (SessionIngestor::MAX_MINUTES - 1);
            } elseif (isset($seen[(int) $cols[0]])) {
                $reason = '第 ' . $lineNo . ' 行：分钟序号 ' . (int) $cols[0] . ' 重复';
            } else {
                $nums = self::numericCols(array_slice($cols, 2), 10);
                if ($nums === null) {
                    $reason = '第 ' . $lineNo . ' 行：存在非数字或负数指标值';
                } else {
                    $row = self::manualRow((int) $cols[0], $cols[1], $nums);
                }
            }

            if ($row === null) {
                $out['skipped']++;
                if (count($out['reasons']) < 8) {
                    $out['reasons'][] = (string) $reason;
                }
                continue;
            }
            $seen[(int) $row['minute_idx']] = true;
            $out['rows'][] = $row;
            $out['valid']++;
        }

        return $out;
    }

    /** 10 个指标列 → 数值数组；存在非数字时返回 null */
    private static function numericCols(array $cols, int $count): ?array
    {
        $nums = [];
        for ($i = 0; $i < $count; $i++) {
            $v = isset($cols[$i]) ? trim((string) $cols[$i]) : '';
            if ($v === '') {
                $nums[] = 0.0;
                continue;
            }
            if (!is_numeric($v)) {
                return null;
            }
            $nums[] = (float) $v;
        }
        foreach ($nums as $n) {
            if ($n < 0) {
                return null;
            }
        }
        return $nums;
    }

    /** 组装一行 minute 数据（列序：在线,进入,离开,点击,下单,GMV,评论,点赞,分享,新增关注） */
    private static function manualRow(int $idx, string $ts, array $nums): array
    {
        return [
            'minute_idx' => $idx,
            'ts' => $ts,
            'online_viewers' => (int) $nums[0],
            'entering' => (int) $nums[1],
            'leaving' => (int) $nums[2],
            'product_clicks' => (int) $nums[3],
            'orders' => (int) $nums[4],
            'gmv' => round((float) $nums[5], 2),
            'comments' => (int) $nums[6],
            'likes' => (int) $nums[7],
            'shares' => (int) $nums[8],
            'followers_added' => (int) $nums[9],
        ];
    }

    private static function looksLikeDateTime(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{1,2}-\d{1,2}([ T]\d{1,2}:\d{2}(:\d{2})?)?$/', trim($value));
    }

    /** 读 CSV 文件首行表头（自动去 BOM、UTF-8/GBK 转换、分隔符猜测） */
    private static function readCsvHeader(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }
        $raw = (string) fread($fh, 8192);
        fclose($fh);
        if ($raw === '') {
            return [];
        }
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8') && function_exists('mb_convert_encoding')) {
            $raw = (string) mb_convert_encoding($raw, 'UTF-8', 'GB18030');
        }
        $first = '';
        foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }
        if ($first === '') {
            return [];
        }
        $best = ',';
        $bestCount = -1;
        foreach ([',', "\t", ';', '|'] as $delim) {
            $n = substr_count($first, $delim);
            if ($n > $bestCount) {
                $best = $delim;
                $bestCount = $n;
            }
        }
        $cells = array_map('trim', explode($best, $first));
        $cells = array_values(array_filter($cells, static fn($v) => $v !== ''));
        return array_slice($cells, 0, 30);
    }

    /** 上传文件 MIME（finfo 优先，退化为 mime_content_type；都不可用返回空串） */
    private static function detectMime(string $path): string
    {
        if ($path === '' || !is_file($path)) {
            return '';
        }
        try {
            if (class_exists('finfo')) {
                $fi = new \finfo(FILEINFO_MIME_TYPE);
                $mime = $fi->file($path);
                if (is_string($mime) && $mime !== '') {
                    return strtolower(trim($mime));
                }
            }
            if (function_exists('mime_content_type')) {
                $mime = mime_content_type($path);
                if (is_string($mime) && $mime !== '') {
                    return strtolower(trim($mime));
                }
            }
        } catch (\Throwable $e) {
            Log::warn('mime detect failed: ' . $e->getMessage());
        }
        return '';
    }
}

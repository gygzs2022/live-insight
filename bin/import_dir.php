<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * 目录自动导入：把官方后台导出的 CSV 丢进一个文件夹，脚本自动入库并归档。
 *
 * 场景：抖音电商罗盘 / 快手小店后台每天导出一份「直播明细」，你只需要点「导出」，
 * 剩下的入库、补零、重算、分析、告警全部自动，避免逐场手工录入。
 *
 * 用法：
 *   php bin/import_dir.php --dir=storage/inbox                  # 处理 inbox 里所有 .csv
 *   php bin/import_dir.php --dir=D:\导出\直播 --platform=douyin  # 指定平台（文件里没有平台列时用）
 *   php bin/import_dir.php --dir=storage/inbox --watch          # 常驻监听（每 30 秒扫一次）
 *   php bin/import_dir.php --dir=storage/inbox --json           # 机器可读输出
 *
 * 约定：
 *   - 处理成功的文件移到 <dir>/done/，失败移到 <dir>/failed/（附同名 .error.txt 说明原因）
 *   - 同名文件按内容哈希去重（记录在 storage/imports/dir-history.json），重复丢同一文件不会重复入库
 *   - CSV 表头支持「时间/在线人数/GMV…」等中文别名，详见 docs/DATA-SOURCES.md
 *
 * 退出码：0 = 全部成功（或没有文件），1 = 有文件导入失败，2 = 参数/目录错误
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;
use App\Core\Log;
use App\Services\Collector\CsvCollector;
use App\Services\SessionIngestor;

$opts = getopt('', ['dir:', 'platform::', 'room-id::', 'room-name::', 'anchor::', 'started-at::', 'watch', 'interval::', 'json', 'keep', 'help']);

if (isset($opts['help']) || !isset($opts['dir'])) {
    fwrite(STDOUT, "用法: php bin/import_dir.php --dir=storage/inbox [--platform=douyin|kuaishou] [--room-id=..] [--watch] [--interval=30] [--json] [--keep]\n");
    exit(isset($opts['help']) ? 0 : 2);
}

$asJson = isset($opts['json']);
$watch = isset($opts['watch']);
$interval = max(5, (int) ($opts['interval'] ?? 30));
$keep = isset($opts['keep']);

if (!$asJson) {
    echo '[' . date('Y-m-d H:i:s') . "] import-dir scan\n";
}

$dir = rtrim((string) $opts['dir'], "/\\");
$dir = preg_match('#^[A-Za-z]:[\\\\/]#', $dir) || str_starts_with($dir, '/') ? $dir : APP_ROOT . DIRECTORY_SEPARATOR . $dir;

if (!is_dir($dir)) {
    fwrite(STDERR, '目录不存在：' . $dir . PHP_EOL);
    exit(2);
}

$doneDir = $dir . DIRECTORY_SEPARATOR . 'done';
$failDir = $dir . DIRECTORY_SEPARATOR . 'failed';
foreach ([$doneDir, $failDir] as $d) {
    if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
        fwrite(STDERR, '无法创建目录：' . $d . PHP_EOL);
        exit(2);
    }
}

$historyFile = STORAGE_PATH . '/imports/dir-history.json';
@mkdir(dirname($historyFile), 0775, true);
$history = [];
if (is_file($historyFile)) {
    $history = json_decode((string) file_get_contents($historyFile), true) ?: [];
}

$extra = array_filter([
    'platform' => (string) ($opts['platform'] ?? ''),
    'room_id' => (string) ($opts['room-id'] ?? ''),
    'room_name' => (string) ($opts['room-name'] ?? ''),
    'anchor' => (string) ($opts['anchor'] ?? ''),
    'started_at' => (string) ($opts['started-at'] ?? ''),
], static fn (string $v): bool => $v !== '');

/**
 * 处理一轮目录扫描。
 *
 * @return array{ok:bool,files:int,imported:int,failed:int,skipped:int,results:array}
 */
function scan_once(string $dir, string $doneDir, string $failDir, array &$history, array $extra, bool $keep, string $historyFile): array
{
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.csv') ?: [];
    $files = array_merge($files, glob($dir . DIRECTORY_SEPARATOR . '*.txt') ?: []);
    sort($files);

    $out = ['ok' => true, 'files' => count($files), 'imported' => 0, 'failed' => 0, 'skipped' => 0, 'results' => []];
    foreach ($files as $file) {
        $name = basename($file);
        $base = ['file' => $name, 'ok' => false, 'session_id' => 0, 'rows' => 0, 'message' => ''];
        $raw = (string) @file_get_contents($file);
        if (trim($raw) === '') {
            $base['message'] = '空文件';
            $out['failed']++;
            $out['results'][] = $base;
            @rename($file, $failDir . DIRECTORY_SEPARATOR . $name);
            @file_put_contents($failDir . DIRECTORY_SEPARATOR . $name . '.error.txt', '空文件');
            continue;
        }
        $hash = sha1($raw);
        if (isset($history[$hash])) {
            $base['ok'] = true;
            $base['message'] = '内容已导入过（场次 #' . $history[$hash] . '），跳过';
            $out['skipped']++;
            $out['results'][] = $base;
            @unlink($file);
            continue;
        }

        try {
            $payload = CsvCollector::collect($extra + ['content' => $raw, 'on_error' => 'skip', 'encoding' => 'auto']);
            $res = (new SessionIngestor())->ingest($payload, 'csv', ['note' => '目录导入 ' . $name]);
            $sid = (int) ($res['session_id'] ?? 0);
            $history[$hash] = $sid;
            $base['ok'] = true;
            $base['session_id'] = $sid;
            $base['rows'] = (int) ($res['rows'] ?? 0);
            $base['message'] = (string) ($res['message'] ?? '');
            $out['imported']++;
            $out['results'][] = $base;
            if (!$keep) {
                @rename($file, $doneDir . DIRECTORY_SEPARATOR . $name);
            }
        } catch (\Throwable $e) {
            $base['message'] = $e->getMessage();
            $out['failed']++;
            $out['results'][] = $base;
            Log::warn('import_dir failed: ' . $e->getMessage(), ['file' => $name]);
            if (!$keep) {
                @rename($file, $failDir . DIRECTORY_SEPARATOR . $name);
                @file_put_contents($failDir . DIRECTORY_SEPARATOR . $name . '.error.txt', $e->getMessage());
            }
        }
    }

    // 只保留最近 2000 条哈希，避免文件无限增长
    if (count($history) > 2000) {
        $history = array_slice($history, -2000, null, true);
    }
    @file_put_contents($historyFile, json_encode($history, JSON_UNESCAPED_UNICODE));

    $out['ok'] = $out['failed'] === 0;
    return $out;
}

function emit(array $res, bool $asJson): void
{
    if ($asJson) {
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        return;
    }
    if ($res['files'] === 0) {
        echo '目录里没有待导入的 CSV。' . PHP_EOL;
        return;
    }
    foreach ($res['results'] as $r) {
        $mark = $r['ok'] ? '✔' : '✘';
        printf("%s %-40s %s\n", $mark, $r['file'], $r['message']);
    }
    printf("本轮：%d 个文件，导入 %d，跳过 %d，失败 %d。\n", $res['files'], $res['imported'], $res['skipped'], $res['failed']);
}

try {
    Db::value('SELECT 1');
} catch (\Throwable $e) {
    fwrite(STDERR, '数据库不可用：' . $e->getMessage() . PHP_EOL);
    exit(2);
}

if (!$watch) {
    $res = scan_once($dir, $doneDir, $failDir, $history, $extra, $keep, $historyFile);
    emit($res, $asJson);
    exit($res['failed'] > 0 ? 1 : 0);
}

// 常驻监听模式
if (!$asJson) {
    echo '监听中：' . $dir . '（每 ' . $interval . ' 秒扫描一次，Ctrl+C 退出）' . PHP_EOL;
}
$seen = [];
while (true) {
    $res = scan_once($dir, $doneDir, $failDir, $history, $extra, $keep, $historyFile);
    if ($res['files'] > 0) {
        emit($res, $asJson);
    }
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
    sleep($interval);
}

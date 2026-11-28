<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * 官方接口定时同步：把「已启用的抖音 / 快手接口通道」拉一遍，完全免手工。
 *
 * 用法：
 *   php bin/sync.php                        # 同步所有已启用的官方接口通道（用配置里的日期窗口）
 *   php bin/sync.php --days=7               # 覆盖日期窗口：最近 7 天（含今天）
 *   php bin/sync.php --source=douyin_api    # 只同步抖音（可逗号分隔多个）
 *   php bin/sync.php --include-disabled     # 连已停用的数据源也拉一遍（排查用）
 *   php bin/sync.php --limit=5              # 最多处理 5 个数据源
 *   php bin/sync.php --json                 # 机器可读输出（给监控用）
 *
 * 退出码：
 *   0 = 全部成功（或无数据源需要同步）
 *   1 = 有数据源同步失败
 *   2 = 参数错误 / 数据库不可用
 *
 * 定时任务示例：
 *   Linux cron:            17 6 * * *  cd /path/to/live && php bin/sync.php --days=2 >> storage/logs/sync.log 2>&1
 *   Windows 任务计划:      schtasks /create /tn "直播数据同步" /tr "D:\path\php.exe D:\AIreport\live\bin\sync.php --days=2" /sc daily /st 06:17
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;
use App\Services\SourceSync;

$opts = getopt('', ['source::', 'days::', 'limit::', 'include-disabled', 'json', 'help']);
$asJson = isset($opts['json']);

if (!$asJson) {
    echo '[' . date('Y-m-d H:i:s') . "] sync start\n";
}

if (isset($opts['help'])) {
    fwrite(STDOUT, "用法: php bin/sync.php [--source=douyin_api,kuaishou_api] [--days=N] [--limit=N] [--include-disabled] [--json]\n");
    exit(0);
}

$codes = [];
if (isset($opts['source']) && $opts['source'] !== false && trim((string) $opts['source']) !== '') {
    $codes = array_values(array_filter(array_map('trim', explode(',', (string) $opts['source']))));
}
$days = isset($opts['days']) && $opts['days'] !== false ? (int) $opts['days'] : 0;
$limit = isset($opts['limit']) && $opts['limit'] !== false ? (int) $opts['limit'] : 20;
$days = max(0, min(90, $days));
$limit = max(1, min(200, $limit));

try {
    Db::value('SELECT 1');
} catch (\Throwable $e) {
    fwrite(STDERR, '数据库不可用：' . $e->getMessage() . PHP_EOL);
    exit(2);
}

$res = SourceSync::syncAll($codes ?: null, isset($opts['include-disabled']), $limit, $days);

if ($res['total'] === 0) {
    $hint = $codes
        ? '没有匹配的数据源：' . implode('、', $codes)
        : '没有已启用的官方接口数据源（试试 --include-disabled，或先到「数据源」页填写凭据并启用）';
    if ($asJson) {
        echo json_encode(['ok' => true, 'note' => $hint] + $res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    } else {
        echo $hint . PHP_EOL;
    }
    exit(0);
}

if ($asJson) {
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    foreach ($res['results'] as $r) {
        if ($r['ok']) {
            printf("✔ %-16s 场次 #%-5d %s 行  %s\n", $r['label'], $r['session_id'], (string) $r['rows'], $r['message']);
        } else {
            printf("✘ %-16s %s\n", $r['label'], $r['error']);
        }
    }
    printf(
        "\n完成：数据源 %d 个（成功 %d / 失败 %d / 跳过 %d），写入 %s 行。\n",
        $res['total'],
        $res['success'],
        $res['failed'],
        $res['skipped'],
        (string) $res['rows']
    );
}

exit($res['failed'] > 0 ? 1 : 0);

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * 告警回填：按现有规则重算历史场次的告警事件（幂等，靠 dedupe_key 去重）。
 *
 * 用法：
 *   php bin/alerts.php                     # 回填最近 20 场
 *   php bin/alerts.php --backfill=50       # 回填最近 50 场
 *   php bin/alerts.php --session=12        # 只算某一场
 *   php bin/alerts.php --json              # 输出 JSON
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;
use App\Services\AlertEngine;

$opts = getopt('', ['backfill::', 'session::', 'json']);
$asJson = isset($opts['json']);

function out(string $msg, bool $json = false): void
{
    if (!$json) {
        echo $msg . PHP_EOL;
    }
}

$sessionId = isset($opts['session']) ? (int) $opts['session'] : 0;
$limit = isset($opts['backfill']) && $opts['backfill'] !== false ? (int) $opts['backfill'] : 20;
$limit = max(1, min(500, $limit));

$result = ['ok' => true, 'sessions' => 0, 'emitted' => 0, 'details' => []];

if ($sessionId > 0) {
    if (!Db::one('SELECT id FROM live_session WHERE id = ?', [$sessionId])) {
        fwrite(STDERR, '场次不存在：#' . $sessionId . PHP_EOL);
        exit(2);
    }
    $ids = [$sessionId];
} else {
    $ids = array_map(
        static fn (array $r): int => (int) $r['id'],
        Db::all('SELECT id FROM live_session ORDER BY started_at DESC LIMIT ' . $limit)
    );
}

if ($ids === []) {
    out('没有可回填的场次。', $asJson);
    $result['note'] = '没有可回填的场次';
} else {
    foreach ($ids as $id) {
        $emitted = AlertEngine::evaluate($id);
        $result['sessions']++;
        $result['emitted'] += $emitted;
        $result['details'][] = ['session_id' => $id, 'emitted' => $emitted];
        out(sprintf('场次 #%-4d 新增告警 %d 条', $id, $emitted), $asJson);
    }
}

$open = (int) Db::value("SELECT COUNT(*) FROM alert_event WHERE status = 'open'");
$total = (int) Db::value('SELECT COUNT(*) FROM alert_event');
$result['open'] = $open;
$result['total'] = $total;

if ($asJson) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    echo PHP_EOL . sprintf('完成：场次 %d 个，新增告警 %d 条；当前待处理 %d 条 / 历史合计 %d 条。',
        $result['sessions'], $result['emitted'], $open, $total) . PHP_EOL;
}

exit(0);

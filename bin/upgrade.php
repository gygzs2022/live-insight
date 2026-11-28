<?php
declare(strict_types=1);

/**
 * 结构升级（CLI）。
 *
 *   php bin/upgrade.php            应用尚未执行的迁移
 *   php bin/upgrade.php --dry-run  只打印将要执行的语句
 *   php bin/upgrade.php --status   查看已应用版本
 *
 * 迁移文件：database/migrations/*.php（返回 ['version'=>..,'tables'=>[[table,sql],...],'columns'=>[[table,column,sql],...]]）。
 * 幂等：表按 information_schema.tables、列按 information_schema.columns 判断是否存在，只执行缺失项，
 * 并记录到 schema_version。
 * 退出码：0 成功；1 数据库不可用；4 DDL 执行失败。
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Db;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$status = in_array('--status', $args, true);

function out(string $msg, string $level = 'i'): void
{
    $tag = ['i' => '  •', 'ok' => '  ✔', 'warn' => '  !', 'bad' => '  ✘'][$level] ?? '  •';
    fwrite(STDOUT, $tag . ' ' . $msg . PHP_EOL);
}

try {
    $pdo = Db::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, '[数据库不可用] ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// schema_version 可能不存在（非常旧的实例）
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (
  version VARCHAR(32) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci');

$applied = $pdo->query('SELECT version FROM schema_version')->fetchAll(PDO::FETCH_COLUMN);
if ($status) {
    out('已应用版本：' . ($applied === [] ? '（无）' : implode('、', $applied)));
    exit(0);
}

$files = glob(APP_ROOT . '/database/migrations/*.php') ?: [];
sort($files);
if ($files === []) {
    out('没有迁移文件', 'warn');
    exit(0);
}

$fail = 0;
foreach ($files as $file) {
    $migration = require $file;
    $version = (string) ($migration['version'] ?? basename($file, '.php'));
    if (in_array($version, $applied, true)) {
        out($version . ' 已应用，跳过');
        continue;
    }
    out('应用 ' . $version . '（' . basename($file) . '）');
    foreach ((array) ($migration['tables'] ?? []) as $item) {
        $table = (string) $item['table'];
        $sql = (string) $item['sql'];
        if (Db::tableExists($table)) {
            out('表 ' . $table . ' 已存在', 'i');
            continue;
        }
        if ($dryRun) {
            out('[dry-run] CREATE TABLE ' . $table, 'i');
            continue;
        }
        try {
            $pdo->exec($sql);
            out('表 ' . $table . ' 已创建', 'ok');
        } catch (Throwable $e) {
            $fail++;
            out('表 ' . $table . ' 创建失败：' . $e->getMessage(), 'bad');
        }
    }
    foreach ((array) ($migration['columns'] ?? []) as $item) {
        $table = (string) $item['table'];
        $column = (string) $item['column'];
        $sql = (string) $item['sql'];
        $exists = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '"
            . str_replace("'", '', $table) . "' AND column_name = '" . str_replace("'", '', $column) . "'"
        )->fetchColumn();
        if ($exists > 0) {
            out($table . '.' . $column . ' 已存在', 'i');
            continue;
        }
        if ($dryRun) {
            out('[dry-run] ' . $sql, 'i');
            continue;
        }
        try {
            $pdo->exec($sql);
            out($table . '.' . $column . ' 已添加', 'ok');
        } catch (Throwable $e) {
            $fail++;
            out($table . '.' . $column . ' 失败：' . $e->getMessage(), 'bad');
        }
    }
    if (!$dryRun && $fail === 0) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO schema_version (version) VALUES (?)');
        $stmt->execute([$version]);
        out($version . ' 记录完成', 'ok');
    }
}

if ($fail > 0) {
    fwrite(STDERR, PHP_EOL . '有 ' . $fail . ' 条 DDL 失败，请检查数据库权限（需要 ALTER 权限）。' . PHP_EOL);
    exit(4);
}
fwrite(STDOUT, PHP_EOL . '结构已是最新。' . PHP_EOL);
exit(0);

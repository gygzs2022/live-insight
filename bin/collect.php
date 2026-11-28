<?php
declare(strict_types=1);

/**
 * 采集入口（CLI）
 *
 * 用法：
 *   php bin/collect.php --list
 *   php bin/collect.php --self-test [--source=douyin] [--config='{...}']
 *   php bin/collect.php --source=mock --config='{"room_id":"x","seed":42}' [--dry-run] [--json]
 *   php bin/collect.php --source=csv  --config='{"path":"D:\\exports\\a.csv","room_id":"x"}'
 *
 * 参数：
 *   --source=<通道>      mock|csv|douyin|kuaishou|browser（别名见 --list）
 *   --config=<JSON>      采集器配置（也支持 --config=@路径 或 --config-file=路径 读取文件）
 *   --list               列出所有通道及其配置项
 *   --self-test          自检（不带 --source 则全部通道一起检测）
 *   --dry-run            只采集与校验，不写库
 *   --json               以 JSON 输出结果（便于脚本/后台调用）
 *
 * 退出码：0 成功；1 失败（参数错误、采集失败、入库失败）；2 自检发现应有通道不可用。
 */

use App\Services\Collector\CollectorRegistry;
use App\Services\SessionIngestor;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("bin/collect.php 只能通过命令行执行。\n");
}

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';

// bootstrap 的 ErrorHandler 会把 warning 抛成 ErrorException，CLI 下未捕获即 exit(1)：
// 这里统一接管，保证输出可读的错误信息（同时保留日志）。
set_exception_handler(function (\Throwable $e): void {
    fwrite(STDERR, "[FAIL] " . get_class($e) . ': ' . $e->getMessage() . "\n");
    if ($e->getFile() !== '') {
        fwrite(STDERR, "       位置：" . $e->getFile() . ':' . $e->getLine() . "\n");
    }
    exit(1);
});

// --------------------------------------------------------------------------- 参数

/**
 * 极简参数解析：支持 --k=v / --k v / --flag。
 *
 * @return array{opts:array<string,mixed>,error:?string}
 */
function cli_parse_args(array $argv): array
{
    $opts = [];
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if (!str_starts_with($arg, '--')) {
            return ['opts' => $opts, 'error' => '无法识别的参数：' . $arg . '（选项需以 -- 开头）'];
        }
        $arg = substr($arg, 2);
        if ($arg === '') {
            continue;
        }
        if (str_contains($arg, '=')) {
            [$k, $v] = explode('=', $arg, 2);
            $opts[$k] = $v;
            continue;
        }
        $next = $argv[$i + 1] ?? null;
        if ($next !== null && !str_starts_with($next, '--')) {
            $opts[$arg] = $next;
            $i++;
            continue;
        }
        $opts[$arg] = true;
    }
    return ['opts' => $opts, 'error' => null];
}

function cli_flag(array $opts, string $key): bool
{
    $v = $opts[$key] ?? false;
    return $v === true || $v === '1' || $v === 'true' || $v === 'yes';
}

function cli_str(array $opts, string $key, string $default = ''): string
{
    $v = $opts[$key] ?? null;
    if ($v === null || $v === true) {
        return $default;
    }
    return (string) $v;
}

/** 读取 --config：支持内联 JSON、@文件、以及 --config-file */
function cli_config(array $opts): array
{
    $raw = cli_str($opts, 'config');
    $file = cli_str($opts, 'config-file');
    if ($raw === '' && $file !== '') {
        $raw = '@' . $file;
    }
    if ($raw === '') {
        return [];
    }
    if (str_starts_with($raw, '@')) {
        $path = substr($raw, 1);
        if (!is_file($path)) {
            throw new \RuntimeException('配置文件中不存在：' . $path);
        }
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException('配置文件读取失败：' . $path);
        }
        $raw = $text;
    }
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new \RuntimeException(
            '--config 必须是 JSON 对象：' . json_last_error_msg()
            . '。示例：--config=\'{"room_id":"x","seed":42}\'（Windows 下注意引号转义）'
        );
    }
    return $data;
}

function out(string $line = ''): void
{
    fwrite(STDOUT, $line . "\n");
}

function banner(string $title): void
{
    out('');
    out('== ' . $title . ' ' . str_repeat('=', max(4, 68 - mb_strlen($title))));
}

// --------------------------------------------------------------------------- 命令

$parsed = cli_parse_args($argv);
if ($parsed['error'] !== null) {
    fwrite(STDERR, '[FAIL] ' . $parsed['error'] . "\n");
    out('用法：php bin/collect.php --list | --self-test | --source=<通道> --config=\'{...}\'');
    exit(1);
}
$opts = $parsed['opts'];

if (isset($opts['help']) || isset($opts['h']) || ($opts === [] && !isset($opts['list']))) {
    out('电商直播间行为数据 · 采集入口');
    out('');
    out('  php bin/collect.php --list');
    out('  php bin/collect.php --self-test [--source=mock]');
    out('  php bin/collect.php --source=mock --config=\'{"room_id":"demo","seed":42}\'');
    out('  php bin/collect.php --source=csv  --config=\'{"path":"D:\\exports\\a.csv","room_id":"demo"}\'');
    out('  php bin/collect.php --source=douyin --config=\'{"room_id":"...","client_key":"..."}\'');
    out('');
    out('参数：--source / --config / --config-file / --list / --self-test / --dry-run / --json');
    out('退出码：0 成功，1 失败，2 自检不可用');
    exit(0);
}

if (cli_flag($opts, 'list')) {
    banner('可用采集通道');
    foreach (CollectorRegistry::list() as $meta) {
        out('');
        out(sprintf(
            '  %-16s %s%s',
            $meta['code'],
            $meta['label'],
            $meta['primary'] ? '   ← 保底主通道' : ''
        ));
        out('      ' . $meta['description']);
        $required = [];
        foreach ($meta['config_fields'] as $f) {
            if (!empty($f['required'])) {
                $required[] = $f['key'];
            }
        }
        out('      必填：' . ($required === [] ? '（无）' : implode('、', $required)));
        out('      可选：' . implode('、', array_map(
            static fn(array $f): string => (string) $f['key'],
            $meta['config_fields']
        )));
        out('      样例：--source=' . $meta['code'] . " --config='"
            . json_encode($meta['sample_config'], JSON_UNESCAPED_UNICODE) . "'");
    }
    out('');
    out('别名：mock/demo、csv/upload、douyin/dy、kuaishou/ks、browser/export');
    exit(0);
}

if (cli_flag($opts, 'self-test') || cli_flag($opts, 'self_test')) {
    $config = [];
    try {
        $config = cli_config($opts);
    } catch (\Throwable $e) {
        fwrite(STDERR, '[FAIL] ' . $e->getMessage() . "\n");
        exit(1);
    }
    $source = cli_str($opts, 'source');
    $results = [];
    if ($source !== '') {
        $results[] = CollectorRegistry::selfTest($source, $config);
    } else {
        $results = CollectorRegistry::selfTestAll();
    }

    $json = cli_flag($opts, 'json');
    $hardFail = false;
    $blocked = [];
    foreach ($results as $r) {
        if ($r['ok']) {
            continue;
        }
        // 官方 API / 浏览器通道未配置属于「正常未就绪」，不算故障；csv/mock 失败才算故障
        if (in_array($r['code'], ['mock', 'csv'], true)) {
            $hardFail = true;
        } else {
            $blocked[] = $r['code'];
        }
    }

    if ($json) {
        out((string) json_encode([
            'ok'      => !$hardFail,
            'results' => $results,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        exit($hardFail ? 2 : 0);
    }

    banner('采集通道自检');
    foreach ($results as $r) {
        out('');
        out(sprintf('  [%s] %-16s %s', $r['ok'] ? 'OK  ' : '待配 ', $r['code'], $r['label']));
        out('        ' . $r['message']);
        foreach ($r['log'] as $line) {
            out('        · ' . $line);
        }
    }
    out('');
    if ($hardFail) {
        out('结果：存在应当可用的通道自检失败（mock/csv），请按上方提示修复。');
        exit(2);
    }
    out('结果：内置通道正常；未配置的通道（' . ($blocked === [] ? '无' : implode('、', $blocked))
        . '）需补齐凭据/开启后方可使用——这是预期行为，不会返回任何伪造数据。');
    exit(0);
}

// --------------------------------------------------------------------------- 采集 + 入库

$source = cli_str($opts, 'source');
if ($source === '') {
    fwrite(STDERR, "[FAIL] 缺少 --source。可先运行：php bin/collect.php --list\n");
    exit(1);
}

try {
    $config = cli_config($opts);
    $target = CollectorRegistry::resolve($source);
    $code = $target['code'];
    $dryRun = cli_flag($opts, 'dry-run') || cli_flag($opts, 'dry_run');
    $asJson = cli_flag($opts, 'json');

    $started = microtime(true);
    if (!$asJson) {
        banner('采集：' . $code);
        out('  配置项：' . (($config === []) ? '（空，使用采集器默认值）' : implode('、', array_keys($config))));
    }

    $payload = CollectorRegistry::collect($source, $config);
    $collectMs = (int) round((microtime(true) - $started) * 1000);

    $metrics = is_array($payload['metrics'] ?? null) ? $payload['metrics'] : [];
    $room = is_array($payload['room'] ?? null) ? $payload['room'] : [];
    $session = is_array($payload['session'] ?? null) ? $payload['session'] : [];

    if ($dryRun) {
        $summary = [
            'source'      => $code,
            'dry_run'     => true,
            'collect_ms'  => $collectMs,
            'room'        => [
                'platform' => $room['platform'] ?? '',
                'room_id'  => $room['room_id'] ?? '',
                'room_name' => $room['room_name'] ?? '',
            ],
            'session'     => [
                'started_at' => $session['started_at'] ?? '',
                'ended_at'   => $session['ended_at'] ?? '',
                'gmv'        => $session['gmv'] ?? 0,
                'uv'         => $session['uv'] ?? 0,
            ],
            'metrics_rows' => count($metrics),
        ];
        if ($asJson) {
            out((string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            out('  预览：' . json_encode($summary, JSON_UNESCAPED_UNICODE));
            out('  --dry-run：未写库。');
        }
        exit(0);
    }

    $result = SessionIngestor::ingest($payload, $code, [
        'raw'  => $payload['session']['raw'] ?? null,
        'note' => 'bin/collect.php --source=' . $code,
    ]);

    if ($asJson) {
        out((string) json_encode([
            'ok'         => true,
            'source'     => $code,
            'collect_ms' => $collectMs,
            'result'     => $result,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        exit(0);
    }

    banner('入库结果');
    out('  session_id : ' . $result['session_id'] . ($result['created'] ? '（新建）' : '（已存在→覆盖明细，id 保留）'));
    out('  room_id    : ' . $result['room_id'] . (isset($result['room_code']) ? '（' . $result['room_code'] . '）' : ''));
    out('  rows       : ' . $result['rows'] . ' 行写入，' . ($result['rows_fail'] ?? 0) . ' 行被拒'
        . (($result['filled'] ?? 0) > 0 ? '，补零 ' . $result['filled'] . ' 分钟' : ''));
    out('  job        : #' . $result['job_id']);
    out('  message    : ' . $result['message']);
    if (!empty($result['errors'])) {
        out('  拒绝明细   :');
        foreach (array_slice($result['errors'], 0, 5) as $err) {
            out('    - ' . (is_array($err) ? json_encode($err, JSON_UNESCAPED_UNICODE) : (string) $err));
        }
    }
    $agg = is_array($result['aggregates'] ?? null) ? $result['aggregates'] : [];
    if ($agg !== []) {
        out('  聚合       : UV=' . ($agg['uv'] ?? 0)
            . ' 最高在线=' . ($agg['peak_online'] ?? 0)
            . ' 平均在线=' . ($agg['avg_online'] ?? 0)
            . ' GMV=' . ($agg['gmv'] ?? 0)
            . ' 转化率=' . ($agg['conversion_rate'] ?? 0)
            . ' 点击率=' . ($agg['click_rate'] ?? 0));
        if (!empty($agg['notice'])) {
            out('  提示       : ' . (is_array($agg['notice']) ? implode('；', $agg['notice']) : $agg['notice']));
        }
    }
    out('  耗时       : 采集 ' . $collectMs . 'ms');
    out('');
    out('完成。');
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . $e->getMessage() . "\n");
    if (cli_flag($opts, 'json')) {
        fwrite(STDERR, (string) json_encode([
            'ok'    => false,
            'error' => $e->getMessage(),
            'type'  => get_class($e),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
    }
    exit(1);
}

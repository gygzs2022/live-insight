<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 统一异常/错误输出。对外只给错误码与 trace id，细节进日志。
 */
final class ErrorHandler
{
    public static function register(): void
    {
        set_exception_handler([self::class, 'handleException']);
        set_error_handler(function (int $no, string $str, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $no)) {
                return false;
            }
            throw new \ErrorException($str, 0, $no, $file, $line);
        });
        register_shutdown_function([self::class, 'handleShutdown']);
    }

    public static function handleException(\Throwable $e): void
    {
        $traceId = Security::traceId();
        Log::error('[trace ' . $traceId . '] ' . $e->getMessage(), [
            'file' => $e->getFile() . ':' . $e->getLine(),
            'type' => get_class($e),
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 8),
        ]);

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "\n[错误] " . $e->getMessage() . "\n");
            fwrite(STDERR, '位置：' . $e->getFile() . ':' . $e->getLine() . "（日志已记录）\n");
            exit(1);
        }

        $debug = !empty(config('app.debug'));

        if (self::wantsJson()) {
            $payload = [
                'ok' => false,
                'code' => 500,
                'error' => '服务器内部错误，请稍后重试',
                'trace_id' => $traceId,
            ];
            if ($debug) {
                $payload['debug'] = $e->getMessage();
            }
            Response::json($payload, 500);
            return;
        }

        http_response_code(500);
        $detail = $debug
            ? '<p class="muted">调试信息：' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>'
                . '<pre class="trace">' . htmlspecialchars($e->getTraceAsString(), ENT_QUOTES, 'UTF-8') . '</pre>'
            : '';
        $trace = htmlspecialchars($traceId, ENT_QUOTES, 'UTF-8');
        echo <<<HTML
<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>系统错误</title>
<style>body{font:14px/1.7 system-ui,-apple-system,"Segoe UI","Microsoft YaHei",sans-serif;background:#0f1420;color:#dfe6f3;padding:48px}
.box{max-width:720px;margin:0 auto;background:#161d2c;border:1px solid #26314a;border-radius:14px;padding:28px}
h1{font-size:19px;margin:0 0 12px;color:#ff7b7b}code{color:#7ee0a8}.muted{color:#93a1bd}
.trace{background:#0b101a;padding:14px;border-radius:8px;overflow:auto;color:#8ea0c0;font-size:12px}
a{color:#6fb4ff}</style></head>
<body><div class="box"><h1>系统发生错误</h1>
<p>该操作没有完成。可以重试；若持续出现，请把下面的错误编号发给管理员。</p>
<p>错误编号：<code>{$trace}</code></p>{$detail}
<p style="margin-top:18px"><a href="/">返回首页</a></p></div></body></html>
HTML;
    }

    public static function handleShutdown(): void
    {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            Log::error('Fatal: ' . $err['message'], ['file' => $err['file'] . ':' . $err['line']]);
        }
    }

    public static function wantsJson(): bool
    {
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        return strpos($uri, '/api/') === 0
            || stripos($accept, 'application/json') !== false
            || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
    }
}

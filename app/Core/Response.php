<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    public static function json($data, int $code = 200, bool $pretty = false): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($pretty ? JSON_PRETTY_PRINT : 0)
        );
        exit;
    }

    public static function redirect(string $url, int $code = 302): void
    {
        if (preg_match('#^https?://#i', $url)) {
            header('Location: ' . $url);
        } else {
            header('Location: ' . url($url));
        }
        http_response_code($code);
        exit;
    }

    public static function download(string $path, string $filename, string $contentType = 'application/octet-stream'): void
    {
        if (!is_file($path)) {
            abort(404, '文件不存在');
        }
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    public static function text(string $text, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        exit;
    }
}

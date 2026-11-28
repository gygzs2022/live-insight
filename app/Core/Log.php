<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 单文件日志（按天切分）：storage/logs/app-YYYYMMDD.log
 */
final class Log
{
    private static string $dir = '';
    private static string $level = 'info';

    public static function init(string $dir): void
    {
        self::$dir = rtrim($dir, '/\\');
        if (!is_dir(self::$dir)) {
            @mkdir(self::$dir, 0775, true);
        }
    }

    public static function setLevel(string $level): void
    {
        self::$level = $level;
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('INFO', $message, $context);
    }

    public static function warn(string $message, array $context = []): void
    {
        self::write('WARN', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('ERROR', $message, $context);
    }

    public static function write(string $level, string $message, array $context = []): void
    {
        $file = self::$dir . '/app-' . date('Ymd') . '.log';
        $line = sprintf(
            "[%s] %s %s%s\n",
            date('Y-m-d H:i:s'),
            str_pad($level, 5),
            $message,
            $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ''
        );
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }

    /** 读取最近 N 行日志（用于运维页） */
    public static function tail(int $lines = 100): array
    {
        $file = self::$dir . '/app-' . date('Ymd') . '.log';
        if (!is_file($file)) {
            return [];
        }
        $size = filesize($file);
        $chunk = 64 * 1024;
        $fp = fopen($file, 'rb');
        if (!$fp) {
            return [];
        }
        $offset = max(0, $size - $chunk);
        fseek($fp, $offset);
        $data = fread($fp, $size - $offset);
        fclose($fp);
        $rows = array_values(array_filter(explode("\n", (string) $data)));
        return array_slice($rows, -$lines);
    }
}

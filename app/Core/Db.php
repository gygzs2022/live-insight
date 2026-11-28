<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * PDO 数据库封装：懒连接 + 常用快捷方法 + 简易事务。
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static array $stats = ['queries' => 0, 'time' => 0.0];

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $c = config('db');
        if (!is_array($c) || $c === []) {
            throw new PDOException('数据库尚未配置：缺少 app/config/config.php，请先运行 php bin/install.php');
        }
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            (string) ($c['host'] ?? '127.0.0.1'),
            (int) ($c['port'] ?? 3306),
            (string) ($c['database'] ?? ''),
            (string) ($c['charset'] ?? 'utf8mb4')
        );
        try {
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
                $options[PDO::MYSQL_ATTR_INIT_COMMAND] = 'SET NAMES utf8mb4';
            }
            self::$pdo = new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), $options);
        } catch (PDOException $e) {
            Log::error('数据库连接失败', ['dsn' => preg_replace('/password=[^;]*/', '', $dsn), 'error' => $e->getMessage()]);
            if (stripos($e->getMessage(), 'could not find driver') !== false) {
                throw new PDOException('数据库驱动缺失：请启用 PHP 的 pdo_mysql 扩展后重启服务');
            }
            throw new PDOException('数据库连接失败：请检查数据库服务是否启动、端口与账号口令是否正确（详见 storage/logs）');
        }
        return self::$pdo;
    }

    public static function query(string $sql, array $params = []): \PDOStatement
    {
        $t0 = microtime(true);
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        self::$stats['queries']++;
        self::$stats['time'] += microtime(true) - $t0;
        return $stmt;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = [], $default = null)
    {
        $v = self::query($sql, $params)->fetchColumn();
        return $v === false ? $default : $v;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::query($sql, $params)->rowCount();
    }

    /** INSERT 一行，返回自增 id */
    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')';
        self::query($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /** 按主键/条件 UPDATE，返回受影响行数 */
    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $sets = [];
        foreach (array_keys($data) as $col) {
            $sets[] = '`' . $col . '` = ?';
        }
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        return self::exec($sql, array_merge(array_values($data), $whereParams));
    }

    public static function begin(): void
    {
        self::pdo()->beginTransaction();
    }

    public static function commit(): void
    {
        if (self::pdo()->inTransaction()) {
            self::pdo()->commit();
        }
    }

    public static function rollback(): void
    {
        if (self::pdo()->inTransaction()) {
            self::pdo()->rollBack();
        }
    }

    public static function tableExists(string $table): bool
    {
        try {
            $n = self::value(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$table]
            );
            return (int) $n > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function stats(): array
    {
        return self::$stats;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }
}

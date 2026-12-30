<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;
use function array_column;
use function in_array;
use function preg_match;

final class TableLocks
{
    // Longer than any transaction of the panel takes.
    public static int $seconds = 10;

    public static function limit(Connection $connection): void
    {
        $statement = match ($connection->getDriverName()) {
            'sqlite' => null,
            'pgsql' => 'SET lock_timeout = ' . self::$seconds * 1000,
            'sqlsrv' => 'SET LOCK_TIMEOUT ' . self::$seconds * 1000,
            default => 'SET SESSION lock_wait_timeout = ' . self::$seconds,
        };

        if ($statement !== null) {
            $connection->getPdo()->exec($statement);
        }
    }

    public static function waitForAll(Connection $connection): void
    {
        self::limit($connection);

        foreach ($connection->getDriverName() === 'sqlite' ? [''] : self::tables($connection) as $table) {
            try {
                self::hold($connection, $connection->getQueryGrammar()->wrap($table));
            } catch (PDOException $e) {
                // The user may lack the right to LOCK TABLES, and some clusters have none.
                if (self::isTimeout($e)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @return array<string>
     */
    public static function tables(Connection $connection): array
    {
        $schema = $connection->getSchemaBuilder();

        // The listing of Laravel waits for the locks on PostgreSQL.
        return $connection->getDriverName() === 'pgsql'
            ? array_column($connection->select('SELECT tablename FROM pg_tables WHERE schemaname = ANY (current_schemas(false))'), 'tablename')
            : $schema->getTableListing($schema->getCurrentSchemaListing(), false);
    }

    public static function explain(Throwable $e): ?string
    {
        if (! self::isTimeout($e)) {
            return null;
        }

        $pattern = '/\b(?:tables?|truncate|into|update|from|on)\s+(?:[`"[][^`"\]]+[`"\]]\s*\.\s*)*[`"[]([^`"\]]+)[`"\]](?!\s*[,.])/i';
        $table = match (true) {
            DB::connection()->getDriverName() === 'sqlite' => '数据库',
            $e instanceof QueryException && preg_match($pattern, $e->getSql(), $match) === 1 => '表 ' . $match[1] . ' ',
            default => '数据库里的表',
        };

        return '等不到' . $table . '的锁：有别的连接正占着它，多半是开着没关的数据库客户端、没有提交的事务，或者别的程序的长查询。请先断开那个连接，再运行一次同一条命令。';
    }

    private static function isTimeout(Throwable $e): bool
    {
        [$state, $code] = ($e instanceof PDOException ? $e->errorInfo : null) ?? [null, null];

        return match (DB::connection()->getDriverName()) {
            'sqlite' => in_array($code, [5, 6], true),
            'pgsql' => $state === '55P03',
            'sqlsrv' => $code === 1222,
            default => $code === 1205,
        };
    }

    private static function hold(Connection $connection, string $table): void
    {
        [$take, $release] = match ($connection->getDriverName()) {
            'sqlite' => [null, null],
            'pgsql' => ["LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE", null],
            'sqlsrv' => ["ALTER TABLE {$table} SET (LOCK_ESCALATION = TABLE)", null],
            default => ["LOCK TABLES {$table} WRITE", 'UNLOCK TABLES'],
        };
        $pdo = $connection->getPdo();
        $release !== null || $connection->beginTransaction();

        try {
            $take === null || $pdo->exec($take);
        } catch (PDOException $e) {
            throw new QueryException((string) $connection->getName(), (string) $take, [], $e);
        } finally {
            $release === null ? $connection->rollBack() : $pdo->exec($release);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use PDO;
use RuntimeException;
use function chgrp;
use function chown;
use function dirname;
use function file_exists;
use function filegroup;
use function fileowner;
use function is_dir;
use function is_writable;
use function posix_geteuid;
use function posix_getpwuid;
use function preg_match;
use function str_starts_with;
use function touch;
use const BASE_PATH;
use const PHP_INT_MAX;

// PHPStan only sees these, and the rules of phpstan.neon only apply, when they are declared.
/**
 * @method static array select(string $query, array $bindings = [])
 * @method static mixed selectOne(string $query, array $bindings = [])
 * @method static array selectResultSets(string $query, array $bindings = [])
 * @method static array selectFromWriteConnection(string $query, array $bindings = [])
 * @method static mixed scalar(string $query, array $bindings = [])
 * @method static \Generator cursor(string $query, array $bindings = [])
 * @method static bool insert(string $query, array $bindings = [])
 * @method static int update(string $query, array $bindings = [])
 * @method static int delete(string $query, array $bindings = [])
 * @method static bool statement(string $query, array $bindings = [])
 * @method static int affectingStatement(string $query, array $bindings = [])
 * @method static bool unprepared(string $query)
 * @method static \Illuminate\Contracts\Database\Query\Expression raw(mixed $value)
 * @method static \Illuminate\Database\Query\Builder query()
 * @method static \PDO getPdo()
 */
final class DB extends Manager
{
    public static function init(): void
    {
        Connection::resolverFor('sqlsrv', static fn (mixed ...$with): Connection => new SqlServerConnection(...$with));
        $db = new DB();

        $db->addConnection(self::getConfig());
        $db->getConnection()->getPdo();

        $db->setAsGlobal();
        $db->bootEloquent();

        View::$connection = $db->getDatabaseManager();
        $db->getDatabaseManager()->connection('default')->enableQueryLog();
    }

    public static function createSqliteFile(): void
    {
        if (self::getConfig()['driver'] !== 'sqlite') {
            return;
        }

        $file = self::sqlitePath();
        $_ENV['db_database'] = $file;
        $directory = dirname($file);

        if (
            $file === ''
            || $file === ':memory:'
            || str_starts_with($file, 'file:')
            || file_exists($file)
        ) {
            return;
        }

        if (! is_dir($directory) || ! is_writable($directory) || ! touch($file)) {
            throw new RuntimeException("建不了数据库文件 {$file}。目录 {$directory} 要先建好，并且用户 "
                . posix_getpwuid(posix_geteuid())['name'] . '、网站用户和跑定时任务的用户都能写它');
        }

        if (posix_geteuid() === 0) {
            chown($file, fileowner($directory));
            chgrp($file, filegroup($directory));
        }
    }

    public static function statementLimit(): int
    {
        $connection = self::connection();

        return match ($connection->getDriverName()) {
            'mariadb', 'mysql' => (int) $connection->scalar('SELECT @@max_allowed_packet', [], false) - 65536,
            default => PHP_INT_MAX,
        };
    }

    public static function getConfig(): array
    {
        $driver = $_ENV['db_driver'] ?? 'mariadb';

        if ($driver === 'sqlite') {
            $_ENV['db_database'] = self::sqlitePath();

            return [
                'driver' => 'sqlite',
                'database' => $_ENV['db_database'],
                'prefix' => $_ENV['db_prefix'],
                'busy_timeout' => 5000,
                'journal_mode' => 'wal',
                // SQLite has no row locks: a transaction that takes the write lock when it begins stands in for them.
                'transaction_mode' => 'IMMEDIATE',
            ];
        }

        $hosts = $_ENV['enable_db_rw_split']
            ? [
                'read' => [
                    'host' => $_ENV['read_db_hosts'],
                ],
                'write' => [
                    'host' => $_ENV['write_db_host'],
                ],
                'sticky' => true,
            ]
            : [
                'host' => $_ENV['db_host'],
                'unix_socket' => $_ENV['db_socket'],
            ];

        return [
            'driver' => $driver,
            ...$hosts,
            'database' => $_ENV['db_database'],
            'username' => $_ENV['db_username'],
            'password' => $_ENV['db_password'],
            'charset' => $driver === 'pgsql' ? 'utf8' : $_ENV['db_charset'],
            'collation' => $_ENV['db_collation'],
            'prefix' => $_ENV['db_prefix'],
            'port' => $_ENV['db_port'],
            ...self::driverOptions($driver),
        ];
    }

    /**
     * Resolve SQLite relative paths from the project root, not the caller's working directory.
     */
    public static function sqlitePath(): string
    {
        $file = (string) ($_ENV['db_database'] ?? '');

        if (
            $file === ''
            || $file === ':memory:'
            || str_starts_with($file, 'file:')
            || str_starts_with($file, '/')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $file) === 1
        ) {
            return $file;
        }

        return BASE_PATH . '/' . $file;
    }

    private static function driverOptions(string $driver): array
    {
        return $driver !== 'sqlsrv' ? [] : [
            'trust_server_certificate' => true,
            // Without these it returns integers as strings and 0.50 as ".50".
            'options' => [
                PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE => true,
                PDO::SQLSRV_ATTR_FORMAT_DECIMALS => true,
                PDO::ATTR_STATEMENT_CLASS => [SqlServerStatement::class],
            ],
        ];
    }
}

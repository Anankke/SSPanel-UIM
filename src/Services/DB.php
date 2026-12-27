<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Capsule\Manager;
use PDO;

/**
 * Manager forwards these to the connection. PHPStan only sees them, and the rules of phpstan.neon only apply, when they are declared.
 *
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
        $db = new DB();

        $db->addConnection(self::getConfig());
        $db->getConnection()->getPdo();

        $db->setAsGlobal();
        $db->bootEloquent();

        View::$connection = $db->getDatabaseManager();
        $db->getDatabaseManager()->connection('default')->enableQueryLog();
    }

    public static function getConfig(): array
    {
        $driver = $_ENV['db_driver'] ?? 'mariadb';

        if ($driver === 'sqlite') {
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

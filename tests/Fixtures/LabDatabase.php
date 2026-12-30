<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Services\DB;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * Databases of their own next to the one of the test run, on whatever server that is.
 */
final class LabDatabase
{
    private static ?Connection $server = null;

    /**
     * What db_database has to be to use the database
     */
    public static function name(string $name): string
    {
        return self::onSqlite() ? sys_get_temp_dir() . '/' . $name . '.sqlite' : $name;
    }

    public static function create(string $name): void
    {
        self::onSqlite()
            ? touch(self::name($name))
            // SQL Server refuses while another process is creating one.
            : self::insist(static fn () => self::server()->getSchemaBuilder()->createDatabase($name));
    }

    /**
     * Connections to it have to be closed; that of a process that was just stopped may take a moment.
     */
    public static function drop(string $name): void
    {
        self::onSqlite()
            ? array_map(unlink(...), glob(self::name($name) . '*'))
            : self::insist(static function () use ($name): void {
                if (self::server()->getDriverName() === 'sqlsrv') {
                    self::server()->unprepared("IF DB_ID('{$name}') IS NOT NULL ALTER DATABASE [{$name}] SET SINGLE_USER WITH ROLLBACK IMMEDIATE");
                }

                self::server()->getSchemaBuilder()->dropDatabaseIfExists($name);
            });
    }

    public static function connect(string $name): Connection
    {
        $manager = new DB();
        $manager->addConnection(['database' => self::name($name)] + DB::getConfig());

        return $manager->getConnection();
    }

    private static function onSqlite(): bool
    {
        return DB::getConfig()['driver'] === 'sqlite';
    }

    private static function server(): Connection
    {
        if (self::$server === null) {
            $manager = new DB();
            $manager->addConnection(DB::getConfig());
            self::$server = $manager->getConnection();
        }

        return self::$server;
    }

    private static function insist(callable $change): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $change();

                return;
            } catch (QueryException $e) {
                if ($attempt === 50) {
                    throw $e;
                }

                usleep(200000);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Services\DB;
use function flock;
use function fopen;
use function md5;
use const BASE_PATH;
use const LOCK_EX;
use const LOCK_NB;

/**
 * Held by one cron run at a time, on all servers that share the database. The database lets go of it when the connection
 * ends, the system when the process does, so a run that was killed does not stop the ones after it.
 */
final class CronLock
{
    /**
     * @return bool whether this process has it now, until it ends
     */
    public static function take(): bool
    {
        $connection = DB::connection();
        $name = 'cron.' . md5($connection->getDatabaseName() . '.' . $connection->getTablePrefix());

        return match ($connection->getDriverName()) {
            'sqlite' => self::takeFile(),
            'pgsql' => (bool) $connection->scalar('SELECT pg_try_advisory_lock(hashtext(?))', [$name], false),
            'sqlsrv' => $connection->scalar(
                'SET NOCOUNT ON; DECLARE @result int; EXEC @result = sp_getapplock @Resource = ?, '
                    . "@LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0; SELECT @result",
                [$name],
                false
            ) >= 0,
            default => (int) $connection->scalar('SELECT GET_LOCK(?, 0)', [$name], false) === 1,
        };
    }

    /**
     * Not on the database: SQLite loses its own locks when the process closes that file.
     */
    private static function takeFile(): bool
    {
        // Closing it would unlock it. "e" keeps it from the processes that jobs start, which may outlive this one.
        static $file = null;
        $file ??= fopen(BASE_PATH . '/xcat', 're');

        return $file !== false && flock($file, LOCK_EX | LOCK_NB);
    }
}

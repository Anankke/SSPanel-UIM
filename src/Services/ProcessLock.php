<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connection;
use function fclose;
use function flock;
use function fopen;
use function is_file;
use function is_writable;
use function md5;
use function sleep;
use const LOCK_EX;
use const LOCK_NB;

/**
 * Held by one process at a time, on all servers that share the database. The database lets go of it when the connection
 * ends, the system when the process does, so one that was killed does not stop those after it.
 */
final class ProcessLock
{
    public const CRON = 'cron';
    public const MIGRATION = 'migration';

    /** @var array<string, resource> */
    private static array $files = [];

    /**
     * @param int $seconds to wait for it
     *
     * @return bool whether this process has it now, until it ends or calls releaseAll()
     */
    public static function take(string $name, int $seconds = 0): bool
    {
        $taken = self::attempt(DB::connection(), $name);

        while (! $taken && $seconds > 0) {
            sleep(1);
            $seconds--;
            $taken = self::attempt(DB::connection(), $name);
        }

        return $taken;
    }

    public static function releaseAll(): void
    {
        foreach (self::$files as $file) {
            fclose($file);
        }

        self::$files = [];
        DB::connection()->disconnect();
    }

    private static function attempt(Connection $connection, string $name): bool
    {
        $key = $name . '.' . md5($connection->getDatabaseName() . '.' . $connection->getTablePrefix());

        return match ($connection->getDriverName()) {
            'sqlite' => self::takeFile($connection->getDatabaseName() . '.' . $name . '.lock'),
            'pgsql' => (bool) $connection->scalar('SELECT pg_try_advisory_lock(hashtext(?))', [$key], false),
            'sqlsrv' => $connection->scalar(
                'SET NOCOUNT ON; DECLARE @result int; EXEC @result = sp_getapplock @Resource = ?, '
                    . "@LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = 0; SELECT @result",
                [$key],
                false
            ) >= 0,
            default => (int) $connection->scalar('SELECT GET_LOCK(?, 0)', [$key], false) === 1,
        };
    }

    /**
     * Next to the database, not on it: SQLite loses its own locks when the process closes that file.
     */
    private static function takeFile(string $path): bool
    {
        // "e" keeps it from the processes that this one starts, which may outlive it. The file may be of another user.
        $mode = is_file($path) && ! is_writable($path) ? 're' : 'ce';
        $file = self::$files[$path] ?? fopen($path, $mode);

        if ($file === false) {
            return false;
        }

        self::$files[$path] = $file;

        return flock($file, LOCK_EX | LOCK_NB);
    }
}

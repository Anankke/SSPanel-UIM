<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\DB;
use App\Services\LegacyDatabase;
use App\Services\LegacyUpgrade;
use App\Services\Migrations;
use Closure;
use Illuminate\Cache\DatabaseLock;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Throwable;
use function array_diff;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function bin2hex;
use function count;
use function ctype_digit;
use function date;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_int;
use function is_writable;
use function preg_replace;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function str_replace;
use function trim;
use const ARRAY_FILTER_USE_KEY;
use const BASE_PATH;
use const PHP_EOL;

final class Migration extends Command
{
    public const EXIT_OK = 0;
    public const EXIT_FAILED = 1;
    public const EXIT_USAGE = 2;
    public const EXIT_LOCKED = 3;

    private const LOCK_TABLE = 'migration_locks';
    private const LOCK_SECONDS = 3600;

    public string $description = <<< END
├─=: php xcat Migration [版本]
│ ├─ <version> - 迁移至指定版本（只能前进），版本是 db/migrations 里文件名开头的数字
│ ├─ latest    - 迁移至最新版本，再运行 local/migrations 里站点自己的迁移；26.2 起的旧数据库会先接入
│ ├─ new       - 导入全新数据库（仅限空库，库非空时退出码 2），.config.php 里还是 ChangeMe 的 key、muKey 先换成随机值
│ ├─ 退出码：0 完成；1 某个迁移失败，之前的都已完成；2 参数、库状态或 .config.php 不对，库未改动；3 另一个迁移进程正在运行，库未改动
END;

    private Migrations $migrations;

    public function boot(): void
    {
        $this->migrations = new Migrations();
        $target = $this->parseTarget();

        if (is_int($target) && LegacyDatabase::version() !== null) {
            // People type the number of the release they come from.
            $target = 'latest';
        }

        LegacyUpgrade::resume();
        $this->check($target);
        LegacyUpgrade::begin();

        if ($target === 'new') {
            $this->setKeys();
        }

        $release = $this->lock();
        // Again, for what another migration did in between.
        $this->check($target);

        if (LegacyDatabase::version() !== null) {
            $this->adopt();
        }

        $files = $this->files($target);

        foreach ($files as $name => $path) {
            echo 'Running ' . $name . PHP_EOL;

            try {
                $this->migrations->run($path);
            } catch (Throwable $e) {
                $again = is_int($target) ? 'the same command' : '"php xcat Migration latest"';
                $this->fail($name, $e, $this->migrations->ran() === []
                    ? 'Drop and recreate the database empty, then run "php xcat Migration new" again.'
                    : 'The migrations before it have completed. Fix the cause, then run ' . $again . ' again: it starts '
                        . $name . ' again from its first statement. Only PostgreSQL and SQL Server take back what a failed migration did before it failed; on the others, if the re-run fails on that, restore the database backup taken before the upgrade and upgrade again.', $path);
            }
        }

        $release();

        echo 'Migration completed. ' . count($files) . ' file(s) processed.' . PHP_EOL
            . 'Current database version: ' . $this->migrations->version() . PHP_EOL;

        LegacyUpgrade::finish();
    }

    private function stop(string $message, int $code): never
    {
        echo $message . PHP_EOL;

        exit($code);
    }

    /**
     * @return int|string a version, "latest" or "new"
     */
    private function parseTarget(): int|string
    {
        $target = $this->argv[2] ?? null;

        if ($target === null) {
            $this->stop(trim($this->description), self::EXIT_USAGE);
        }

        if ($target === 'latest' || $target === 'new') {
            return $target;
        }

        if (ctype_digit($target)) {
            return (int) $target;
        }

        $this->stop('Illegal version argument.', self::EXIT_USAGE);
    }

    private function check(int|string $target): void
    {
        $problem = $this->problem($target);

        if ($problem !== null) {
            $this->stop($problem, self::EXIT_USAGE);
        }
    }

    private function problem(int|string $target): ?string
    {
        if (is_int($target) && ! in_array($target, array_map(Migrations::number(...), array_keys($this->migrations->files())), true)) {
            return 'Unknown migration version ' . $target . '.';
        }

        $schema = DB::schema();
        $tables = array_diff($schema->getTableListing($schema->getCurrentSchemaListing(), false), [self::LOCK_TABLE]);

        if ($target === 'new') {
            return $tables === [] ? null : 'Database is not empty, do not use "new" as version.';
        }

        if ($tables === []) {
            return 'The database is empty. Run "php xcat Migration new" first.';
        }

        $legacy = LegacyDatabase::version();

        return $legacy === null ? $this->versionProblem($target) : $this->legacyProblem($legacy);
    }

    private function versionProblem(int|string $target): ?string
    {
        $current = $this->migrations->version();

        if ($current === 0) {
            return 'The database has tables, but no migration of this program has completed on it. If "php xcat Migration new" failed here, drop and recreate the database empty and run it again.';
        }

        if (is_int($target) && $target < $current) {
            return 'The database is at version ' . $current . ' and cannot go back to ' . $target
                . '. Restore the backup taken before the upgrade instead.';
        }

        return null;
    }

    private function legacyProblem(int $version): ?string
    {
        if ($version < LegacyDatabase::OLDEST_VERSION) {
            return 'The database is at db_version ' . $version . '. Upgrade to 26.3.1 first, then to this version.';
        }

        return LegacyDatabase::isMariaDb()
            ? null
            : 'The database has a db_version but the server is not MariaDB, the only one that releases with a db_version ran on.';
    }

    /**
     * Only for a database that is still empty: another key logs everybody out, another muKey locks the nodes out.
     */
    private function setKeys(): void
    {
        $names = array_filter(['key', 'muKey'], static fn (string $name): bool => ($_ENV[$name] ?? '') === 'ChangeMe');

        if ($names === []) {
            return;
        }

        $file = BASE_PATH . '/config/.config.php';
        $config = (string) file_get_contents($file);
        $found = true;

        foreach ($names as $name) {
            $value = "\${1}'" . bin2hex(random_bytes(32)) . "'";
            $config = (string) preg_replace('/^(\s*\$_ENV\[\'' . $name . '\'\]\s*=\s*)([\'"])ChangeMe\2/m', $value, $config, -1, $count);
            $found = $found && $count > 0;
        }

        if (! $found || ! is_writable($file) || file_put_contents($file, $config) === false) {
            $this->stop(
                'config/.config.php still says ChangeMe for ' . implode(' and ', $names) . ', and random values could not be put there. Let this user write the file, or put a random string of your own in each, then run "php xcat Migration new" again. The database is as it was.',
                self::EXIT_USAGE
            );
        }

        echo 'config/.config.php now has a random ' . implode(' and ', $names) . '.' . PHP_EOL;
    }

    /**
     * @return Closure(): void releases the lock, which also happens when this process ends in another way
     */
    private function lock(): Closure
    {
        $this->createLockTable();
        $lock = new DatabaseLock(DB::connection(), self::LOCK_TABLE, 'migration', self::LOCK_SECONDS);

        if (! $lock->acquire()) {
            $expiration = (int) DB::table(self::LOCK_TABLE)->where('key', 'migration')->value('expiration');

            if (! LegacyUpgrade::calledByUpdateScript()) {
                // The other one may be at work on the tables that the backup would replace.
                LegacyUpgrade::leave();
            }

            $this->stop(
                'Another migration is running. If it was killed, its lock ends at ' . date('Y-m-d H:i:s', $expiration)
                    . ', or when you empty the table ' . self::LOCK_TABLE . '.',
                self::EXIT_LOCKED
            );
        }

        $release = static function () use (&$lock): void {
            try {
                $lock?->release();
                $lock = null;
            } catch (Throwable $e) {
                echo 'The lock in ' . self::LOCK_TABLE . ' was not released: ' . $e->getMessage() . PHP_EOL;
            }
        };
        register_shutdown_function($release);

        return $release;
    }

    private function createLockTable(): void
    {
        if (DB::schema()->hasTable(self::LOCK_TABLE)) {
            return;
        }

        try {
            DB::schema()->create(self::LOCK_TABLE, static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->string('owner');
                $table->unsignedBigInteger('expiration');
            });
        } catch (QueryException $e) {
            if (! DB::schema()->hasTable(self::LOCK_TABLE)) {
                throw $e;
            }
        }
    }

    private function adopt(): void
    {
        $files = $this->migrations->files();
        $baseline = (string) array_key_first($files);

        echo 'Database of an earlier release, db_version ' . LegacyDatabase::version() . '. Changing its tables:' . PHP_EOL;

        try {
            (new LegacyDatabase())->adopt((require $files[$baseline])->tables());
        } catch (Throwable $e) {
            $this->fail(
                'of the earlier database',
                $e,
                'Fix the cause, then run the same command again: it goes on where it stopped. To go back to the earlier release instead, restore the database backup taken before the upgrade.'
            );
        }

        $this->migrations->record($baseline);
        LegacyDatabase::forgetVersion();
    }

    /**
     * @return array<string, string> name => path of what is still to run
     */
    private function files(int|string $target): array
    {
        $files = $this->migrations->files();

        if (is_int($target)) {
            $files = array_filter(
                $files,
                static fn (string $name): bool => Migrations::number($name) <= $target,
                ARRAY_FILTER_USE_KEY
            );
        } else {
            $files += $this->migrations->localFiles();
        }

        return $this->migrations->pending($files);
    }

    private function fail(string $name, Throwable $e, string $advice, string $path = ''): never
    {
        $message = PHP_EOL . 'Migration ' . $name . ' failed: ' . $e::class . ': ' . $e->getMessage() . PHP_EOL
            . '  at ' . $this->location($e, (string) realpath($path)) . PHP_EOL;

        if ($e instanceof QueryException) {
            $message .= '  SQL: ' . $e->getSql() . PHP_EOL;
        }

        $this->stop($message . $advice, self::EXIT_FAILED);
    }

    private function location(Throwable $e, string $migration): string
    {
        $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());

        foreach ($frames as $frame) {
            if (isset($frame['file'], $frame['line']) && $frame['file'] === $migration) {
                return $this->relative($frame['file']) . ':' . $frame['line'];
            }
        }

        return $this->relative($e->getFile()) . ':' . $e->getLine();
    }

    private function relative(string $path): string
    {
        return str_replace(realpath(BASE_PATH) . '/', '', $path);
    }
}

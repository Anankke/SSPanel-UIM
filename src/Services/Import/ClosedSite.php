<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Backup;
use App\Services\DB;
use App\Services\Maintenance;
use App\Services\ProcessLock;
use App\Services\TableLocks;
use RuntimeException;
use function array_any;
use function array_diff;
use function array_map;
use function array_pad;
use function bin2hex;
use function date;
use function explode;
use function fflush;
use function flock;
use function fopen;
use function ftruncate;
use function function_exists;
use function fwrite;
use function ignore_user_abort;
use function implode;
use function is_file;
use function pcntl_signal;
use function putenv;
use function random_bytes;
use function realpath;
use function register_shutdown_function;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function sleep;
use function str_contains;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function unlink;
use const BASE_PATH;
use const LOCK_EX;
use const LOCK_NB;
use const PHP_EOL;
use const SIG_IGN;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;

/**
 * The site while an import runs: nobody else gets in, and unless the import ends well, what was there before comes back.
 *
 * The file is that of update.sh, line by line: the key that lets its own processes in, whether the database has been
 * emptied, a revision, the backup, and what to tell people. Whoever made it holds a lock on it.
 */
final class ClosedSite
{
    private const FILE = BASE_PATH . '/storage/maintenance';
    private const UNTOUCHED = Maintenance::WHOLE;
    private const EMPTIED = Maintenance::IMPORTING;
    private const TITLE = 'V2board import ';
    // What a migration puts in by itself.
    private const TABLES_OF_MIGRATIONS = ['migrations', 'migration_locks', 'scheduled_job'];
    private const CRON_TAKES = 900;

    private static int $requests_take = 5;

    private readonly string $key;
    private string $backup = '';
    private bool $is_emptied = false;
    private bool $is_open = false;

    /**
     * @param resource $file
     */
    private function __construct(private $file)
    {
        $this->key = bin2hex(random_bytes(16));
        putenv('SSPANEL_MAINTENANCE=' . $this->key);
        register_shutdown_function($this->giveUp(...));
        $this->note('');
    }

    /**
     * Sees to what an import that was killed has left, as far as that goes without the administrator.
     *
     * @param bool $goes_on whether another import comes next
     *
     * @throws ImportRefused
     */
    public static function tidy(bool $goes_on): void
    {
        if (! is_file(self::FILE)) {
            return;
        }

        $lines = self::read(self::lock());

        if ($lines[0] !== '' && ! str_contains($lines[4], self::TITLE)) {
            throw new ImportRefused($lines[1] === Maintenance::RESTORING
                ? $lines[4]
                : '网站正在升级，没有运行。升级中途断了的话，请先再运行一次 ./update.sh');
        }

        if ($lines[1] === self::EMPTIED && $lines[3] !== '') {
            throw new ImportRefused('上一次重新搬断在半路。' . self::howToRestore($lines[3]) . '。还原以后网站会自己打开，再重新搬');
        }

        if ($lines[1] === self::EMPTIED && ! $goes_on) {
            throw new ImportRefused('上一次搬断在建表的半路，请先重新跑一次 import');
        }

        if ($lines[1] === self::EMPTIED) {
            self::dropHalfMadeTables();
        }

        self::remove();
    }

    /**
     * @throws ImportRefused
     */
    public static function checkThatNoneRuns(): void
    {
        if (is_file(self::FILE)) {
            self::lock();
        }
    }

    /**
     * @throws ImportRefused
     */
    public static function close(): self
    {
        $site = new self(self::lock());
        echo '网站先关上，等正在处理的请求和定时任务结束' . PHP_EOL;
        sleep(self::$requests_take);

        if (! ProcessLock::take(ProcessLock::CRON, self::CRON_TAKES)) {
            throw new ImportRefused('这一轮定时任务一直没有结束，没有动新站的库。请看看它卡在哪里，再重新跑');
        }

        return $site;
    }

    /**
     * From here on the database is worth nothing until the import is through.
     *
     * @throws ImportRefused
     */
    public function empty(string $backup): void
    {
        $this->note($backup, self::EMPTIED);
        $this->backup = $backup;
        $this->is_emptied = true;
        (new Backup())->clear();
    }

    /**
     * There is not a table yet, so there is nothing to go back to.
     *
     * @throws ImportRefused
     */
    public function makesTables(): void
    {
        $this->note('', self::EMPTIED);
        $this->is_emptied = true;
    }

    public function open(): void
    {
        $this->is_open = true;
        self::remove();
    }

    /**
     * In the Docker image it is a link to the data volume, which the cron container has too.
     */
    private static function remove(): void
    {
        unlink((string) realpath(self::FILE));
    }

    private function giveUp(): void
    {
        if ($this->is_open) {
            return;
        }

        if ($this->is_emptied) {
            ignore_user_abort(true);

            if (function_exists('pcntl_signal')) {
                foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
                    pcntl_signal($signal, SIG_IGN);
                }
            }

            try {
                DB::connection()->rollBack(0);
                $this->backup === '' ? self::dropHalfMadeTables() : (new Backup())->restore($this->backup);
            } catch (RuntimeException $e) {
                $reason = TableLocks::explain($e) ?? $e->getMessage();
                echo $this->backup === ''
                    ? '建了一半的表没有清掉：' . $reason . PHP_EOL . '重新跑一次 import 就行' . PHP_EOL
                    : '新站的库已经清空，还原又没有做成：' . $reason . PHP_EOL . self::howToRestore($this->backup) . PHP_EOL;

                return;
            }

            echo '新站已经还原成搬之前的样子。上面要是有叫你删库重来的话，不用照做' . PHP_EOL;
        }

        $this->open();
    }

    /**
     * @throws ImportRefused
     */
    private function note(string $backup, string $state = self::UNTOUCHED): void
    {
        $note = implode(PHP_EOL, [
            $this->key,
            $state,
            '',
            $backup,
            date('Y-m-d H:i:s') . ' ' . self::TITLE . '关上了网站，它跑完就会打开。它要是已经不在跑了：',
            $backup === '' ? '重新跑一次它就行' : self::howToRestore($backup),
            '',
        ]);
        ftruncate($this->file, 0);
        rewind($this->file);

        // The site is only closed as long as the file says something.
        if (fwrite($this->file, $note) !== strlen($note) || ! fflush($this->file)) {
            throw new ImportRefused('写不进 storage/maintenance，磁盘可能满了，没有动新站的库');
        }
    }

    /**
     * Somebody may have put a site of his own in there since.
     */
    private static function dropHalfMadeTables(): void
    {
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();
        $own = array_map(static fn (string $table): string => $prefix . $table, self::TABLES_OF_MIGRATIONS);
        $tables = array_diff(DB::schema()->getTableListing(DB::schema()->getCurrentSchemaListing(), false), $own);
        // The listing has the prefix in the names already.
        $is_filled = $connection->withoutTablePrefix(
            static fn (): bool => array_any($tables, static fn (string $table): bool => $connection->table($table)->exists())
        );

        if (! $is_filled) {
            (new Backup())->clear();
        }
    }

    private static function howToRestore(string $backup): string
    {
        return '新站的库已经清空，请先用备份还原：php xcat Restore ' . str_replace(BASE_PATH . '/', '', $backup);
    }

    /**
     * @return resource
     *
     * @throws ImportRefused
     */
    private static function lock()
    {
        set_error_handler(static fn (): bool => true);
        $file = fopen(self::FILE, 'c+');
        restore_error_handler();

        if ($file === false) {
            throw new ImportRefused('写不了 storage/maintenance，关不上网站，没有动新站的库。请换成能写 storage 目录的用户来跑');
        }

        if (! flock($file, LOCK_EX | LOCK_NB)) {
            throw new ImportRefused('另一个 V2board import 还在跑，没有动新站的库');
        }

        return $file;
    }

    /**
     * @param resource $file
     *
     * @return array<int, string> at least five lines
     */
    private static function read($file): array
    {
        return array_pad(explode("\n", (string) stream_get_contents($file)), 5, '');
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Command\Migration;
use App\Command\Tool;
use Closure;
use function array_any;
use function basename;
use function clearstatcache;
use function escapeshellarg;
use function explode;
use function file_get_contents;
use function function_exists;
use function getenv;
use function is_dir;
use function is_file;
use function passthru;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function posix_geteuid;
use function posix_kill;
use function register_shutdown_function;
use function str_contains;
use const BASE_PATH;
use const SIG_DFL;
use const SIG_IGN;
use const SIGINT;
use const SIGTERM;

/**
 * The update.sh of 26.3 and earlier neither closes the site nor makes a backup, and does not put the database back. When
 * it runs the new xcat Update and Migration, or somebody does by hand, these have the new update.sh do that.
 */
final class LegacyUpgrade
{
    private const int KILL = 9;

    private static bool $running = false;
    private static string $way_back = '';

    /**
     * Before the first change. If this process ends without leave() or finish(), everything goes back.
     */
    public static function begin(): void
    {
        if (self::$running || ! self::applies()) {
            return;
        }

        // Now, as the caller may be gone when it is needed.
        self::$way_back = self::wayBack();
        self::onStop(static fn (int $signal): never => exit(128 + $signal));

        if (! Maintenance::isUpgrading() && ! self::updateScript('close ' . self::$way_back)) {
            exit(1);
        }

        self::$running = true;
        // Only after the shutdown functions that are registered later, which still need the new code and database.
        register_shutdown_function(static fn () => register_shutdown_function(self::undo(...)));

        if (self::hasSignals()) {
            pcntl_async_signals(true);
            pcntl_signal_dispatch();
        }
    }

    /**
     * Goes on with what another process has begun, if one has.
     */
    public static function resume(): void
    {
        if (is_file(BASE_PATH . '/storage/maintenance')) {
            self::begin();
        }
    }

    /**
     * The site stays closed for another process to go on.
     */
    public static function leave(): void
    {
        if (! self::$running) {
            return;
        }

        self::$running = false;
        self::onStop(null);
    }

    public static function finish(): void
    {
        if (! self::$running) {
            return;
        }

        // The site opens next, before the caller gets to this.
        (new Tool(['xcat', 'Tool', 'importSetting']))->boot();
        self::onStop(null, ignore: true);
        self::$running = false;
        self::updateScript('done');
    }

    /**
     * The update.sh of 26.4.0 leaves what root has written to root. For the last command that it runs.
     */
    public static function giveBack(): void
    {
        if (posix_geteuid() === 0 && self::calledByUpdateScript()) {
            self::updateScript('give-back');
        }
    }

    public static function calledByUpdateScript(): bool
    {
        return str_contains((string) file_get_contents('/proc/' . self::parent() . '/cmdline'), 'update.sh');
    }

    private static function applies(): bool
    {
        return getenv('SSPANEL_MAINTENANCE') === false
            && is_dir(BASE_PATH . '/.git')
            && LegacyDatabase::version() !== null;
    }

    /**
     * The code goes back as well if that is what the caller does next. By hand it stays.
     */
    private static function wayBack(): string
    {
        return self::calledByUpdateScript() ? 'undo' : 'restore';
    }

    private static function undo(): void
    {
        if (! self::$running) {
            return;
        }

        self::onStop(null, ignore: true);
        // Restore waits for it.
        ProcessLock::releaseAll();
        self::updateScript(self::$way_back);
        clearstatcache();

        if (! is_file(BASE_PATH . '/storage/maintenance')) {
            // For any other code the update.sh of 26.3 says that the backup has to be restored.
            exit(Migration::EXIT_USAGE);
        }

        $caller = self::callingScript();

        if ($caller !== null) {
            posix_kill($caller, self::KILL);
        }
    }

    private static function callingScript(): ?int
    {
        $parent = self::parent();
        $arguments = explode("\0", (string) file_get_contents("/proc/{$parent}/cmdline"));

        return array_any($arguments, static fn (string $argument): bool => basename($argument) === 'update.sh') ? $parent : null;
    }

    private static function parent(): int
    {
        return (int) explode(' ', (string) file_get_contents('/proc/self/stat'))[3];
    }

    /**
     * @param Closure(int): never|null $do
     */
    private static function onStop(?Closure $do, bool $ignore = false): void
    {
        if (self::hasSignals()) {
            $handler = $do ?? ($ignore ? SIG_IGN : SIG_DFL);
            pcntl_signal(SIGINT, $handler);
            pcntl_signal(SIGTERM, $handler);
        }
    }

    private static function hasSignals(): bool
    {
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals') && function_exists('pcntl_signal_dispatch');
    }

    private static function updateScript(string $step): bool
    {
        // Without exec Ctrl-C ends the shell that PHP starts, and what update.sh says is lost.
        passthru('exec bash ' . escapeshellarg(BASE_PATH . '/update.sh') . ' from-xcat ' . $step, $code);

        return $code === 0;
    }
}

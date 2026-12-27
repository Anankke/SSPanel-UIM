<?php

declare(strict_types=1);

namespace App\Services;

use App\Command\Migration;
use App\Command\Tool;
use function clearstatcache;
use function escapeshellarg;
use function explode;
use function file_get_contents;
use function getenv;
use function is_dir;
use function is_file;
use function passthru;
use function posix_geteuid;
use function register_shutdown_function;
use function str_contains;
use const BASE_PATH;

/**
 * The update.sh of 26.3 and earlier neither closes the site nor makes a backup, and does not put the database back. When
 * it runs the new xcat Update and Migration, or somebody does by hand, these have the new update.sh do that.
 */
final class LegacyUpgrade
{
    private static bool $running = false;

    /**
     * Before the first change. If this process ends without leave() or finish(), everything goes back.
     */
    public static function begin(): void
    {
        if (self::$running || ! self::applies()) {
            return;
        }

        if (! self::updateScript('close ' . self::wayBack())) {
            exit(1);
        }

        self::$running = true;
        // Only after the shutdown functions that are registered later, which still need the new code and database.
        register_shutdown_function(static fn () => register_shutdown_function(self::undo(...)));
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
        self::$running = false;
    }

    public static function finish(): void
    {
        if (! self::$running) {
            return;
        }

        // The site opens next, before the caller gets to this.
        (new Tool(['xcat', 'Tool', 'importSetting']))->boot();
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
        $parent = explode(' ', (string) file_get_contents('/proc/self/stat'))[3];

        return str_contains((string) file_get_contents("/proc/{$parent}/cmdline"), 'update.sh');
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

        // Restore waits for it.
        ProcessLock::releaseAll();
        self::updateScript(self::wayBack());
        clearstatcache();

        if (! is_file(BASE_PATH . '/storage/maintenance')) {
            // For any other code the update.sh of 26.3 says that the backup has to be restored.
            exit(Migration::EXIT_USAGE);
        }
    }

    private static function updateScript(string $step): bool
    {
        passthru('bash ' . escapeshellarg(BASE_PATH . '/update.sh') . ' from-xcat ' . $step, $code);

        return $code === 0;
    }
}

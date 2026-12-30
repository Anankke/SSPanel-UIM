<?php

declare(strict_types=1);

namespace App\Services;

use function array_pad;
use function bin2hex;
use function chmod;
use function file;
use function file_put_contents;
use function getenv;
use function implode;
use function in_array;
use function is_file;
use function is_link;
use function putenv;
use function random_bytes;
use function realpath;
use function unlink;
use const BASE_PATH;
use const FILE_IGNORE_NEW_LINES;
use const PHP_EOL;

/**
 * storage/maintenance, which closes the site while it is there. update.sh writes and reads the same lines: the key that
 * public/index.php and xcat let through, how far it is, the revision and the backup to go back to, then words for people.
 */
final class Maintenance
{
    // Nothing is half done: whoever finds the file may open the site.
    public const WHOLE = 'no';
    public const RESTORING = 'restore';
    // An import has emptied the database, see Import\ClosedSite.
    public const IMPORTING = 'import';

    private const UPGRADING = ['yes', 'reopened'];

    private const FILE = BASE_PATH . '/storage/maintenance';
    private const KEY = 'SSPANEL_MAINTENANCE';

    /**
     * Whether a process that has the key runs this one, and opens the site when it is done
     */
    public static function isOfCaller(): bool
    {
        return (string) getenv(self::KEY) !== '';
    }

    public static function state(): ?string
    {
        return self::lines()[1] ?? null;
    }

    public static function isUpgrading(): bool
    {
        return in_array(self::state(), self::UPGRADING, true);
    }

    public static function backup(): string
    {
        return self::lines()[3] ?? '';
    }

    public static function advice(): string
    {
        return self::lines()[4] ?? '';
    }

    /**
     * In the Docker image it is a link to the data volume, which the services have in common.
     */
    public static function isShared(): bool
    {
        return is_link(self::FILE);
    }

    /**
     * @param string $advice what to do if the process that has closed the site is not running any more
     */
    public static function close(string $state, string $backup, string $advice): void
    {
        if (! self::isOfCaller()) {
            putenv(self::KEY . '=' . bin2hex(random_bytes(16)));
        }

        file_put_contents(self::FILE, implode(PHP_EOL, [getenv(self::KEY), $state, '', $backup, $advice, '']));
        // The web server has to read it, whatever the umask of root is.
        chmod(self::FILE, 0644);
    }

    /**
     * For a process that goes on with what another one has left
     */
    public static function takeOver(): void
    {
        $lines = self::lines();

        if ($lines !== null) {
            putenv(self::KEY . '=' . $lines[0]);
        }
    }

    public static function open(): void
    {
        $file = realpath(self::FILE);

        if ($file !== false) {
            unlink($file);
        }

        putenv(self::KEY);
    }

    /**
     * @return array<int, string>|null
     */
    private static function lines(): ?array
    {
        return is_file(self::FILE) ? array_pad(file(self::FILE, FILE_IGNORE_NEW_LINES) ?: [], 5, '') : null;
    }
}

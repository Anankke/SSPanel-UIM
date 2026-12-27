<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use DateTimeImmutable;
use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function basename;
use function count;
use function explode;
use function file;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function in_array;
use function is_file;
use function is_link;
use function max;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function sort;
use function trim;
use function unlink;
use const BASE_PATH;
use const FILE_IGNORE_NEW_LINES;
use const PHP_EOL;

/**
 * Deletes the old ones of the backups that upgrades have made. The names that they get when they are made tell them from
 * those of people, so that one that has been renamed stays, like all that 26.4.0 and 26.4.1 have made. Nothing is deleted
 * as long as anything about them is in doubt.
 */
final class UpgradeBackups
{
    private const KEPT = 2;
    private const KEPT_DAYS = 30;
    // More than the last two, so that a time in which the clock was wrong still shows after some upgrades.
    private const RECORDED = 10;

    private readonly string $directory;
    // One line for each of the last upgrades that have succeeded: the name of the backup from before it.
    private readonly string $record;

    public function __construct(string $root = BASE_PATH)
    {
        $this->directory = $root . '/storage/backups/';
        $this->record = $this->directory . 'upgraded';
    }

    /**
     * @param string $path the backup from before an upgrade that has succeeded
     *
     * @return list<string> what there is to say about it
     */
    public function finish(string $path): array
    {
        $name = basename($path);

        if (! $this->isBackup($name)) {
            return [];
        }

        $before = $this->lines();
        $others = array_values(array_filter($before, fn (string $line): bool => $line !== $name && $this->isBackup($line)));
        $succeeded = array_slice([...$others, $name], -self::RECORDED);
        $is_sound = array_filter($before, fn (string $line): bool => ! $this->isBackup($line)) === [];

        if (! $this->write($succeeded) || ! $is_sound || count($succeeded) < self::KEPT || $this->isInDoubt($succeeded)) {
            return [];
        }

        $kept = [...array_slice($succeeded, -self::KEPT), $this->wayBack()];
        $said = [];

        foreach ($this->names() as $old) {
            if ($this->isDue($old) && ! in_array($old, $kept, true)) {
                $said[] = self::quietly(fn (): bool => unlink($this->directory . $old))
                    ? '删掉了旧的升级备份：storage/backups/' . $old
                    : '没能删掉旧备份 storage/backups/' . $old . '，不影响升级，可以自己删';
            }
        }

        $this->write(array_filter($succeeded, $this->isBackup(...)));

        return $said;
    }

    /**
     * After a restore by hand nobody can tell which upgrades still count: the next one may well bring back what this one took.
     */
    public function forget(): void
    {
        if (file_exists($this->record)) {
            $this->write([]);
        }
    }

    /**
     * What has happened since this backup is undone, so upgrades from there on do not count any more.
     */
    public function goBackTo(string $path): void
    {
        $before = $this->lines();

        foreach ($before as $number => $name) {
            if ($name === basename($path)) {
                $this->write(array_slice($before, 0, $number));

                return;
            }
        }
    }

    /**
     * @param list<string> $succeeded
     */
    private function isInDoubt(array $succeeded): bool
    {
        $made = array_map(self::madeAt(...), $succeeded);
        $in_order = $made;
        sort($in_order);

        return $made !== $in_order
            // The clock is or was wrong.
            || max([0, ...array_map(self::madeAt(...), $this->names())]) > (new DateTimeImmutable())->getTimestamp()
            || $this->wayBack() !== '' && ! $this->isBackup($this->wayBack());
    }

    private function isDue(string $name): bool
    {
        return preg_match('/^(' . Backup::UPGRADE . '|' . Backup::FAILED . ')-/', $name) === 1
            && self::madeAt($name) < (new DateTimeImmutable('-' . self::KEPT_DAYS . ' days'))->getTimestamp();
    }

    private function isBackup(string $name): bool
    {
        return self::madeAt($name) !== null && is_file($this->directory . $name) && ! is_link($this->directory . $name);
    }

    /**
     * @return int|null null if this is not the name of a backup
     */
    private static function madeAt(string $name): ?int
    {
        $kinds = implode('|', [Backup::BY_HAND, Backup::UPGRADE, Backup::FAILED]);

        if (preg_match('/^(?:' . $kinds . ')-(\d{8}-\d{6})\.zip$/D', $name, $match) !== 1) {
            return null;
        }

        $made = DateTimeImmutable::createFromFormat('Ymd-His', $match[1]);

        // 20260230 would be the second of March.
        return $made === false || $made->format('Ymd-His') !== $match[1] ? null : $made->getTimestamp();
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_values(array_filter(array_map(basename(...), glob($this->directory . '*.zip') ?: []), $this->isBackup(...)));
    }

    private function wayBack(): string
    {
        $file = $this->directory . 'last-update';

        return is_file($file) ? basename(explode(' ', trim((string) file_get_contents($file)))[1] ?? '?') : '';
    }

    /**
     * @return array<int, string>
     */
    private function lines(): array
    {
        if (! file_exists($this->record)) {
            return [];
        }

        // One that cannot be read counts as a line that says nothing.
        $lines = self::quietly(fn (): array|false => file($this->record, FILE_IGNORE_NEW_LINES));

        return $lines === false ? [''] : $lines;
    }

    /**
     * @param array<int, string> $names
     */
    private function write(array $names): bool
    {
        $text = $names === [] ? '' : implode(PHP_EOL, $names) . PHP_EOL;

        return self::quietly(fn (): bool => file_put_contents($this->record, $text) !== false && file_get_contents($this->record) === $text);
    }

    /**
     * @template T
     *
     * @param Closure(): T $do
     *
     * @return T
     */
    private static function quietly(Closure $do): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $do();
        } finally {
            restore_error_handler();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use function array_pad;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function in_array;
use function is_file;
use function trim;
use function unlink;
use const BASE_PATH;
use const VERSION;

final class ImageUpgrade
{
    // Never add it to settings.json: older images only take it out because importSetting does not know it.
    public const MARK = 'upgrade_backup';

    private const RECORD = BASE_PATH . '/storage/backups/last-update';

    public static function isDockerSite(): bool
    {
        return getenv('SSPANEL_BASE_URL') !== false || getenv('SSPANEL_BASE_URL_FILE') !== false;
    }

    public static function command(string $version): string
    {
        return "sed -i '/^[^#]*SSPANEL_VERSION *=[^#a-z]*[0-9<]/s/=.*/={$version}/' .env && docker compose pull && docker compose up -d";
    }

    public static function versionBefore(string $last): string
    {
        if (LegacyDatabase::version() === null) {
            return $last;
        }

        // The settings of 26.3.0 and 26.3.1 are the same.
        return (new Config())->where('item', 'mailkube_api_key')->exists() ? '26.3.2' : '26.3.1';
    }

    /** @return array{version: string, backup: string|null}|null */
    public static function wayBack(string $last): ?array
    {
        [$version, $backup, $target] = array_pad(is_file(self::RECORD) ? explode(' ', trim((string) file_get_contents(self::RECORD))) : [], 3, '');
        $begun = $last === VERSION && LegacyDatabase::version() === null
            || self::backup() === $backup || Maintenance::state() === Maintenance::RESTORING;

        if ($target === VERSION && $begun && is_file(BASE_PATH . '/' . $backup)) {
            return ['version' => $version, 'backup' => $backup];
        }

        $version = self::versionBefore($last);

        return in_array($version, ['', VERSION], true) ? null : ['version' => $version, 'backup' => null];
    }

    public static function forget(): void
    {
        if (is_file(self::RECORD)) {
            unlink(self::RECORD);
        }
    }

    public static function backup(): ?string
    {
        if (! DB::schema()->hasTable('config')) {
            return null;
        }

        $path = (new Config())->where('item', self::MARK)->value('value');

        return $path !== null && is_file(BASE_PATH . '/' . $path) ? $path : null;
    }

    public static function begin(string $backup, string $version): void
    {
        if ($version === '') {
            self::forget();
        } elseif ($version !== VERSION) {
            file_put_contents(self::RECORD, implode(' ', [$version, $backup, VERSION]));
        }

        (new Config())->newQuery()->updateOrInsert(['item' => self::MARK], [
            'value' => $backup,
            'class' => '',
            'is_public' => 0,
            'type' => 'string',
            'default' => '',
            'mark' => '',
        ]);
    }

    public static function finish(): void
    {
        (new Config())->where('item', self::MARK)->delete();
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\User;
use function array_key_exists;
use function in_array;
use function json_encode;

/**
 * Settings that .config.php held up to 26.3. Can go once no site upgrades from 26.3 or earlier any more.
 *
 * @phpstan-import-type Setting from Config
 */
final class LegacyConfigFile
{
    private const CLASSES = ['site', 'account', 'node', 'limit', 'template', 'download'];
    // The .config.php of a Docker site took what it did not set from the image, where these used to be on.
    private const FORMERLY_ON = ['enable_login_bind_ip', 'enable_login_bind_device'];

    /**
     * @param Setting $setting
     *
     * @return string|null what the .config.php of this site says, as the config table stores it
     */
    public static function value(array $setting): ?string
    {
        if (! in_array($setting['class'], self::CLASSES) || ! array_key_exists($setting['item'], $_ENV)) {
            return null;
        }

        $value = $_ENV[$setting['item']];

        return match ($setting['type']) {
            'bool' => $value ? '1' : '0',
            'int' => (string) (int) $value,
            'array' => (string) json_encode((array) $value),
            default => (string) $value,
        };
    }

    /**
     * @param Setting $setting of Config::shipped()
     *
     * @return string what it starts with in the table of this site
     */
    public static function firstValue(array $setting): string
    {
        return in_array($setting['item'], self::FORMERLY_ON) && self::value($setting) === null && User::query()->exists()
            ? '1'
            : $setting['value'];
    }

    /**
     * Into the table with them, before xcat Update takes them out of .config.php.
     *
     * @return list<string>
     */
    public static function adopt(): array
    {
        $adopted = [];

        foreach (Config::shipped() as $item => $setting) {
            if (self::value($setting) !== null) {
                (new Config())->newQuery()->updateOrInsert(['item' => $item], $setting);
                $adopted[] = $item;
            }
        }

        Config::reload();

        return $adopted;
    }
}

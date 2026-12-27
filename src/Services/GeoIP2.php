<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use danielsreichenbach\GeoIP2Update\Client;
use Exception;
use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use MaxMind\Db\Reader as Database;
use MaxMind\Db\Reader\InvalidDatabaseException;
use RuntimeException;
use function array_map;
use function array_unique;
use function implode;
use function is_dir;
use function is_file;
use function min;
use function mkdir;
use function unlink;
use const BASE_PATH;

final class GeoIP2
{
    public const JOB = 'geoip_update';

    private const EDITIONS = ['GeoLite2-City', 'GeoLite2-Country'];
    /** Not in git, which would put the shipped databases back with every upgrade. In the data volume of a Docker site. */
    private const DOWNLOADED = BASE_PATH . '/storage/geoip';

    private Reader $city_reader;
    private Reader $country_reader;

    /**
     * @throws InvalidDatabaseException
     */
    public function __construct()
    {
        $this->city_reader = new Reader(self::path('GeoLite2-City'));
        $this->country_reader = new Reader(self::path('GeoLite2-Country'));
    }

    public static function isConfigured(): bool
    {
        return Config::obtain('maxmind_license_key') !== '';
    }

    public static function updatesItself(): bool
    {
        return self::isConfigured() && Config::obtain('maxmind_account_id') !== '';
    }

    /**
     * When the older of the two was made.
     *
     * @throws Exception
     */
    public static function builtAt(): int
    {
        return min(array_map(
            static fn (string $edition): int => (new Database(self::path($edition)))->metadata()->buildEpoch,
            self::EDITIONS
        ));
    }

    /**
     * Asks MaxMind for the date of each database, which does not count towards its 30 downloads a day, and downloads only a
     * newer one. That is unpacked beside the old one and renamed over it.
     *
     * @throws Exception
     */
    public static function update(): void
    {
        if (! is_dir(self::DOWNLOADED) && ! mkdir(self::DOWNLOADED)) {
            throw new RuntimeException('建不了目录 ' . self::DOWNLOADED);
        }

        foreach (self::EDITIONS as $edition) {
            $version = self::DOWNLOADED . "/{$edition}/VERSION.txt";

            if (is_file($version) && ! self::isReadable(self::DOWNLOADED . "/{$edition}/{$edition}.mmdb")) {
                unlink($version);
            }
        }

        $client = new Client([
            'account_id' => Config::obtain('maxmind_account_id'),
            'license_key' => Config::obtain('maxmind_license_key'),
            'dir' => self::DOWNLOADED,
            'editions' => self::EDITIONS,
        ]);
        $client->run();

        if ($client->errors() !== []) {
            throw new RuntimeException(implode('；', array_unique($client->errors())));
        }
    }

    /**
     * @throws AddressNotFoundException
     * @throws InvalidDatabaseException
     */
    public function getCity(string $ip): ?string
    {
        $record = $this?->city_reader?->city($ip);
        return $record?->city?->names[Config::obtain('geoip_locale')] ?? $record?->city?->name;
    }

    /**
     * @throws AddressNotFoundException
     * @throws InvalidDatabaseException
     */
    public function getCountry(string $ip): ?string
    {
        $record = $this?->country_reader?->country($ip);
        return $record?->country?->names[Config::obtain('geoip_locale')] ?? $record?->country?->name;
    }

    private static function path(string $edition): string
    {
        $file = "/{$edition}/{$edition}.mmdb";

        return is_file(self::DOWNLOADED . $file) ? self::DOWNLOADED . $file : BASE_PATH . '/storage' . $file;
    }

    private static function isReadable(string $file): bool
    {
        try {
            new Database($file);

            return true;
        } catch (Exception) {
            return false;
        }
    }
}

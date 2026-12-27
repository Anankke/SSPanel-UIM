<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\LegacyConfigFile;
use App\Services\Node\PushNotice;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use JsonException;
use function array_filter;
use function array_keys;
use function array_map;
use function file_get_contents;
use function glob;
use function is_array;
use function json_decode;
use function json_encode;
use const BASE_PATH;
use const JSON_THROW_ON_ERROR;

/**
 * Read once per process. Every write goes through set(); whoever adds or removes rows calls reload() afterwards.
 *
 * @phpstan-type Setting array{
 *     item: string, value: string, class: string, is_public: int, type: string, default: string, mark: string
 * }
 *
 * @property int    $id
 * @property string $item
 * @property string $value
 * @property string $class
 * @property string $is_public
 * @property string $type
 * @property string $default
 * @property string $mark
 *
 * @mixin Builder
 */
final class Config extends Model
{
    protected $connection = 'default';
    protected $table = 'config';

    /**
     * @var array<string, array{value: bool|int|array<mixed>|string, class: string, is_public: bool, type: string}>|null
     */
    private static ?array $settings = null;

    /**
     * @var array<string, Setting>|null
     */
    private static ?array $shipped = null;

    /**
     * @return bool|int|array<mixed>|string '' if there is no such setting
     */
    public static function obtain(string $item): bool|int|array|string
    {
        $setting = self::settings()[$item] ?? null;

        if ($setting !== null) {
            return $setting['value'];
        }

        // Not in the table until xcat Tool importSetting has run
        $shipped = self::shipped()[$item] ?? null;

        return $shipped === null ? '' : self::convert($shipped['value'], $shipped['type']);
    }

    /**
     * The settings of config/settings.json and local/settings.json, with what the .config.php of an older site says
     *
     * @return array<string, Setting> by item
     *
     * @throws JsonException
     */
    public static function shipped(): array
    {
        if (self::$shipped === null) {
            $shipped = [];

            foreach ([BASE_PATH . '/config/settings.json', ...(glob(BASE_PATH . '/local/settings.json') ?: [])] as $file) {
                foreach (json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) as $setting) {
                    $setting['value'] = LegacyConfigFile::value($setting) ?? $setting['value'];
                    $shipped[$setting['item']] = $setting;
                }
            }

            self::$shipped = $shipped;
        }

        return self::$shipped;
    }

    /**
     * @return array<string, bool|int|array<mixed>|string>
     */
    public static function getClass(string $class): array
    {
        return self::values(static fn (array $setting): bool => $setting['class'] === $class);
    }

    /**
     * @return list<string>
     */
    public static function getItemListByClass(string $class): array
    {
        return array_keys(self::getClass($class));
    }

    /**
     * @return array<string, bool|int|array<mixed>|string>
     */
    public static function getPublicConfig(): array
    {
        return self::values(static fn (array $setting): bool => $setting['is_public']);
    }

    public static function set(string $item, mixed $value): bool
    {
        $value = is_array($value) ? json_encode($value) : $value;

        try {
            (new Config())->where('item', $item)->update(['value' => $value]);
        } catch (QueryException) {
            return false;
        }

        self::reload();
        PushNotice::due();

        return true;
    }

    /**
     * Runs $do as if these had been saved, in this process only.
     *
     * @template T
     *
     * @param array<string, string> $values
     * @param callable(): T $do
     *
     * @return T
     */
    public static function using(array $values, callable $do): mixed
    {
        $settings = self::settings();

        foreach ($values as $item => $value) {
            if (isset($settings[$item])) {
                $settings[$item]['value'] = self::convert($value, $settings[$item]['type']);
            }
        }

        self::$settings = $settings;

        try {
            return $do();
        } finally {
            self::reload();
        }
    }

    /**
     * Also for what other processes write while a long one runs.
     */
    public static function reload(): void
    {
        self::$settings = null;
    }

    /**
     * @param callable(array{value: bool|int|array<mixed>|string, class: string, is_public: bool, type: string}): bool $filter
     *
     * @return array<string, bool|int|array<mixed>|string>
     */
    private static function values(callable $filter): array
    {
        return array_map(
            static fn (array $setting): bool|int|array|string => $setting['value'],
            array_filter(self::settings(), $filter)
        );
    }

    /**
     * @return array<string, array{value: bool|int|array<mixed>|string, class: string, is_public: bool, type: string}>
     */
    private static function settings(): array
    {
        if (self::$settings === null) {
            self::$settings = [];

            // Without a model for each row, which takes ten times as long, and every request reads them
            foreach (self::query()->toBase()->orderBy('id')->get(['item', 'value', 'class', 'is_public', 'type']) as $row) {
                self::$settings[$row->item] = [
                    'value' => self::convert((string) $row->value, $row->type),
                    'class' => (string) $row->class,
                    'is_public' => (bool) $row->is_public,
                    'type' => $row->type,
                ];
            }
        }

        return self::$settings;
    }

    /**
     * @return bool|int|array<mixed>|string
     */
    private static function convert(string $value, string $type): bool|int|array|string
    {
        return match ($type) {
            'bool' => (bool) $value,
            'int' => (int) $value,
            'array' => (array) json_decode($value),
            default => $value,
        };
    }
}

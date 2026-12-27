<?php

declare(strict_types=1);

namespace App\Services\Import;

use Closure;
use stdClass;
use function array_column;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_map;
use function in_array;
use function is_array;
use function json_decode;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function str_replace;
use function trim;
use function var_export;

/**
 * A sing-box template of wyx2685 or Xboard, with {nodes} or {nodes:/regex/} where the nodes go.
 */
final class SingBoxTemplate
{
    private const GROUPS = ['selector', 'urltest'];
    // What sing-box 1.14, the oldest that the subscriptions here are for, refuses.
    private const GONE_OUTBOUNDS = ['block', 'dns'];
    private const GONE_IN_INBOUNDS = [
        'sniff' => 0, 'sniff_timeout' => 0, 'sniff_override_destination' => 0, 'domain_strategy' => 0,
        'inet4_address' => 0, 'inet6_address' => 0, 'inet4_route_address' => 0, 'inet6_route_address' => 0,
        'inet4_route_exclude_address' => 0, 'inet6_route_exclude_address' => 0,
    ];
    private const GONE_IN_ROUTES = ['geoip' => 0, 'geosite' => 0, 'source_geoip' => 0];

    /**
     * @param Closure(array<string, mixed>): (list<string>|null) $nodes_of what the old site adds to a group, null if there
     *     is no word for it here
     *
     * @return array<string, mixed>|null null if it does not fit here
     */
    public static function read(string $json, Closure $nodes_of): ?array
    {
        $config = self::toArrays(json_decode($json));

        if (! is_array($config) || ! is_array($config['outbounds'] ?? null) || self::isOutdated($config)) {
            return null;
        }

        foreach ($config['outbounds'] as $index => $outbound) {
            if (! in_array($outbound['type'] ?? '', self::GROUPS, true)) {
                continue;
            }

            $nodes = $nodes_of($outbound);

            if ($nodes === null) {
                return null;
            }

            unset($outbound['include'], $outbound['exclude']);
            $config['outbounds'][$index] = ['outbounds' => [...$outbound['outbounds'] ?? [], ...$nodes]] + $outbound;
        }

        return $config;
    }

    /**
     * The nodes that match one pattern and not the other, as Xboard reads them: with delimiters of their own or without.
     *
     * @return list<string>|null null if a pattern cannot go into another
     */
    public static function matching(string $include, string $exclude): ?array
    {
        if ($include === '' && $exclude === '') {
            return ['{nodes}'];
        }

        $wanted = self::inner($include);
        $unwanted = self::inner($exclude);

        if ($wanted === null || $unwanted === null) {
            return null;
        }

        return ['{nodes:~^' . ($exclude === '' ? '' : '(?!.*' . $unwanted . ')') . ($include === '' ? '' : '(?=.*' . $wanted . ')') . '~us}'];
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function toPhp(array $config): string
    {
        return "\$_ENV['SingBox_Config'] = " . var_export($config, true) . ";\n\n";
    }

    private static function inner(string $pattern): ?string
    {
        $pattern = trim($pattern);
        $flags = 'i';

        if (preg_match('/^([\/#~@%])(.*)\1([a-zA-Z]*)$/us', $pattern, $match) === 1) {
            if (preg_match('/^[iu]*$/', $match[3]) !== 1 || str_contains($match[2], '~')) {
                return null;
            }

            $pattern = $match[2];
            $flags = str_contains($match[3], 'i') ? 'i' : '';
        } else {
            $pattern = str_replace('~', '\~', $pattern);
        }

        // It tells by a warning too that this is no pattern.
        set_error_handler(static fn (): bool => true);

        try {
            return preg_match('~' . $pattern . '~u', '') === false ? null : '(?' . $flags . ':' . $pattern . ')';
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function isOutdated(array $config): bool
    {
        $rules = [...$config['route']['rules'] ?? [], ...$config['dns']['rules'] ?? []];
        $has = static fn (array $rows, array $keys): bool => array_filter(
            $rows,
            static fn (array $row): bool => array_intersect_key($row, $keys) !== []
        ) !== [];

        return array_intersect(self::GONE_OUTBOUNDS, array_column($config['outbounds'], 'type')) !== []
            || $has($config['dns']['servers'] ?? [], ['address' => 0])
            || $has($config['inbounds'] ?? [], self::GONE_IN_INBOUNDS)
            || $has([$config['route'] ?? [], ...$rules], self::GONE_IN_ROUTES)
            || $has($config['dns']['rules'] ?? [], ['outbound' => 0]);
    }

    /**
     * An empty object says nothing, and would come out as an empty list.
     */
    private static function toArrays(mixed $value): mixed
    {
        if (! is_array($value) && ! $value instanceof stdClass) {
            return $value;
        }

        return array_map(self::toArrays(...), array_filter(
            (array) $value,
            static fn (mixed $item): bool => ! $item instanceof stdClass || (array) $item !== []
        ));
    }
}

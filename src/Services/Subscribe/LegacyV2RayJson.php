<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function is_array;
use function is_string;
use function strtolower;
use function ucfirst;

/**
 * Up to 26.3 the default V2RayJson_Config and the outbounds were written in a way that V2Ray 5 refuses. Sites have copies of
 * them in config/appprofile.php. Can go when sites no longer upgrade from there.
 */
final class LegacyV2RayJson
{
    /**
     * @param array<mixed> $config
     *
     * @return array<mixed> the same with those mistakes corrected
     */
    public static function correct(array $config): array
    {
        foreach (['error', 'access'] as $log) {
            foreach (['level', 'type'] as $key) {
                if (is_string($config['log'][$log][$key] ?? null)) {
                    $config['log'][$log][$key] = self::enum($config['log'][$log][$key]);
                }
            }
        }

        foreach ($config['dns']['nameServer'] ?? [] as $i => $server) {
            if (is_string($server['address'] ?? null)) {
                $config['dns']['nameServer'][$i]['address'] = ['network' => 'UDP', 'address' => $server['address'], 'port' => 53];
            }
        }

        foreach (['inbounds', 'outbounds'] as $direction) {
            if (is_array($config[$direction] ?? null)) {
                $config[$direction] = array_map(self::proxy(...), $config[$direction]);
            }
        }

        return $config;
    }

    /**
     * @param array<mixed> $proxy
     *
     * @return array<mixed>
     */
    private static function proxy(array $proxy): array
    {
        if (is_array($proxy['streamSettings'] ?? null)) {
            foreach (['transport', 'security'] as $kind) {
                $proxy['streamSettings'] = self::stream($proxy['streamSettings'], $kind . 'Settings', $proxy['streamSettings'][$kind] ?? '');
            }
        }

        if (! is_array($proxy['settings'] ?? null)) {
            return $proxy;
        }

        if (is_string($proxy['settings']['packetEncoding'] ?? null)) {
            $proxy['settings']['packetEncoding'] = self::enum($proxy['settings']['packetEncoding']);
        }

        return self::withoutEmpty($proxy, 'settings');
    }

    /**
     * @param array<mixed> $stream
     * @param string $kind the name of the transport or the security, an array under it held the settings
     *
     * @return array<mixed>
     */
    private static function stream(array $stream, string $key, string $kind): array
    {
        if (! is_array($stream[$key] ?? null)) {
            return $stream;
        }

        $settings = $stream[$key][$kind] ?? $stream[$key];
        unset($settings['allow_insecure']);

        if (is_array($settings['header'] ?? null) && ! array_is_list($settings['header'])) {
            $settings['header'] = array_map(
                static fn (string $name, mixed $value): array => ['key' => $name, 'value' => ((array) $value)[0] ?? ''],
                array_keys($settings['header']),
                array_values($settings['header'])
            );
        }

        return self::withoutEmpty([$key => $settings] + $stream, $key);
    }

    /**
     * An empty array becomes a list in JSON, where V2Ray wants an object or nothing.
     *
     * @param array<mixed> $proxy
     *
     * @return array<mixed>
     */
    private static function withoutEmpty(array $proxy, string $key): array
    {
        if ($proxy[$key] === []) {
            unset($proxy[$key]);
        }

        return $proxy;
    }

    private static function enum(string $value): string
    {
        return ucfirst(strtolower($value));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Subscribe\SurgeProfile;
use function array_map;
use function base64_decode;
use function explode;
use function preg_match;
use function preg_split;
use function str_contains;
use function trim;

/**
 * Where the proxies of a subscription in lines lead to and with which password, as Clash writes it.
 */
final class ProxyLines
{
    private const TYPES = ['shadowsocks' => 'ss'];

    /**
     * @return list<array<string, int|string>>|null null if it is no profile of Surge or Surfboard
     */
    public static function ofSurge(string $body): ?array
    {
        if (preg_match('/^\[Proxy\]\s*$(.*?)(?=^\[|\z)/msu', $body, $section) !== 1) {
            return null;
        }

        $proxies = [];

        foreach (preg_split('/\R/u', $section[1]) ?: [] as $line) {
            if (preg_match('/^(?:#!REQUIREMENT \S+ )?([^#;].*?)\s*=\s*([a-z0-9-]+)\s*,\s*([^,]+?)\s*,\s*(\d+)\s*,(.*)$/u', $line, $match) === 1) {
                $proxies[] = self::proxy($match[1], $match[2], $match[3], $match[4], self::parameters($match[5]));
            }
        }

        return $proxies;
    }

    /**
     * @return list<array<string, int|string>>|null null if it is no list of servers for Quantumult X
     */
    public static function ofQuantumultX(string $body): ?array
    {
        $text = base64_decode(trim($body), true);

        if ($text === false) {
            return null;
        }

        $proxies = [];

        foreach (preg_split('/\R/u', trim($text)) ?: [] as $line) {
            if (preg_match('/^(\w+)\s*=\s*(\[.+?\]|[^:,]+):(\d+)\s*,(.*)$/u', $line, $match) !== 1) {
                if ($line !== '') {
                    return null;
                }

                continue;
            }

            $parameters = self::parameters($match[4]);
            $proxies[] = self::proxy($parameters['tag'] ?? '', $match[1], trim($match[2], '[]'), $match[3], $parameters);
        }

        return $proxies;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, int|string>
     */
    private static function proxy(string $name, string $type, string $server, string $port, array $parameters): array
    {
        $type = self::TYPES[$type] ?? $type;

        return [
            'name' => SurgeProfile::name($name),
            'type' => $type,
            'server' => $server,
            'port' => (int) $port,
            'password' => $parameters['password'] ?? $parameters['username'] ?? $parameters[''] ?? '',
        ] + ($type === 'ss' ? ['cipher' => $parameters['encrypt-method'] ?? $parameters['method'] ?? ''] : []);
    }

    /**
     * @return array<string, string> by name, '' for one that has none
     */
    private static function parameters(string $text): array
    {
        $parameters = [];

        foreach (array_map(trim(...), explode(',', $text)) as $part) {
            $pair = str_contains($part, '=') ? explode('=', $part, 2) : ['', $part];
            $parameters[trim($pair[0])] ??= trim($pair[1], ' "');
        }

        return $parameters;
    }
}

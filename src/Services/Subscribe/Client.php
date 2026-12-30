<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function array_all;
use function array_key_exists;
use function array_map;
use function explode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_match_all;
use function str_starts_with;
use function trim;
use function version_compare;

final class Client
{
    // What is missing here counts as known, and a Clash client refuses the whole profile for a type it does not know.
    private const SINCE = [
        'clash' => [
            'flclash' => ['mieru' => '0.8.72', 'anytls' => '0.8.77'],
            'clash-?meta-?for-?android' => ['mieru' => '2.11.4', 'anytls' => '2.11.7'],
            'clashx(?: |%20)meta' => ['mieru' => '1.4.6', 'anytls' => '1.4.10'],
            'clash-nyanpasu' => ['mieru' => '2.0', 'anytls' => '2.0'],
            'clash\.?meta|mihomo' => ['mieru' => '1.19.0', 'anytls' => '1.19.3'],
            'clash-verge' => ['mieru' => '2.0.3', 'anytls' => '2.2.0'],
            // Mieru came with 3.6 for iOS and 4.3 for Mac
            'stash' => ['mieru' => '4.3'],
            // On Windows and Android it knows both, says Clash/1.11 and counts its versions from 0.1 and 1.1.
            'stash(?!/\S+ Clash/1\.11)' => ['anytls' => '3.3', 'shadowsocks 2022' => '3.0'],
            'clash-?for-?(?:windows|android)|\bclashx(?:(?: |%20)pro)?' => ['mieru' => null, 'anytls' => null, 'shadowsocks 2022' => null],
        ],
        'quantumultx' => [
            'quantumult(?:%20|[ -])x' => [
                'vless' => '1.5.0',
                'shadowsocks 2022' => '1.5.1',
                'reality' => '1.5.5',
                'xtls-rprx-vision' => '1.5.5',
                'anytls' => '1.6.0',
                'hysteria2' => '1.9.0',
                'mieru' => '1.9.0',
            ],
        ],
        'loon' => [
            '\bloon' => [
                'shadowsocks 2022' => '792',
                'vless with reality' => '842',
                'xtls-rprx-vision' => '842',
                'anytls' => '945',
                'anytls with reality' => '970',
                'x25519mlkem768' => '970',
                'xhttp' => '1017',
                'encryption' => '1018',
                'mieru' => '1018',
                'grpc' => '1021',
            ],
        ],
    ];

    private const SMART_GROUPS = ['FlClash' => '0.9.6', '(?:StashCore/\S+ )?Stash' => '5.1'];

    /**
     * What it adds to the link as flag, then its User-Agent
     */
    public static function name(): string
    {
        $flag = $_GET['flag'] ?? '';

        return (is_string($flag) ? $flag . ' ' : '') . ($_SERVER['HTTP_USER_AGENT'] ?? '');
    }

    /**
     * @param array<string, mixed> $proxy
     */
    public static function reads(string $format, array $proxy): bool
    {
        foreach (self::SINCE[$format] as $client => $since) {
            preg_match_all('~(?:' . $client . ')/v?(\d+(?:\.\d+)*)~i', self::name(), $match);

            if ($match[1] === []) {
                continue;
            }

            $knows_all = array_all(
                self::needs($proxy),
                static fn (string $need): bool => ! array_key_exists($need, $since) || array_all(
                    $match[1],
                    static fn (string $version): bool => $since[$need] !== null && version_compare($version, $since[$need], '>=')
                )
            );

            if (! $knows_all) {
                return false;
            }
        }

        return true;
    }

    public static function readsSmartGroups(): bool
    {
        foreach (self::SMART_GROUPS as $client => $since) {
            if (preg_match('~^' . $client . '/v?(\d+(?:\.\d+)*)~i', $_SERVER['HTTP_USER_AGENT'] ?? '', $match) === 1) {
                return version_compare($match[1], $since, '>=');
            }
        }

        return false;
    }

    public static function hasSmartGroupsLocked(): bool
    {
        $unlocked = explode(',', $_SERVER['HTTP_X_SURGE_UNLOCKED_FEATURES'] ?? '');

        return str_starts_with($_SERVER['HTTP_USER_AGENT'] ?? '', 'Surge iOS/') && ! in_array('smart-group', array_map(trim(...), $unlocked), true);
    }

    public static function readsLoon(): bool
    {
        return preg_match('~\bloon/v?(\d+(?:\.\d+)*)~i', self::name(), $match) !== 1 || version_compare($match[1], '731', '>=');
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return list<string>
     */
    private static function needs(array $proxy): array
    {
        return [
            $proxy['type'],
            $proxy['network'] ?? '',
            $proxy['flow'] ?? '',
            ...isset($proxy['encryption']) ? ['encryption'] : [],
            ...is_string($proxy['cipher'] ?? null) && str_starts_with($proxy['cipher'], '2022-') ? ['shadowsocks 2022'] : [],
            ...isset($proxy['reality-opts']) ? ['reality', $proxy['type'] . ' with reality'] : [],
            ...isset($proxy['reality-opts']['support-x25519mlkem768']) ? ['x25519mlkem768'] : [],
        ];
    }
}

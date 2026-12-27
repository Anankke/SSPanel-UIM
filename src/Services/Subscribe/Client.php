<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use function array_key_exists;
use function is_string;
use function preg_match;
use function version_compare;

/**
 * What the client that asks for a subscription says of itself.
 */
final class Client
{
    /**
     * Since which version a client has mihomo 1.19.0, which brought Mieru, and 1.19.3, which brought AnyTLS. An older one
     * refuses the whole profile for a proxy of a type that it does not know. Null is for never.
     */
    private const CLASH_TYPES = [
        'flclash' => ['mieru' => '0.8.72', 'anytls' => '0.8.77'],
        'clash-?meta-?for-?android' => ['mieru' => '2.11.4', 'anytls' => '2.11.7'],
        'clashx(?: |%20)meta' => ['mieru' => '1.4.6', 'anytls' => '1.4.10'],
        'clash-nyanpasu' => ['mieru' => '2.0', 'anytls' => '2.0'],
        'clash\.?meta|mihomo' => ['mieru' => '1.19.0', 'anytls' => '1.19.3'],
        'clash-verge' => ['mieru' => '2.0.3', 'anytls' => '2.2.0'],
        // 3.6 for iOS and 4.3 for Mac
        'stash' => ['mieru' => '4.3'],
        'clash-?for-?(?:windows|android)|clashx(?:(?: |%20)pro)?' => ['mieru' => null, 'anytls' => null],
    ];

    /**
     * What it adds to the link as flag, then its User-Agent
     */
    public static function name(): string
    {
        $flag = $_GET['flag'] ?? '';

        return (is_string($flag) ? $flag . ' ' : '') . ($_SERVER['HTTP_USER_AGENT'] ?? '');
    }

    /**
     * Whether a Clash client can have a proxy of this type, also true if it does not tell its version.
     */
    public static function readsInClash(string $type): bool
    {
        foreach (self::CLASH_TYPES as $client => $since) {
            if (preg_match('~(?:' . $client . ')/v?(\d+(?:\.\d+)*)~i', self::name(), $match) === 1) {
                return ! array_key_exists($type, $since)
                    || $since[$type] !== null && version_compare($match[1], $since[$type], '>=');
            }
        }

        return true;
    }
}

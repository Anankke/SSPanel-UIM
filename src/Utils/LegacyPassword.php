<?php

declare(strict_types=1);

namespace App\Utils;

use function explode;
use function hash;
use function hash_equals;
use function password_get_info;
use function str_starts_with;

final class LegacyPassword
{
    private const IMPORTED = 'v2board:';

    public static function imported(string $algorithm, string $hash, string $salt): string
    {
        return self::IMPORTED . $algorithm . ':' . $hash . ':' . $salt;
    }

    public static function is(string $hash): bool
    {
        return password_get_info($hash)['algo'] === null;
    }

    public static function verify(string $password, string $hash): bool
    {
        if (str_starts_with($hash, self::IMPORTED)) {
            [, $algorithm, $imported, $salt] = explode(':', $hash, 4);

            return hash_equals($imported, hash($algorithm, $password . $salt));
        }

        $salted = $password . $_ENV['salt'];

        return hash_equals($hash, hash('sha256', $salted)) || hash_equals($hash, hash('sha3-256', $salted));
    }
}

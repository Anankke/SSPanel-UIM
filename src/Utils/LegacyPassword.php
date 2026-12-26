<?php

declare(strict_types=1);

namespace App\Utils;

use function hash;
use function hash_equals;
use function password_get_info;

/**
 * Passwords stored as a salted SHA-256 or SHA3-256, which pwdMethod offered before 26.4. Signing in replaces them;
 * once no user.pass is 64 characters long, this class and its callers can go.
 */
final class LegacyPassword
{
    public static function is(string $hash): bool
    {
        return password_get_info($hash)['algo'] === null;
    }

    public static function verify(string $password, string $hash): bool
    {
        $salted = $password . $_ENV['salt'];

        return hash_equals($hash, hash('sha256', $salted)) || hash_equals($hash, hash('sha3-256', $salted));
    }
}

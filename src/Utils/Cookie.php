<?php

declare(strict_types=1);

namespace App\Utils;

use function bin2hex;
use function is_string;
use function preg_match;
use function random_bytes;
use function time;

final class Cookie
{
    public static function set(array $arg, int $time): void
    {
        foreach ($arg as $key => $value) {
            setcookie($key, $value, [
                'expires' => $time,
                'path' => '/',
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function setWithDomain(array $arg, int $time, string $domain): void
    {
        foreach ($arg as $key => $value) {
            setcookie($key, $value, [
                'expires' => $time,
                'path' => '/',
                'domain' => $domain,
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }

    public static function get(string $key): string
    {
        $value = $_COOKIE[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    public static function setToken(string $key, int $ttl): string
    {
        $token = bin2hex(random_bytes(32));
        self::set([$key => $token], time() + $ttl);

        return $token;
    }

    public static function getToken(string $key): ?string
    {
        $token = $_COOKIE[$key] ?? null;

        return is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token) === 1 ? $token : null;
    }

    public static function forget(string $key): void
    {
        self::set([$key => ''], time() - 1);
    }
}

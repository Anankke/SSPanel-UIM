<?php

declare(strict_types=1);

namespace App\Services\MFA;

use App\Services\Cache;
use function is_int;
use function json_decode;
use function json_encode;

final class PendingLogin
{
    public const TTL = 600;

    private const MAX_ATTEMPTS = 5;

    // HINCRBY alone would bring an expired login back as a key that never expires.
    private const COUNT_ATTEMPT = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then
            return 0
        end
        return redis.call('HINCRBY', KEYS[1], 'attempts', 1)
        LUA;

    /** @param array<string, mixed> $login */
    public static function create(string $token, array $login): void
    {
        $key = self::getKey($token);
        (new Cache())->initRedis()
            ->multi()
            ->hSet($key, 'login', json_encode($login))
            ->expire($key, self::TTL)
            ->exec();
    }

    /** @return array<string, mixed>|null */
    public static function find(?string $token): ?array
    {
        if ($token === null) {
            return null;
        }

        $login = (new Cache())->initRedis()->hGet(self::getKey($token), 'login');

        return $login === false ? null : json_decode($login, true);
    }

    // Call before checking the second factor, or parallel requests get extra attempts.
    public static function takeAttempt(string $token): ?int
    {
        $attempt = (new Cache())->initRedis()->eval(self::COUNT_ATTEMPT, [self::getKey($token)], 1);

        return is_int($attempt) && $attempt > 0 && $attempt <= self::MAX_ATTEMPTS ? self::MAX_ATTEMPTS - $attempt : null;
    }

    // True for only one of several parallel requests.
    public static function end(string $token): bool
    {
        WebAuthn::forgetChallenge(self::purpose($token));

        return (new Cache())->initRedis()->del(self::getKey($token)) === 1;
    }

    public static function purpose(string $token): string
    {
        return 'second_factor:' . $token;
    }

    private static function getKey(string $token): string
    {
        return 'mfa_login_' . $token;
    }
}

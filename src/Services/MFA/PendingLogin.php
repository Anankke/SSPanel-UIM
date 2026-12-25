<?php

declare(strict_types=1);

namespace App\Services\MFA;

use App\Services\Cache;
use function is_int;
use function json_decode;
use function json_encode;

final class PendingLogin
{
    public const TTL = 300;

    private const MAX_ATTEMPTS = 5;

    // HINCRBY alone would bring an expired login back as a key that never expires.
    private const COUNT_ATTEMPT = <<<'LUA'
        if redis.call('EXISTS', KEYS[1]) == 0 then
            return 0
        end
        return redis.call('HINCRBY', KEYS[1], 'attempts', 1)
        LUA;

    public static function create(string $token, array $login): void
    {
        $key = self::getKey($token);
        (new Cache())->initRedis()
            ->multi()
            ->hSet($key, 'login', json_encode($login))
            ->expire($key, self::TTL)
            ->exec();
    }

    public static function find(?string $token): ?array
    {
        if ($token === null) {
            return null;
        }

        $login = (new Cache())->initRedis()->hGet(self::getKey($token), 'login');

        return $login === false ? null : json_decode($login, true);
    }

    /**
     * Call before checking the second factor, or parallel requests get extra attempts.
     *
     * @return int|null attempts left after this one, null when there is none to take
     */
    public static function takeAttempt(string $token): ?int
    {
        $attempt = (new Cache())->initRedis()->eval(self::COUNT_ATTEMPT, [self::getKey($token)], 1);

        return is_int($attempt) && $attempt > 0 && $attempt <= self::MAX_ATTEMPTS ? self::MAX_ATTEMPTS - $attempt : null;
    }

    /**
     * @return bool true for only one of several parallel requests
     */
    public static function end(string $token): bool
    {
        $redis = (new Cache())->initRedis();
        $redis->del(FIDO::getAssertionKey($token));

        return $redis->del(self::getKey($token)) === 1;
    }

    private static function getKey(string $token): string
    {
        return 'mfa_login_' . $token;
    }
}

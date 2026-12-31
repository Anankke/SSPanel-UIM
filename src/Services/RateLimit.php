<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use RateLimit\Exception\LimitExceeded;
use RateLimit\Rate;
use RateLimit\RedisRateLimiter;
use Redis;
use function filter_var;
use function inet_ntop;
use function inet_pton;
use function max;
use function str_repeat;
use function str_starts_with;
use function substr;
use function time;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

final class RateLimit
{
    private const LOGIN_PREFIX = 'sspanel_login:';
    private const LOGIN_INTERVAL = 600;
    private const NODE_IP_PREFIX = 'sspanel_webapi_ip:';
    private const WRONG_CODE_PREFIX = 'sspanel_wrong_code:';
    private const WRONG_CODES_A_DAY = 20;

    private const TAKE_WRONG_CODE = <<<'LUA'
        local taken = redis.call('INCR', KEYS[1])
        if taken == 1 then
            redis.call('EXPIRE', KEYS[1], 86400)
        end
        if taken > tonumber(ARGV[1]) then
            redis.call('DECR', KEYS[1])
            return 0
        end
        return 1
        LUA;

    private const RETURN_WRONG_CODE = <<<'LUA'
        if tonumber(redis.call('GET', KEYS[1]) or 0) > 1 then
            return redis.call('DECR', KEYS[1])
        end
        return redis.call('DEL', KEYS[1])
        LUA;

    private Redis $redis;

    public function __construct()
    {
        $this->redis = (new Cache())->initRedis();
    }

    // One machine has a whole /64 of IPv6.
    public static function source(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $address = (string) inet_pton($ip);

        return str_starts_with($address, str_repeat("\0", 10) . "\xff\xff")
            ? (string) inet_ntop(substr($address, 12))
            : inet_ntop(substr($address, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    public function checkRateLimit(string $limit_type, string $value): bool
    {
        $limiter = match ($limit_type) {
            'webapi_ip' => $this->getWebApiIpLimiter(),
            'email_request_ip' => $this->getEmailIpLimiter(),
            'email_request_address' => $this->getEmailAddressLimiter(),
            'ticket' => $this->getTicketLimiter(),
            'login' => $this->getLoginLimiter(),
            'webauthn_ip' => $this->getWebAuthnIpLimiter(),
            'user_api_login' => $this->getUserApiLoginLimiter(),
            'email_code' => $this->getEmailCodeLimiter(),
            default => null,
        };

        if ($limiter === null) {
            return false;
        }

        try {
            $limiter->limit($value);
        } catch (LimitExceeded) {
            return false;
        }

        return true;
    }

    public function secondsToNextUpdate(string $ip, string $token): int
    {
        foreach ([[$this->getSubIpLimiter(), $ip], [$this->getSubTokenLimiter(), $token]] as [$limiter, $value]) {
            $status = $limiter->limitSilently($value);

            if ($status->limitExceeded()) {
                return max(1, $status->getResetAt()->getTimestamp() - time());
            }
        }

        return 0;
    }

    public function forgetLoginAttempts(string $value): void
    {
        $this->redis->del(self::LOGIN_PREFIX . $value . ':' . self::LOGIN_INTERVAL);
    }

    // Taken before the code is checked and returned unless it was wrong, so that parallel requests get no extra tries.
    public function takeWrongCode(int $userid): bool
    {
        return $this->redis->eval(self::TAKE_WRONG_CODE, [self::WRONG_CODE_PREFIX . $userid, self::WRONG_CODES_A_DAY], 1) === 1;
    }

    public function returnWrongCode(int $userid): void
    {
        $this->redis->eval(self::RETURN_WRONG_CODE, [self::WRONG_CODE_PREFIX . $userid], 1);
    }

    public function forgetWrongCodes(int $userid): void
    {
        $this->redis->del(self::WRONG_CODE_PREFIX . $userid);
    }

    public function isNodeIpRefused(string $ip): bool
    {
        return (int) $this->redis->get(self::NODE_IP_PREFIX . $ip . ':60') >= Config::obtain('rate_limit_webapi_ip');
    }

    public function getSubIpLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::perMinute(Config::obtain('rate_limit_sub_ip')),
            $this->redis,
            'sspanel_sub_ip:'
        );
    }

    public function getSubTokenLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::perMinute(Config::obtain('rate_limit_sub')),
            $this->redis,
            'sspanel_sub_token:'
        );
    }

    public function getWebApiIpLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::perMinute(Config::obtain('rate_limit_webapi_ip')),
            $this->redis,
            self::NODE_IP_PREFIX
        );
    }

    public function getEmailIpLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::perHour(Config::obtain('email_request_ip_limit')),
            $this->redis,
            'sspanel_email_request_ip:'
        );
    }

    public function getEmailAddressLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::perHour(Config::obtain('email_request_address_limit')),
            $this->redis,
            'sspanel_email_request_address:'
        );
    }

    public function getTicketLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(
            Rate::custom(Config::obtain('ticket_limit'), 2592000),
            $this->redis,
            'sspanel_ticket:'
        );
    }

    public function getLoginLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(Rate::custom(10, self::LOGIN_INTERVAL), $this->redis, self::LOGIN_PREFIX);
    }

    public function getWebAuthnIpLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(Rate::perMinute(30), $this->redis, 'sspanel_webauthn_ip:');
    }

    public function getUserApiLoginLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(Rate::custom(30, self::LOGIN_INTERVAL), $this->redis, 'sspanel_user_api_login:');
    }

    public function getEmailCodeLimiter(): RedisRateLimiter
    {
        return new RedisRateLimiter(Rate::custom(10, self::LOGIN_INTERVAL), $this->redis, 'sspanel_email_code:');
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use RateLimit\Exception\LimitExceeded;
use RateLimit\Rate;
use RateLimit\RedisRateLimiter;
use Redis;
use function max;
use function time;

final class RateLimit
{
    private const LOGIN_PREFIX = 'sspanel_login:';
    private const LOGIN_INTERVAL = 600;
    private const NODE_IP_PREFIX = 'sspanel_webapi_ip:';

    private Redis $redis;

    public function __construct()
    {
        $this->redis = (new Cache())->initRedis();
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

    /**
     * Counts one more update of a subscription and says how many seconds it has to wait, 0 when it need not.
     */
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

    /**
     * 这一分钟是不是已经错满了，只看不计数
     */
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

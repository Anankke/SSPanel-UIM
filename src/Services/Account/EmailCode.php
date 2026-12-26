<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\Filter;
use App\Services\Mail;
use App\Services\Mail\MailException;
use App\Services\RateLimit;
use function date;
use function error_log;
use function hash;
use function hash_equals;
use function is_string;
use function random_int;
use function time;

/**
 * Codes sent to an address to show that it belongs to the user
 */
final class EmailCode
{
    private const NEW_ADDRESS = 'email_verify:';
    private const PASSWORD_RESET = 'password_reset_code:';
    private const WRONG = '你的邮箱验证码不正确';

    /**
     * For clients that do not say what the code is for
     *
     * @throws AccountRefused
     */
    public static function send(string $email, string $ip): void
    {
        if (Config::obtain('reg_email_verify') && ! User::query()->where('email', $email)->exists()) {
            self::sendToNewAddress($email, $ip);
        } else {
            self::sendForPasswordReset($email, $ip);
        }
    }

    /**
     * For an address that no account has yet
     *
     * @throws AccountRefused
     */
    public static function sendToNewAddress(string $email, string $ip): void
    {
        if (! Config::obtain('reg_email_verify')) {
            throw new AccountRefused('站点未启用邮件验证');
        }

        self::checkGiven($email);

        if (! Filter::checkEmailFilter($email)) {
            throw new AccountRefused('无效的邮箱');
        }

        self::checkRequests($email, $ip);

        if (User::query()->where('email', $email)->exists()) {
            throw new AccountRefused('此邮箱已经注册');
        }

        try {
            self::mail($email, self::NEW_ADDRESS . $email);
        } catch (MailException) {
            throw new AccountRefused('邮件发送失败，请联系网站管理员。');
        }
    }

    /**
     * Must not tell whether the address has an account.
     *
     * @throws AccountRefused
     */
    public static function sendForPasswordReset(string $email, string $ip): void
    {
        self::checkGiven($email);
        self::checkRequests($email, $ip);
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return;
        }

        try {
            self::mail($user->email, self::PASSWORD_RESET . $user->id);
        } catch (MailException $e) {
            error_log($e->getMessage());
        }
    }

    /**
     * @throws AccountRefused
     */
    public static function takeForNewAddress(string $email, string $code): void
    {
        self::take(self::NEW_ADDRESS . $email, $code);
    }

    /**
     * Returns the user whose password may be reset.
     *
     * @throws AccountRefused
     */
    public static function takeForPasswordReset(string $email, string $code): User
    {
        $user = User::query()->where('email', $email)->first();
        self::take(self::PASSWORD_RESET . ($user->id ?? hash('sha256', $email)), $code);

        return $user ?? throw new AccountRefused(self::WRONG);
    }

    /**
     * @throws AccountRefused
     */
    private static function checkGiven(string $email): void
    {
        if (Mail::isOff()) {
            throw new AccountRefused('站点没有配置发信，请联系网站管理员');
        }

        if ($email === '') {
            throw new AccountRefused('未填写邮箱');
        }
    }

    /**
     * @throws AccountRefused
     */
    private static function checkRequests(string $email, string $ip): void
    {
        $limit = new RateLimit();

        if (! $limit->checkRateLimit('email_request_ip', $ip) ||
            ! $limit->checkRateLimit('email_request_address', $email)
        ) {
            throw new AccountRefused('你的请求过于频繁，请稍后再试');
        }
    }

    /**
     * @throws AccountRefused
     */
    private static function take(string $key, string $code): void
    {
        if (! (new RateLimit())->checkRateLimit('email_code', $key)) {
            throw new AccountRefused('验证码错误次数过多，请稍后再试');
        }

        $redis = (new Cache())->initRedis();
        $sent = $redis->get($key);

        // 一个验证码只用一次
        if (! is_string($sent) || ! hash_equals($sent, $code) || $redis->del($key) !== 1) {
            throw new AccountRefused(self::WRONG);
        }
    }

    /**
     * @throws MailException
     */
    private static function mail(string $email, string $key): void
    {
        // Some clients take nothing but digits.
        $code = (string) random_int(100000, 999999);
        $valid_for = (int) Config::obtain('email_verify_code_ttl');
        (new Cache())->initRedis()->setex($key, $valid_for, $code);
        $site = Config::obtain('appName');

        Mail::send($email, (is_string($site) ? $site : '') . '- 验证邮件', 'verify_code.tpl', [
            'code' => $code,
            'expire' => date('Y-m-d H:i:s', time() + $valid_for),
        ], 'auth');
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Config;
use App\Models\LoginIp;
use App\Models\User;
use App\Services\RateLimit;
use App\Utils\Hash;
use App\Utils\LegacyPassword;
use SensitiveParameter;
use function hash;
use function time;

final class Login
{
    /**
     * Checks the password and nothing else: whether the account is banned or needs a second factor is up to the caller.
     *
     * @throws AccountRefused
     */
    public static function byPassword(string $email, #[SensitiveParameter] string $password): User
    {
        $user = User::query()->where('email', $email)->first();
        self::takeAttempt($user->id ?? hash('sha256', $email));

        if ($user === null || ! Hash::checkPassword($user->pass, $password)) {
            (new LoginIp())->collectLoginIP($_SERVER['REMOTE_ADDR'], 1, $user->id ?? 0);

            throw new AccountRefused('邮箱或者密码错误');
        }

        if (LegacyPassword::is($user->pass)) {
            $user->pass = Hash::passwordHash($password);
            $user->save();
        }

        return $user;
    }

    /**
     * Counts passwords and second factors together.
     *
     * @throws AccountRefused
     */
    public static function takeAttempt(int|string $account): void
    {
        if (Config::obtain('enable_rate_limit') &&
            ! (new RateLimit())->checkRateLimit('login', $account . '|' . $_SERVER['REMOTE_ADDR'])
        ) {
            throw new AccountRefused('登录失败次数过多，请十分钟后再试');
        }
    }

    public static function succeeded(User $user): void
    {
        (new RateLimit())->forgetLoginAttempts($user->id . '|' . $_SERVER['REMOTE_ADDR']);
        (new LoginIp())->collectLoginIP($_SERVER['REMOTE_ADDR'], 0, $user->id);
        $user->last_login_time = time();
        $user->save();
    }
}

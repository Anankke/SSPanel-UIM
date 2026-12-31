<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\User;
use App\Services\Account\AccountRefused;
use App\Services\Account\Login;
use App\Services\Mail\MailException;
use App\Utils\Hash;
use App\Utils\Tools;
use RedisException;
use SensitiveParameter;
use function is_string;
use function strlen;

final class Password
{
    /**
     * @throws MailException
     * @throws RedisException
     */
    public static function sendResetEmail(string $email): void
    {
        $redis = (new Cache())->initRedis();
        $token = Tools::genRandomChar(64);

        $redis->setex('password_reset:' . $token, (int) Config::obtain('email_password_reset_ttl'), $email);

        $site = Config::obtain('appName');
        $subject = (is_string($site) ? $site : '') . '-重置密码';
        $link = NoticeLink::to('/password/token/' . $token, '重置密码');

        Mail::send(
            $email,
            $subject,
            'password_reset.tpl',
            [
                'resetUrl' => $link->url,
                ...$link->forMail(),
            ],
            'auth'
        );
    }

    /** @throws AccountRefused */
    public static function replace(
        User $user,
        #[SensitiveParameter]
        string $old,
        #[SensitiveParameter]
        string $new
    ): void {
        Login::checkPassword($user, $old, '旧密码错误');

        if (strlen($new) < 8) {
            throw new AccountRefused('密码太短啦');
        }

        self::change($user, $new);
    }

    // The caller has made sure that the address is the user's.
    public static function reset(User $user, #[SensitiveParameter] string $password): void
    {
        if (Config::obtain('enable_forced_replacement')) {
            $user->renewConnection();
        }

        self::change($user, $password);
    }

    public static function change(User $user, #[SensitiveParameter] string $password): void
    {
        self::store($user, $password);

        if (Config::obtain('enable_forced_replacement')) {
            $user->removeLink();
        }
    }

    public static function store(User $user, #[SensitiveParameter] string $password): void
    {
        $user->pass = Hash::passwordHash($password);
        $user->api_token = (string) Tools::genRandomChar(32);
        $user->save();
        (new RateLimit())->forgetWrongCodes($user->id);
    }
}

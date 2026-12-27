<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

final class Auth
{
    private User $user;

    public static function login($uid, $time): void
    {
        self::getDriver()->login($uid, $time);
    }

    /**
     * Has the login of this request go on, when it would end soon.
     */
    public static function renew(User $signed_in): void
    {
        self::getDriver()->renew($signed_in);
    }

    public static function getUser(): User
    {
        global $user;

        if ($user === null) {
            $user = self::getDriver()->getUser();
        }

        return $user;
    }

    /**
     * For a request that shows whose it is by something else than the login cookies
     */
    public static function setUser(User $signed_in): void
    {
        global $user;

        $user = $signed_in;
        $user->isLogin = true;
    }

    public static function logout(): void
    {
        self::getDriver()->logout();
    }

    private static function getDriver(): Auth\Cookie
    {
        return Factory::createAuth();
    }
}

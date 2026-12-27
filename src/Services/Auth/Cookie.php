<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Utils\Cookie as CookieUtils;
use App\Utils\Hash;
use function hash_equals;
use function preg_replace;
use function strtolower;
use function time;

final class Cookie extends Base
{
    private const NOTHING = ['uid' => '', 'email' => '', 'key' => '', 'ip' => '', 'device' => '', 'expire_in' => ''];

    public function login($uid, $time): void
    {
        $user = (new User())->find($uid);
        $expire_in = $time + time();

        self::forgetDomainCookies();
        CookieUtils::set([
            'uid' => (string) $uid,
            'email' => $user->email,
            'key' => Hash::cookieHash($user->pass, $user->id, $expire_in),
            'ip' => Hash::ipHash($_SERVER['REMOTE_ADDR'], $uid, $expire_in),
            'device' => Hash::deviceHash($_SERVER['HTTP_USER_AGENT'], $uid, $expire_in),
            'expire_in' => (string) $expire_in,
        ], $expire_in);
    }

    public function getUser(): User
    {
        $uid = CookieUtils::get('uid');
        $email = CookieUtils::get('email');
        $key = CookieUtils::get('key');
        $ipHash = CookieUtils::get('ip');
        $deviceHash = CookieUtils::get('device');
        $expire_in = CookieUtils::get('expire_in');

        $user = new User();
        $user->isLogin = false;

        if ($uid === null ||
            $email === null ||
            $key === null ||
            $ipHash === null ||
            $deviceHash === null ||
            $expire_in === null
        ) {
            return $user;
        }

        if ($expire_in < time()) {
            return $user;
        }

        if (Config::obtain('enable_login_bind_ip')) {
            $ip = $_SERVER['REMOTE_ADDR'];
            $node = (new Node())->where('ipv4', $ip)->orWhere('ipv6', $ip)->first();

            if ($node === null && $ipHash !== Hash::ipHash($ip, $uid, $expire_in)) {
                return $user;
            }
        }

        if (Config::obtain('enable_login_bind_device')) {
            $ua = $_SERVER['HTTP_USER_AGENT'];

            if ($deviceHash !== Hash::deviceHash($ua, $uid, $expire_in)) {
                return $user;
            }
        }

        $user = (new User())->find($uid);

        if ($user === null) {
            $user = new User();
            $user->isLogin = false;
            return $user;
        }

        if (strtolower($user->email) !== strtolower($email)) {
            $user = new User();
            $user->isLogin = false;
            return $user;
        }

        if (! hash_equals(Hash::cookieHash($user->pass, $user->id, $expire_in), $key)) {
            $user = new User();
            $user->isLogin = false;
            return $user;
        }

        $user->isLogin = true;

        return $user;
    }

    public function logout(): void
    {
        self::forgetDomainCookies();
        CookieUtils::set(self::NOTHING, 0);
    }

    /**
     * 清掉 26.3 及更早的版本发的登录 cookie，留着会挡住现在的；到 26.6 可以连同 setWithDomain 一起删
     */
    private static function forgetDomainCookies(): void
    {
        CookieUtils::setWithDomain(self::NOTHING, 0, preg_replace('/:\d+$/D', '', $_SERVER['HTTP_HOST']));
    }
}

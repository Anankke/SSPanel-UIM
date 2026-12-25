<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\Cookie;
use App\Services\DB;
use App\Utils\Hash;

function loginCookieUser(): User
{
    $user = paymentUser('0');
    $user->passwd = bin2hex(random_bytes(8));
    $user->api_token = bin2hex(random_bytes(16));
    $user->save();

    return $user;
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->cookies = $_COOKIE;
    $this->env = $_ENV;
    $_ENV['enable_login_bind_ip'] = false;
    $_ENV['enable_login_bind_device'] = false;
});

afterEach(function () {
    $_COOKIE = $this->cookies;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('opens the account it was made for', function () {
    [$mine, $other] = [loginCookieUser(), loginCookieUser()];
    $expires = time() + 60;
    $as = static function (User $user) use ($mine, $expires): User {
        $_COOKIE = [
            'uid' => (string) $user->id,
            'email' => $user->email,
            'key' => Hash::cookieHash($mine->pass, $mine->id, $expires),
            'ip' => '',
            'device' => '',
            'expire_in' => (string) $expires,
        ];

        return (new Cookie())->getUser();
    };

    expect($as($mine)->isLogin)->toBeTrue()
        ->and($as($other)->isLogin)->toBeFalse();
});

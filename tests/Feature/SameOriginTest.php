<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('telegram_token', '123456:test-token');
    $this->previousUser = $GLOBALS['user'] ?? null;
    $user = User::find(paymentUser('0')->id);
    $user->is_admin = 1;
    $user->save();
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

/** What the Telegram login widget hands to the page. */
function sameOriginTelegramLogin(): string
{
    $login = ['auth_date' => time(), 'id' => 42];
    $lines = "auth_date={$login['auth_date']}\nid=42";

    return json_encode($login + ['hash' => hash_hmac('sha256', $lines, hash('sha256', '123456:test-token', true))]);
}

it('refuses a change from another origin', function (string $path, string $site) {
    $user = $GLOBALS['user'];
    $before = User::find($user->id)->getAttributes();
    $response = $this->post($path, ['mail' => 1, 'user' => sameOriginTelegramLogin()], ['Sec-Fetch-Site' => $site]);

    expect($response->getStatusCode())->toBe(403)
        ->and(User::find($user->id)->getAttributes())->toBe($before);
})->with(['/user/edit/passwd_reset', '/oauth/telegram', '/admin/setting/im'])->with(['same-site', 'cross-site']);

it('accepts a change from the panel and from clients that do not say where it comes from', function (array $headers) {
    $user = $GLOBALS['user'];

    expect($this->post('/user/edit/daily_mail', ['mail' => 2], $headers)->getStatusCode())->toBe(200)
        ->and(User::find($user->id)->daily_mail_enable)->toBe(2);
})->with([[[]], [['Sec-Fetch-Site' => 'same-origin']], [['Sec-Fetch-Site' => 'none']]]);

it('opens a page from a link on another site', function () {
    expect($this->get('/user/order/create?product_id=999999999', ['Sec-Fetch-Site' => 'cross-site'])->getStatusCode())->toBe(302);
});

it('binds a Telegram account from the page', function () {
    $user = $GLOBALS['user'];
    $bound = static fn (): string => User::find($user->id)->im_value;
    $login = sameOriginTelegramLogin();

    expect($this->get('/oauth/telegram?user=' . rawurlencode($login))->getStatusCode())->toBe(405)
        ->and($bound())->not->toBe('42');

    $this->post('/oauth/telegram', ['user' => $login], ['Sec-Fetch-Site' => 'same-origin']);

    expect($bound())->toBe('42');
});

it('asks for a login before binding an account', function () {
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = false;
    $users = User::count();

    expect($this->post('/oauth/telegram', ['user' => sameOriginTelegramLogin()])->getHeaderLine('Location'))->toBe('/auth/login')
        ->and(User::count())->toBe($users);
});

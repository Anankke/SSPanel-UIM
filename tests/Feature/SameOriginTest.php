<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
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

it('refuses a change from another origin', function (string $path, string $site) {
    $user = $GLOBALS['user'];
    $before = User::find($user->id)->getAttributes();
    $response = $this->post($path, ['mail' => 1], ['Sec-Fetch-Site' => $site]);

    expect($response->getStatusCode())->toBe(403)
        ->and(User::find($user->id)->getAttributes())->toBe($before);
})->with(['/user/edit/passwd_reset', '/oauth/slack', '/admin/setting/im'])->with(['same-site', 'cross-site']);

it('accepts a change from the panel and from clients that do not say where it comes from', function (array $headers) {
    $user = $GLOBALS['user'];

    expect($this->post('/user/edit/daily_mail', ['mail' => 2], $headers)->getStatusCode())->toBe(200)
        ->and(User::find($user->id)->daily_mail_enable)->toBe(2);
})->with([[[]], [['Sec-Fetch-Site' => 'same-origin']], [['Sec-Fetch-Site' => 'none']]]);

it('opens a page from a link on another site', function () {
    expect($this->get('/user/order/create?product_id=999999999', ['Sec-Fetch-Site' => 'cross-site'])->getStatusCode())->toBe(302);
});

it('takes a change by POST', function () {
    $user = $GLOBALS['user'];
    $password = static fn (): string => User::find($user->id)->passwd;
    $before = $password();

    expect($this->get('/user/edit/passwd_reset')->getStatusCode())->toBe(405)
        ->and($password())->toBe($before);

    $this->post('/user/edit/passwd_reset', [], ['Sec-Fetch-Site' => 'same-origin']);

    expect($password())->not->toBe($before);
});

it('asks for a login before a change', function (string $path) {
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = false;
    $users = User::count();

    expect($this->post($path, ['newusername' => 'nobody'])->getHeaderLine('Location'))->toBe('/auth/login')
        ->and(User::count())->toBe($users);
})->with(['/oauth/slack', '/user/edit/username']);

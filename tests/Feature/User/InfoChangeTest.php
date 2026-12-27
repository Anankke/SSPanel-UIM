<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;
use App\Services\Subscribe;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $user = User::find(paymentUser('0')->id);
    $user->method = 'aes-128-gcm';
    $user->theme = 'tabler';
    $user->save();
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('keeps the setting when the value is not one of the choices', function (string $path, string $field, string $value, bool $accepted) {
    $user = $GLOBALS['user'];
    $before = $user->$field;
    $this->post('/user/edit/' . $path, [$field => $value]);

    expect(User::find($user->id)->$field)->toBe($accepted ? $value : $before);
})->with([
    ['method', 'method', 'aes-256-gcm', true],
    ['method', 'method', 'none', false],
    ['method', 'method', '', false],
    ['theme', 'theme', 'tabler', true],
    ['theme', 'theme', '', true],
    ['theme', 'theme', 'missing', false],
    ['theme', 'theme', '../email', false],
]);

it('replaces the link and what the nodes know the user by at once', function () {
    $user = $GLOBALS['user'];
    $link = Subscribe::getUniversalSubLink($user);
    $before = $user->only(['passwd', 'uuid']);
    $answer = json_decode((string) $this->post('/user/edit/subscription_reset')->getBody(), true);
    $after = User::find($user->id);

    expect($answer['ret'])->toBe(1)
        ->and($answer['data'])->toBe([...$after->only(['passwd', 'uuid']), 'subscription-link' => Subscribe::getUniversalSubLink($after)])
        ->and($answer['data']['subscription-link'])->not->toBe($link)
        ->and($after->passwd)->not->toBe($before['passwd'])
        ->and($after->uuid)->not->toBe($before['uuid']);
});

it('keeps the name when the new one is empty', function () {
    $user = $GLOBALS['user'];
    $rename = fn (string $name): array => json_decode(
        (string) $this->post('/user/edit/username', ['newusername' => $name])->getBody(),
        true
    );

    expect($rename('Mei')['ret'])->toBe(1)
        ->and($rename(''))->toBe(['ret' => 0, 'msg' => '请填写新用户名'])
        ->and($rename('  ')['ret'])->toBe(0)
        ->and(User::find($user->id)->user_name)->toBe('Mei');
});

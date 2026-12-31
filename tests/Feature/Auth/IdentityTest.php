<?php

declare(strict_types=1);

use App\Models\MFADevice;
use App\Models\User;
use App\Services\Account\Identity;
use Tests\Fixtures\SoftwareSecurityKey;

require_once __DIR__ . '/../../Fixtures/second-factor.php';

const IDENTITY_PASSWORD = ['identity_password' => SECOND_FACTOR_PASSWORD];

beforeEach(function () {
    secondFactorStart();
    [$this->user, $this->key, $this->jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];
    secondFactorPassword($this->jar, $this->user);
    $this->ask = fn (string $method, string $path, array $body = []): array => secondFactorRequest($this->jar, $method, $path, $body)['json'];
    $this->state = fn (): array => [
        User::query()->find($this->user->id)->email,
        MFADevice::query()->where('userid', $this->user->id)->orderBy('id')->pluck('type')->all(),
    ];
});
afterEach(fn () => secondFactorStop());

it('needs the password while there is no second step', function (string $method, string $path, string $field, bool $moves) {
    $body = ['newemail' => 'secondfactor-new' . $this->user->id . '@example.invalid'];
    $before = ($this->state)();

    expect(($this->ask)($method, $path, $body))->toBe(['ret' => 0, 'msg' => Identity::ASK])
        ->and(($this->ask)($method, $path, $body + ['identity_password' => 'wrong'])['msg'])->toBe('登录密码错误')
        ->and(($this->state)())->toBe($before)
        ->and(($this->ask)($method, $path, $body + IDENTITY_PASSWORD))->toHaveKey($field)
        ->and(($this->state)())->toBe([$moves ? $body['newemail'] : $before[0], []]);
})->with([
    ['POST', '/user/webauthn/start', 'challenge', false],
    ['POST', '/user/fido/start', 'challenge', false],
    ['POST', '/user/totp/start', 'token', false],
    ['POST', '/user/edit/email', 'data', true],
]);

it('needs the second step while there is one', function (string $method, string $path, array $answer, bool $moves, array $left) {
    secondFactorRegisterKey($this->user, $this->key, '/user/fido', $this->jar);
    $secret = secondFactorTotp($this->user);
    $path = str_replace('{key}', (string) MFADevice::query()->where('userid', $this->user->id)->where('type', 'fido')->value('id'), $path);
    $body = ['newemail' => 'secondfactor-new' . $this->user->id . '@example.invalid'];
    $before = ($this->state)();

    expect(($this->ask)($method, $path, $body)['msg'])->toBe(Identity::ASK)
        ->and(($this->ask)($method, $path, $body + IDENTITY_PASSWORD)['msg'])->toBe(Identity::ASK)
        ->and(($this->ask)($method, $path, $body + IDENTITY_PASSWORD + ['identity_code' => secondFactorWrongCode($secret)])['msg'])->toBe('验证码错误')
        ->and(($this->ask)($method, $path, $body + ['identity_key' => '{}'])['ret'])->toBe(0)
        ->and(($this->ask)($method, $path, $body + secondFactorIdentity($this->jar, new SoftwareSecurityKey()))['ret'])->toBe(0)
        ->and(($this->state)())->toBe($before);

    expect(($this->ask)($method, $path, $body + ['identity_code' => secondFactorCode($secret)]))->toMatchArray($answer)
        ->and(($this->state)())->toBe([$moves ? $body['newemail'] : $before[0], $left]);
})->with([
    'add a passkey' => ['POST', '/user/webauthn/start', ['timeout' => 300000], false, ['fido', 'totp']],
    'add a security key' => ['POST', '/user/fido/start', ['timeout' => 300000], false, ['fido', 'totp']],
    'add an authenticator app' => [
        'POST', '/user/totp/start', ['ret' => 0, 'msg' => '您已经注册过TOTP设备，请勿重复注册'], false, ['fido', 'totp'],
    ],
    'change the address' => ['POST', '/user/edit/email', ['ret' => 1], true, ['fido', 'totp']],
    'remove the key' => ['DELETE', '/user/fido/{key}', ['ret' => 1], false, ['totp']],
    'remove the authenticator app' => ['DELETE', '/user/totp', ['ret' => 1], false, ['fido']],
]);

it('takes a key', function (string $method, string $path, string $field, bool $moves, array $left) {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn', $this->jar);
    $path = str_replace('{key}', (string) MFADevice::query()->where('userid', $this->user->id)->value('id'), $path);
    $proof = secondFactorIdentity($this->jar, $this->key);
    $body = ['newemail' => 'secondfactor-new' . $this->user->id . '@example.invalid'];

    $before = ($this->state)();

    expect(($this->ask)($method, $path, $body + $proof))->toHaveKey($field)
        ->and(($this->state)())->toBe([$moves ? $body['newemail'] : $before[0], $left])
        ->and(($this->ask)('POST', '/user/webauthn/start', $proof)['ret'])->toBe(0);
})->with([
    ['POST', '/user/webauthn/start', 'challenge', false, ['passkey']],
    ['POST', '/user/totp/start', 'token', false, ['passkey']],
    ['POST', '/user/edit/email', 'data', true, ['passkey']],
    ['DELETE', '/user/webauthn/{key}', 'msg', false, []],
]);

it('sends the user back to where the key works', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn', $this->jar);
    secondFactorBind($this->user, 'elsewhere.example.com');

    expect(($this->ask)('POST', '/user/webauthn/start', IDENTITY_PASSWORD))->toBe(['ret' => 0, 'msg' => Identity::NONE_HERE])
        ->and(secondFactorRequest($this->jar, 'GET', '/user/identity')['body'])->not->toContain('elsewhere')
        ->and(secondFactorRequest($this->jar, 'GET', '/user/edit')['body'])->toContain(Identity::NONE_HERE)->not->toContain('elsewhere');
});

it('adds nothing that was not started', function () {
    $options = ['rp' => ['id' => 'test.example.com'], 'challenge' => 'AAAA'];

    foreach (['/user/webauthn', '/user/fido'] as $path) {
        expect(($this->ask)('POST', $path, $this->key->register($options, SECOND_FACTOR_ORIGIN, 'key'))['ret'])->toBe(0);
    }

    expect(($this->ask)('POST', '/user/totp', ['code' => '000000'])['ret'])->toBe(0)
        ->and(($this->state)()[1])->toBe([]);
});

it('answers a page that starts a registration the earlier way', function (string $path) {
    $response = secondFactorRequest($this->jar, 'GET', $path);

    expect($response['status'])->toBe(200)
        ->and($response['json'])->toBe(['ret' => 0, 'msg' => Identity::ASK]);
})->with(['/user/webauthn', '/user/fido', '/user/totp']);

it('limits the tries for the password', function (string $path, array $body, string $field) {
    for ($i = 1; $i <= 10; $i++) {
        expect(($this->ask)('POST', $path, [$field => 'wrong'] + $body)['msg'])->toEndWith('密码错误');
    }

    expect(($this->ask)('POST', $path, [$field => SECOND_FACTOR_PASSWORD] + $body)['msg'])->toBe('登录失败次数过多，请十分钟后再试');
})->with([
    ['/user/webauthn/start', [], 'identity_password'],
    ['/user/edit/password', ['new_password' => 'another good password', 'confirm_new_password' => 'another good password'], 'password'],
    ['/user/edit/kill', [], 'password'],
]);

it('forgets wrong passwords after the right one', function () {
    for ($i = 1; $i <= 12; $i++) {
        ($this->ask)('POST', '/user/webauthn/start', ['identity_password' => 'wrong']);
        expect(($this->ask)('POST', '/user/webauthn/start', IDENTITY_PASSWORD))->toHaveKey('challenge');
    }
});

<?php

declare(strict_types=1);

use App\Models\MFADevice;
use App\Models\User;
use App\Services\Cache;
use App\Services\MFA\PendingLogin;
use App\Services\MFA\WebAuthn;
use App\Services\Password;
use Tests\Fixtures\Site;
use Tests\Fixtures\SoftwareSecurityKey;

require_once __DIR__ . '/../../Fixtures/second-factor.php';

beforeEach(function () {
    secondFactorStart();
    [$this->user, $this->key, $this->jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];
    $this->devices = fn (): array => MFADevice::query()->where('userid', $this->user->id)->orderBy('id')->get()->all();
});
afterEach(function () {
    siteSetting('theme', 'tabler');
    secondFactorStop();
});

it('asks for the passkey after the password', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');

    expect(secondFactorPassword($this->jar, $this->user)['redirect'])->toBe('/auth/mfa')
        ->and(secondFactorIsLoggedIn($this->jar, $this->user))->toBeFalse()
        ->and(secondFactorRequest($this->jar, 'GET', '/auth/mfa')['body'])->toContain("authenticate('/auth/fido')")
        ->and(secondFactorRequest($this->jar, 'GET', '/auth/fido')['json']['userVerification'])->toBe('preferred')
        ->and(secondFactorKeyStep($this->jar, $this->key)['json']['msg'])->toBe('登录成功')
        ->and(secondFactorIsLoggedIn($this->jar, $this->user))->toBeTrue();
});

it('takes a security key that does not verify the user for the second step only', function () {
    $key = new SoftwareSecurityKey(verifiesUser: false);
    expect(secondFactorRegisterKey($this->user, $key, '/user/webauthn')['json']['ret'])->toBe(0)
        ->and(secondFactorRegisterKey($this->user, $key, '/user/fido')['json']['ret'])->toBe(1);

    secondFactorPassword($this->jar, $this->user);
    [$jar, $strong] = [[], new SoftwareSecurityKey()];
    secondFactorRegisterKey(secondFactorUser(), $strong, '/user/fido');

    expect(secondFactorKeyStep($this->jar, $key)['json']['msg'])->toBe('登录成功')
        ->and(secondFactorKeyLogin($jar, $key)['json']['ret'])->toBe(0)
        ->and(secondFactorKeyLogin($jar, $strong)['json'])->toBe(['ret' => 0, 'msg' => '设备未注册']);
});

it('refuses the key of somebody else', function () {
    $other = new SoftwareSecurityKey();
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorRegisterKey(secondFactorUser(), $other, '/user/webauthn');
    secondFactorPassword($this->jar, $this->user);

    expect(secondFactorKeyStep($this->jar, $other)['json'])->toBe(['ret' => 0, 'msg' => '设备未注册']);
});

it('stays logged in as long as asked for', function (string $remember, int $days) {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    $wrong = ['email' => $this->user->email, 'password' => 'wrong'];
    $before = time();
    array_map(fn (): array => secondFactorRequest($this->jar, 'POST', '/auth/login', $wrong), range(1, 10));
    secondFactorKeyLogin($this->jar, $this->key, ['remember_me' => $remember]);
    $jar = [];

    expect((int) $this->jar['expire_in'] - $before)->toBeGreaterThanOrEqual($days * 86400)->toBeLessThan(($days + 1) * 86400)
        ->and(secondFactorPassword($jar, $this->user)['redirect'])->toBe('/auth/mfa');
})->with([['true', 7], ['false', 0]]);

it('registers and uses a key of each algorithm it offers', function (int $algorithm) {
    $key = new SoftwareSecurityKey($algorithm);
    secondFactorPassword($this->jar, $this->user);
    $options = secondFactorRequest($this->jar, 'POST', '/user/webauthn/start', ['identity_password' => SECOND_FACTOR_PASSWORD])['json'];

    expect(array_column($options['pubKeyCredParams'], 'alg'))->toBe([-7, -8, -257])
        ->and($options['timeout'])->toBe(300000)
        ->and((new Cache())->initRedis()->ttl('webauthn_challenge:register:passkey:' . $this->user->id))->toBeGreaterThan(300)
        ->and($options['authenticatorSelection'])->toMatchArray(['residentKey' => 'required', 'userVerification' => 'required'])
        ->and(secondFactorRequest($this->jar, 'POST', '/user/webauthn', $key->register($options, SECOND_FACTOR_ORIGIN, 'key'))['json']['ret'])->toBe(1);

    $jar = [];

    expect(secondFactorKeyLogin($jar, $key)['json']['msg'])->toBe('登录成功')
        ->and(secondFactorIsLoggedIn($jar, $this->user))->toBeTrue();
})->with([-8, -7, -257]);

it('registers a key once', function (string $first, string $second) {
    secondFactorPassword($this->jar, $this->user);
    secondFactorRegisterKey($this->user, $this->key, $first, $this->jar);

    $options = secondFactorRequest($this->jar, 'POST', $second . '/start', secondFactorIdentity($this->jar, $this->key))['json'];

    expect(array_column($options['excludeCredentials'], 'id'))
        ->toBe([($this->devices)()[0]->rawid])
        ->and(secondFactorRegisterKey($this->user, $this->key, $second, $this->jar, secondFactorIdentity($this->jar, $this->key))['json'])
        ->toBe(['ret' => 0, 'msg' => '这把钥匙已经添加过了'])
        ->and(secondFactorRegisterKey(secondFactorUser(), $this->key, $second)['json']['ret'])->toBe(0)
        ->and(($this->devices)())->toHaveCount(1);
})->with([['/user/webauthn', '/user/webauthn'], ['/user/webauthn', '/user/fido'], ['/user/fido', '/user/webauthn']]);

it('treats several rows of a key as one', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    $copy = ($this->devices)()[0]->replicate();
    $copy->type = 'fido';
    $copy->created_at = ($this->devices)()[0]->created_at;
    $copy->save();
    secondFactorPassword($this->jar, $this->user);

    expect(secondFactorRequest($this->jar, 'GET', '/auth/fido')['json']['allowCredentials'])->toHaveCount(1);

    secondFactorKeyStep($this->jar, $this->key);
    [$one, $two] = ($this->devices)();

    expect($one->body)->toBe($two->body)
        ->and($one->used_at)->not->toBeNull()
        ->and($two->used_at)->toBe($one->used_at)
        ->and(secondFactorRequest($this->jar, 'GET', '/user/edit')['body'])->toContain('/user/webauthn/' . $one->id)->not->toContain('/user/fido/' . $two->id);

    secondFactorRequest($this->jar, 'DELETE', '/user/webauthn/' . $one->id, secondFactorIdentity($this->jar, $this->key));

    expect(($this->devices)())->toBe([]);
});

it('asks for a second step where the key cannot be used', function (string $theme) {
    siteSetting('theme', $theme);
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorBind($this->user, 'elsewhere.example.com');

    expect(secondFactorPassword($this->jar, $this->user)['redirect'])->toBe('/auth/mfa');

    $page = secondFactorRequest($this->jar, 'GET', '/auth/mfa')['body'];
    $options = secondFactorRequest($this->jar, 'GET', '/auth/fido');

    expect($page)->toContain('你的通行密钥是在本站另一个网址加的')->not->toContain('elsewhere.example.com')->not->toContain('id="webauthnLogin"')
        ->and($options['json']['ret'])->toBe(0)
        ->and($options['json']['msg'])->toContain('你的通行密钥是在本站另一个网址加的')
        ->and($options['body'])->not->toContain('elsewhere')
        ->and($this->user->checkMfaStatus())->toMatchArray(['totp' => false, 'fido' => true]);
})->with(['tabler', 'material']);

it('offers only what works here', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorBind($this->user, 'elsewhere.example.com');
    secondFactorTotp($this->user);
    secondFactorPassword($this->jar, $this->user);

    expect(secondFactorRequest($this->jar, 'GET', '/auth/mfa')['body'])->toContain('/auth/totp')
        ->not->toContain('id="webauthnLogin"')->not->toContain('另一个网址')->not->toContain('elsewhere');
});

it('counts a passkey without a domain once it has been used', function (Closure $use) {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorBind($this->user, null);

    expect(secondFactorPassword($this->jar, $this->user)['redirect'])->toBe('/user');

    $page = function (string $theme): string {
        $this->user->update(['theme' => $theme]);

        return secondFactorRequest($this->jar, 'GET', '/user/edit')['body'];
    };

    expect([$page('tabler'), $page('material')])->each->toContain('用它登录过一次，才当第二步');

    $jar = [];

    expect($use($jar, $this->user, $this->key)['json']['msg'])->toBe('登录成功')
        ->and(($this->devices)()[0]->rpId())->toBe('test.example.com')
        ->and([$page('tabler'), $page('material')])->each->not->toContain('用它登录过一次，才当第二步');

    $jar = [];
    MFADevice::query()->where('userid', $this->user->id)->where('type', 'totp')->delete();

    expect(secondFactorPassword($jar, $this->user)['redirect'])->toBe('/auth/mfa');
})->with([
    'to log in' => [static fn (array &$jar, User $user, SoftwareSecurityKey $key): array => secondFactorKeyLogin($jar, $key)],
    'as the second step' => [static function (array &$jar, User $user, SoftwareSecurityKey $key): array {
        secondFactorTotp($user);
        secondFactorPassword($jar, $user);

        return secondFactorKeyStep($jar, $key);
    }],
]);

it('goes on with a login that an earlier version began', function () {
    secondFactorTotp($this->user);
    $token = bin2hex(random_bytes(32));
    PendingLogin::create($token, [
        'userid' => $this->user->id,
        'method' => ['require' => true, 'fido' => false, 'totp' => true],
        'redir' => '/user',
        'remember_me' => 0,
    ]);
    $jar = ['mfa_login' => $token];

    expect(secondFactorRequest($jar, 'GET', '/auth/mfa')['status'])->toBe(200);
});

it('works beside a damaged row', function (string $body, string $type, string $page) {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    $good = ($this->devices)()[0];
    $bad = new MFADevice();
    $bad->forceFill(['rawid' => 'damaged', 'body' => $body, 'type' => $type] + array_diff_key($good->getAttributes(), ['id' => 0]))->save();
    secondFactorPassword($this->jar, $this->user);

    expect(secondFactorKeyStep($this->jar, $this->key)['json']['msg'])->toBe('登录成功')
        ->and(secondFactorRequest($this->jar, 'POST', '/user/webauthn/start', secondFactorIdentity($this->jar, $this->key))['json']['excludeCredentials'])->toHaveCount(1);

    $good->delete();
    $jar = [];

    expect(secondFactorPassword($jar, $this->user)['redirect'])->toBe($page);

    if ($type === 'fido') {
        expect(secondFactorRequest($jar, 'GET', '/auth/mfa')['status'])->toBe(200)
            ->and(secondFactorRequest($jar, 'GET', '/auth/fido')['json']['ret'])->toBe(0);
    }
})->with(['', '{"publicKeyCredentialId":"ab', '[]', '{"credentialPublicKey":"AA","rpId":5}'])->with([['passkey', '/user'], ['fido', '/auth/mfa']]);

it('explains that the number of a key is too long to keep', function () {
    $key = new SoftwareSecurityKey(idLength: 192);
    $options = WebAuthn::registerRequest($this->user, 'passkey');

    expect(WebAuthn::registerHandle($this->user, 'passkey', $key->register($options, SECOND_FACTOR_ORIGIN, 'key')))
        ->toBe(['ret' => 0, 'msg' => '这把钥匙的编号太长，存不下，请换一把']);
});

it('ends a pending login when the password changes', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorPassword($this->jar, $this->user);
    $options = secondFactorRequest($this->jar, 'GET', '/auth/fido')['json'];
    Password::change($this->user, 'another good password');

    expect(secondFactorRequest($this->jar, 'POST', '/auth/fido', $this->key->sign($options, SECOND_FACTOR_ORIGIN))['redirect'])->toBe('/auth/login')
        ->and(secondFactorIsLoggedIn($this->jar, $this->user))->toBeFalse();
});

it('keeps as much of a long name as fits', function () {
    secondFactorPassword($this->jar, $this->user);
    $options = secondFactorRequest($this->jar, 'POST', '/user/webauthn/start', ['identity_password' => SECOND_FACTOR_PASSWORD])['json'];
    secondFactorRequest($this->jar, 'POST', '/user/webauthn', $this->key->register($options, SECOND_FACTOR_ORIGIN, str_repeat('钥', 300)));

    expect(($this->devices)()[0]->name)->toBe(str_repeat('钥', 255));
});

it('leaves nothing of a user who is deleted', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');

    expect($this->user->kill())->toBeTrue()
        ->and(($this->devices)())->toBe([]);
});

it('adds nothing for a user who is gone', function () {
    $options = WebAuthn::registerRequest($this->user, 'passkey');
    User::query()->where('id', $this->user->id)->delete();

    expect(WebAuthn::registerHandle($this->user, 'passkey', $this->key->register($options, SECOND_FACTOR_ORIGIN, 'key'))['ret'])->toBe(0)
        ->and(($this->devices)())->toBe([]);
});

it('starts over when the devices are gone', function () {
    secondFactorRegisterKey($this->user, $this->key, '/user/webauthn');
    secondFactorPassword($this->jar, $this->user);
    $this->user->disableMfa();
    $jar = $this->jar;

    expect(secondFactorRequest($jar, 'GET', '/auth/fido')['redirect'])->toBe('/auth/login')
        ->and(secondFactorRequest($this->jar, 'GET', '/auth/mfa')['location'])->toBe('/auth/login')
        ->and(secondFactorPassword($this->jar, $this->user)['redirect'])->toBe('/user');
});

it('forgets the keys of a domain the site has left', function () {
    $site = new Site();

    try {
        $site->install();
        $add = static fn (int $user, string $type, array $body): bool => $site->db->table('mfa_devices')->insert([
            'userid' => $user, 'type' => $type, 'name' => 'x', 'rawid' => $type . $user . ($body['rpId'] ?? ''), 'body' => json_encode($body), 'created_at' => '2026-01-01 00:00:00',
        ]);
        $add(1, 'passkey', ['rpId' => 'old.example.com']);
        $add(2, 'passkey', ['rpId' => 'old.example.com', 'credentialPublicKey' => 'AA']);
        $add(2, 'fido', ['rpId' => 'old.example.com']);
        $add(2, 'totp', ['token' => 'x']);
        $add(3, 'passkey', ['rpId' => 'old.example.com']);
        $add(3, 'passkey', ['credentialPublicKey' => 'AA']);
        $add(4, 'passkey', ['rpId' => 'test.example.com']);
        $left = static fn (): int => $site->db->table('mfa_devices')->count();

        [$code, $said] = $site->xcatAnswering('n', 'Tool', 'forgetPasskeys', 'OLD.example.com');
        expect($code)->toBe(0)->and($said)->toContain('4 把')->toContain('3 个人')->toContain('2 个人删完就只剩密码')->and($left())->toBe(7);

        expect($site->xcatAnswering('y', 'Tool', 'forgetPasskeys', 'old.example.com')[1])->toContain('已删除')
            ->and($site->db->table('mfa_devices')->orderBy('userid')->pluck('userid')->all())->toEqual([2, 3, 4])
            ->and($site->xcat('Tool', 'forgetPasskeys', 'test.example.com')[0])->toBe(1)
            ->and($site->xcat('Tool', 'forgetPasskeys')[0])->toBe(1)
            ->and($left())->toBe(3);
    } finally {
        $site->remove();
    }
});

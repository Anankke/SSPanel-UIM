<?php

declare(strict_types=1);

use App\Models\MFADevice;
use App\Models\User;
use App\Services\MFA\TOTP;
use App\Services\Password;
use App\Services\RateLimit;
use OTPHP\TOTP as Otp;
use Symfony\Component\Clock\MockClock;
use Tests\Fixtures\Site;

require_once __DIR__ . '/../../Fixtures/second-factor.php';

const TOTP_USED = ['ret' => 0, 'msg' => '这个码刚用过，等 App 换下一个再输'];

beforeEach(function () {
    secondFactorStart();
    $this->user = secondFactorUser();
    $this->login = function (string $code): array {
        $jar = [];
        secondFactorPassword($jar, $this->user);

        return secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => $code])['json'];
    };
    $this->devices = fn (): array => MFADevice::query()->where('userid', $this->user->id)->where('type', 'totp')->get()->all();
});
afterEach(fn () => secondFactorStop());

it('takes a code once, and none from before it', function () {
    $secret = secondFactorTotp($this->user);

    expect(($this->login)(secondFactorCode($secret))['ret'])->toBe(1)
        ->and(($this->login)(secondFactorCode($secret)))->toBe(TOTP_USED)
        ->and(($this->login)(secondFactorCode($secret, 1))['ret'])->toBe(1)
        ->and(($this->login)(secondFactorCode($secret)))->toBe(TOTP_USED)
        ->and(($this->login)(secondFactorCode($secret, 2))['msg'])->toBe('验证码错误')
        ->and(($this->devices)()[0]->used_at)->not->toBeNull();

    $this->secondFactorTime += 60;

    expect(($this->login)(secondFactorCode($secret))['ret'])->toBe(1);
});

it('takes a code once when it comes several times at once', function () {
    $secret = secondFactorTotp($this->user);
    $code = Otp::createFromSecret($secret, new MockClock())->at(time());

    expect(race(array_fill(0, RACERS, ['code', $this->user->id, 0, $code])))->toBe(1);
});

it('takes a code with spaces in it', function () {
    $code = secondFactorCode(secondFactorTotp($this->user));

    expect(($this->login)(' ' . substr($code, 0, 3) . ' ' . substr($code, 3) . "\n")['ret'])->toBe(1);
});

it('stops after twenty wrong codes a day from any address until the password changes', function (Closure $change) {
    $secret = secondFactorTotp($this->user);

    for ($i = 1; $i <= 5; $i++) {
        $this->secondFactorAddress = '127.0.1.' . $i;
        $jar = [];
        secondFactorPassword($jar, $this->user);

        for ($j = 1; $j <= 4; $j++) {
            expect(secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)])['json']['msg'])->toBe('验证码错误');
        }
    }

    $this->secondFactorAddress = '127.0.2.1';

    expect(($this->login)(secondFactorCode($secret))['msg'])->toStartWith('验证码错得太多，请 24 小时后再试');

    $change($this->user);

    expect(TOTP::assertHandle($this->user, Otp::createFromSecret($secret, new MockClock())->at(time()))['ret'])->toBe(1);
})->with([
    'by the user' => [static function (User $user): void {
        $server = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        Password::replace($user, SECOND_FACTOR_PASSWORD, 'another good password');
        $_SERVER = $server;
    }],
    'after a mail' => [static fn (User $user) => Password::reset($user, 'another good password')],
]);

it('starts counting again when all passwords are reset', function () {
    $site = new Site();
    $limit = new RateLimit();

    try {
        $site->install();
        $id = $site->db->table('user')->insertGetId([
            'email' => 'reset@example.com', 'pass' => 'x', 'passwd' => 'x', 'uuid' => '0a1b2c3d-0000-4000-8000-000000000008', 'port' => 1, 'remark' => '',
        ]);
        // The user of another test may have the same number.
        $limit->forgetWrongCodes($id);

        for ($i = 1; $i <= 20; $i++) {
            expect($limit->takeWrongCode($id))->toBeTrue();
        }

        expect($limit->takeWrongCode($id))->toBeFalse()
            ->and($site->xcat('Tool', 'resetPassword')[0])->toBe(0)
            ->and($limit->takeWrongCode($id))->toBeTrue();
    } finally {
        $limit->forgetWrongCodes($id ?? 0);
        $site->remove();
    }
});

it('refuses with a message when the secret cannot be read', function (string $body) {
    secondFactorTotp($this->user);
    ($this->devices)()[0]->update(['body' => $body]);

    expect(($this->login)('123456'))->toBe(['ret' => 0, 'msg' => '您还没有注册TOTP设备，请先注册']);
})->with(['', '{}', '{"token":["A"]}', '{"token":5}', '{"token":""}', '{"token":"1890"}']);

it('counts only the wrong codes', function () {
    $secret = secondFactorTotp($this->user);
    $now = static fn (): string => Otp::createFromSecret($secret, new MockClock())->at(time());
    $wrong = secondFactorWrongCode($secret);

    expect(TOTP::assertHandle($this->user, $now())['ret'])->toBe(1);

    for ($i = 1; $i <= 25; $i++) {
        TOTP::assertHandle($this->user, $now());
        TOTP::assertHandle($this->user, '');
    }

    for ($i = 1; $i <= 20; $i++) {
        expect(TOTP::assertHandle($this->user, $wrong)['msg'])->toBe('验证码错误');
    }

    expect(TOTP::assertHandle($this->user, $wrong)['msg'])->toContain('24 小时');
});

it('gives parallel wrong codes no extra tries', function () {
    $wrong = secondFactorWrongCode(secondFactorTotp($this->user));

    for ($i = 1; $i <= 10; $i++) {
        TOTP::assertHandle($this->user, $wrong);
    }

    expect(race(array_fill(0, RACERS, ['wrong-code', $this->user->id, 0, $wrong])))->toBe(10)
        ->and(TOTP::assertHandle($this->user, $wrong)['msg'])->toContain('24 小时');
});

it('is registered once', function () {
    $jar = [];
    secondFactorPassword($jar, $this->user);
    $secret = secondFactorStartTotp($jar)['token'];

    expect($secret)->toMatch('/\A[A-Z2-7]{32}\z/')
        ->and(race(array_fill(0, RACERS, ['add-code', $this->user->id, 0, Otp::createFromSecret($secret, new MockClock())->at(time())])))->toBe(1)
        ->and(($this->devices)())->toHaveCount(1)
        ->and(TOTP::registerRequest($this->user))->toBe(['ret' => 0, 'msg' => '您已经注册过TOTP设备，请勿重复注册']);
});

it('does not take the code of the registration again', function () {
    $jar = [];
    secondFactorPassword($jar, $this->user);
    $secret = secondFactorStartTotp($jar)['token'];

    expect(secondFactorRequest($jar, 'POST', '/user/totp', ['code' => secondFactorCode($secret)])['json']['ret'])->toBe(1)
        ->and(($this->login)(secondFactorCode($secret)))->toBe(TOTP_USED)
        ->and(($this->login)(secondFactorCode($secret, 1))['ret'])->toBe(1);
});

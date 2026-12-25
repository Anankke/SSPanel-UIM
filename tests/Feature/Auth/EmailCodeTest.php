<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;

const EMAIL_CODE_WRONG = ['ret' => 0, 'msg' => '你的邮箱验证码不正确'];

function emailCodeAddress(): string
{
    return 'email-code-' . bin2hex(random_bytes(6)) . '@example.com';
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('reg_email_verify', 1);
    Config::set('email_request_ip_limit', 1000);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $GLOBALS['user'] = null;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'] + $_SERVER;

    $this->send = fn (string $uri, array $body): ?array => json_decode(
        (string) $this->post($uri, $body)->getBody(),
        true
    );
    $this->code = function (string $uri, string $address): string {
        $redis = (new Cache())->initRedis();
        $before = $redis->keys('email_verify:*');
        expect(($this->send)($uri, ['email' => $address])['ret'])->toBe(1);

        return substr(array_values(array_diff($redis->keys('email_verify:*'), $before))[0], strlen('email_verify:'));
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    DB::connection()->rollBack();
});

it('registers the address that the code was sent to and no other', function () {
    [$sent, $other] = [emailCodeAddress(), emailCodeAddress()];
    $form = [
        'tos' => 'true',
        'name' => 'email code',
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
        'invite_code' => '',
        'emailcode' => ($this->code)('/auth/send', $sent),
    ];

    expect(($this->send)('/auth/register', ['email' => $other] + $form))->toBe(EMAIL_CODE_WRONG)
        ->and((new User())->where('email', $other)->exists())->toBeFalse();

    // The sign-in that follows sets cookies, for which it is too late once the test run has printed something.
    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'headers already sent'));

    try {
        $this->post('/auth/register', ['email' => strtoupper($sent)] + $form);
    } finally {
        restore_error_handler();
    }

    expect((new User())->where('email', $sent)->exists())->toBeTrue();
});

it('changes an account to the address that the code was sent to and no other', function () {
    $user = paymentUser('0');
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
    [$old, $sent] = [$user->email, 'New-' . emailCodeAddress()];
    $code = ($this->code)('/user/edit/send', $sent);

    expect(($this->send)('/user/edit/email', ['newemail' => emailCodeAddress(), 'emailcode' => $code]))->toBe(EMAIL_CODE_WRONG)
        ->and((new User())->find($user->id)->email)->toBe($old)
        ->and(($this->send)('/user/edit/email', ['newemail' => $sent, 'emailcode' => $code])['ret'])->toBe(1)
        ->and((new User())->find($user->id)->email)->toBe($sent);
});

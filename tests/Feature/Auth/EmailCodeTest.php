<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\MailLab;
use Tests\Fixtures\Site;

const EMAIL_CODE_WRONG = ['ret' => 0, 'msg' => '你的邮箱验证码不正确'];

function emailCodeAddress(): string
{
    return 'email-code-' . bin2hex(random_bytes(6)) . '@example.com';
}

function emailCodeSignIn(Closure $request): mixed
{
    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'headers already sent'));

    try {
        return $request();
    } finally {
        restore_error_handler();
    }
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('reg_email_verify', 1);
    Config::set('email_request_ip_limit', 1000);
    $this->lab = new MailLab();

    foreach (MailLab::job('smtp', $this->lab->serve(['type' => 'smtp']))['config'] as $item => $value) {
        Config::set($item, $value);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $GLOBALS['user'] = null;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'] + $_SERVER;

    $this->send = fn (string $uri, array $body): ?array => json_decode(
        (string) $this->post($uri, $body)->getBody(),
        true
    );
    $this->code = function (string $uri, string $address): string {
        expect(($this->send)($uri, ['email' => $address])['ret'])->toBe(1);
        $code = (new Cache())->initRedis()->get('email_verify:' . strtolower($address));
        expect($code)->toMatch('/^\d{6}$/');

        return $code;
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    $this->lab->close();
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

    emailCodeSignIn(fn () => $this->post('/auth/register', ['email' => strtoupper($sent)] + $form));

    expect((new User())->where('email', $sent)->exists())->toBeTrue();
});

it('changes an account to the address that the code was sent to and no other', function () {
    $user = paymentUser('0');
    $user->update(['pass' => quickPasswordHash('correct horse battery')]);
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
    $proof = ['identity_password' => 'correct horse battery'];
    [$old, $sent] = [$user->email, 'New-' . emailCodeAddress()];
    $code = ($this->code)('/user/edit/send', $sent);

    expect(($this->send)('/user/edit/email', $proof + ['newemail' => emailCodeAddress(), 'emailcode' => $code]))->toBe(EMAIL_CODE_WRONG)
        ->and((new User())->find($user->id)->email)->toBe($old)
        ->and(emailCodeSignIn(fn () => ($this->send)('/user/edit/email', $proof + ['newemail' => $sent, 'emailcode' => $code]))['ret'])->toBe(1)
        ->and((new User())->find($user->id)->email)->toBe(strtolower($sent));
});

it('limits the tries for a code', function () {
    $address = emailCodeAddress();
    $code = ($this->code)('/auth/send', $address);
    $form = [
        'email' => $address,
        'tos' => 'true',
        'name' => 'email code',
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
        'invite_code' => '',
    ];

    for ($try = 0; $try < 10; $try++) {
        expect(($this->send)('/auth/register', ['emailcode' => 'wrong'] + $form))->toBe(EMAIL_CODE_WRONG);
    }

    expect(($this->send)('/auth/register', ['emailcode' => $code] + $form)['ret'])->toBe(0)
        ->and((new User())->where('email', $address)->exists())->toBeFalse();
});

it('registers an account once', function () {
    putenv('PHP_CLI_SERVER_WORKERS=2');
    $site = new Site();
    putenv('PHP_CLI_SERVER_WORKERS');

    try {
        $site->install();
        $site->db->table('config')->where('item', 'reg_email_verify')->update(['value' => 1]);
        $redis = (new Cache())->initRedis();
        $address = emailCodeAddress();
        $redis->setex('email_verify:' . $address, 60, '123456');
        $register = fn () => $site->requestAsync('POST', '/auth/register', ['form_params' => [
            'tos' => 'true',
            'name' => 'email code',
            'email' => $address,
            'password' => 'correct horse battery',
            'confirm_password' => 'correct horse battery',
            'invite_code' => '',
            'emailcode' => '123456',
        ]]);

        $redis->rawCommand('CLIENT', 'PAUSE', '1500', 'WRITE');
        $answers = Utils::unwrap([$register(), $register()]);
    } finally {
        $site->remove();
    }

    expect(array_map(static fn (ResponseInterface $answer): int => $answer->getStatusCode(), $answers))->toBe([200, 200])
        ->and(array_filter($answers, static fn (ResponseInterface $answer): bool => $answer->hasHeader('HX-Redirect')))->toHaveCount(1);
});

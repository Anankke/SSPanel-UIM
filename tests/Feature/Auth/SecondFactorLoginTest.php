<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\MFADevice;
use App\Models\User;
use App\Services\Cache;
use App\Services\MFA\PendingLogin;
use App\Services\MFA\WebAuthn;
use Ramsey\Uuid\Uuid;
use Tests\Fixtures\SoftwareSecurityKey;
use Vectorface\GoogleAuthenticator;

const SECOND_FACTOR_EMAIL_PATTERN = 'secondfactor%@example.invalid';
const SECOND_FACTOR_ORIGIN = 'https://test.example.com';
const SECOND_FACTOR_PASSWORD = 'correct horse battery';

function secondFactorServer(): array
{
    for ($attempt = 0; $attempt < 10; $attempt++) {
        // Below the ephemeral ports: a connection to one of those that nobody listens on can end up at itself.
        $port = random_int(20000, 32767);
        $null = ['file', '/dev/null', 'w'];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../Fixtures/panel-router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null],
            $pipes
        );

        for ($i = 0; $i < 60 && proc_get_status($process)['running']; $i++) {
            $socket = secondFactorConnect($port);

            if ($socket !== false) {
                fclose($socket);
                // Time for a server that found the port taken to exit, it was another one that answered then.
                usleep(50000);

                if (proc_get_status($process)['running']) {
                    return [$process, $port];
                }
            }

            usleep(50000);
        }

        proc_terminate($process);
        proc_close($process);
    }

    throw new RuntimeException('could not start the PHP built-in server');
}

function secondFactorConnect(int $port)
{
    set_error_handler(static fn (): bool => true);

    try {
        return fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
    } finally {
        restore_error_handler();
    }
}

/**
 * Every visitor has a cookie jar of their own. The panel only sets Secure cookies, which curl would not send back over
 * plain HTTP, so the jar is kept here.
 */
function secondFactorRequest(array &$jar, string $method, string $path, ?array $body = null): array
{
    $headers = ['Host: test.example.com', 'User-Agent: pest'];

    if ($jar !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(
            static fn (string $name, string $value): string => $name . '=' . $value,
            array_keys($jar),
            $jar
        ));
    }

    $curl = curl_init('http://127.0.0.1:' . test()->secondFactorPort . $path);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
    $answer = curl_exec($curl);

    if ($answer === false) {
        throw new RuntimeException("{$method} {$path}: " . curl_error($curl));
    }

    [$head, $content] = explode("\r\n\r\n", $answer, 2) + ['', ''];
    $response = [
        'status' => curl_getinfo($curl, CURLINFO_HTTP_CODE),
        'location' => null,
        'redirect' => null,
        'cookies' => [],
        'body' => $content,
        'json' => json_decode($content, true),
    ];

    foreach (explode("\r\n", $head) as $line) {
        [$name, $value] = explode(': ', $line, 2) + ['', ''];

        if (strcasecmp($name, 'Location') === 0) {
            $response['location'] = $value;
        } elseif (strcasecmp($name, 'HX-Redirect') === 0) {
            $response['redirect'] = $value;
        } elseif (strcasecmp($name, 'Set-Cookie') === 0) {
            [$pair] = explode(';', $value, 2);
            [$cookie, $content] = explode('=', $pair, 2);
            $response['cookies'][$cookie] = $value;

            if ($content === '' || $content === 'deleted') {
                unset($jar[$cookie]);
            } else {
                $jar[$cookie] = $content;
            }
        }
    }

    return $response;
}

function secondFactorUser(): User
{
    $user = new User();
    $user->email = 'secondfactor' . bin2hex(random_bytes(6)) . '@example.invalid';
    $user->user_name = 'secondfactor';
    $user->pass = quickPasswordHash(SECOND_FACTOR_PASSWORD);
    $user->api_token = bin2hex(random_bytes(32));
    $user->port = random_int(20000, 60000);
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = Uuid::uuid4()->toString();
    $user->class_expire = date('Y-m-d H:i:s', strtotime('+1 year'));
    $user->theme = 'tabler';
    $user->locale = 'zh_CN';
    $user->save();

    return $user;
}

function secondFactorDevice(User $user, string $type, array $body): void
{
    $device = new MFADevice();
    $device->userid = $user->id;
    $device->name = strtoupper($type);
    $device->rawid = strtoupper($type);
    $device->body = json_encode($body);
    $device->type = $type;
    $device->created_at = date('Y-m-d H:i:s');
    $device->save();
}

function secondFactorTotp(User $user): string
{
    $secret = (new GoogleAuthenticator())->createSecret(32);
    secondFactorDevice($user, 'totp', ['token' => $secret]);

    return $secret;
}

function secondFactorCode(string $secret): string
{
    return (new GoogleAuthenticator())->getCode($secret);
}

function secondFactorWrongCode(string $secret): string
{
    $slice = intdiv(time(), 30);
    $valid = array_map(
        static fn (int $offset): string => (new GoogleAuthenticator())->getCode($secret, $slice + $offset),
        range(-2, 3)
    );

    for ($code = 0; in_array(sprintf('%06d', $code), $valid, true); $code++);

    return sprintf('%06d', $code);
}

function secondFactorPassword(array &$jar, User $user): array
{
    return secondFactorRequest($jar, 'POST', '/auth/login', [
        'email' => $user->email,
        'password' => SECOND_FACTOR_PASSWORD,
        'remember_me' => 'false',
    ]);
}

function secondFactorIsLoggedIn(array $jar, User $user): bool
{
    $response = secondFactorRequest($jar, 'GET', '/user/profile');

    return $response['status'] === 200 && ($jar['uid'] ?? null) === (string) $user->id;
}

function secondFactorKeys(): array
{
    $redis = (new Cache())->initRedis();

    return array_merge($redis->keys('mfa_login_*'), $redis->keys('fido_assertion_*'), $redis->keys('webauthn_assertion_*'));
}

function secondFactorRegisterKey(User $user, SoftwareSecurityKey $key, string $path): array
{
    $jar = [];
    secondFactorPassword($jar, $user);
    $options = secondFactorRequest($jar, 'GET', $path)['json'];

    return secondFactorRequest($jar, 'POST', $path, $key->register($options, SECOND_FACTOR_ORIGIN, 'test key'));
}

beforeEach(function () {
    $keys = secondFactorKeys();

    if ($keys !== []) {
        (new Cache())->initRedis()->del($keys);
    }

    [$this->secondFactorProcess, $this->secondFactorPort] = secondFactorServer();
});

afterEach(function () {
    proc_terminate($this->secondFactorProcess);
    proc_close($this->secondFactorProcess);

    $users = (new User())->where('email', 'like', SECOND_FACTOR_EMAIL_PATTERN);
    (new MFADevice())->whereIn('userid', $users->pluck('id'))->delete();
    $users->delete();
});

describe('second factor of a login', function () {
    it('keeps the logins of two visitors apart', function () {
        [$alice, $bob] = [secondFactorUser(), secondFactorUser()];
        [$aliceSecret, $bobSecret] = [secondFactorTotp($alice), secondFactorTotp($bob)];
        [$aliceJar, $bobJar] = [[], []];

        expect(secondFactorPassword($aliceJar, $alice)['redirect'])->toBe('/auth/mfa')
            ->and(secondFactorPassword($bobJar, $bob)['redirect'])->toBe('/auth/mfa');

        $aliceResponse = secondFactorRequest($aliceJar, 'POST', '/auth/totp', ['code' => secondFactorCode($aliceSecret)]);
        $bobResponse = secondFactorRequest($bobJar, 'POST', '/auth/totp', ['code' => secondFactorCode($bobSecret)]);

        expect($aliceResponse['json']['msg'])->toBe('登录成功')
            ->and($bobResponse['json']['msg'])->toBe('登录成功')
            ->and(secondFactorIsLoggedIn($aliceJar, $alice))->toBeTrue()
            ->and(secondFactorIsLoggedIn($bobJar, $bob))->toBeTrue();
    });

    it('does not offer a pending login to anyone else', function (string $method, string $path) {
        $alice = secondFactorUser();
        $secret = secondFactorTotp($alice);
        [$aliceJar, $otherJar] = [[], []];
        secondFactorPassword($aliceJar, $alice);

        $response = secondFactorRequest(
            $otherJar,
            $method,
            $path,
            $method === 'POST' ? ['code' => secondFactorCode($secret)] : null
        );

        expect($response['location'] ?? $response['redirect'])->toBe('/auth/login')
            ->and($response['status'])->toBe($path === '/auth/mfa' ? 302 : 200)
            ->and(secondFactorIsLoggedIn($otherJar, $alice))->toBeFalse()
            ->and(secondFactorRequest($aliceJar, 'GET', '/auth/mfa')['status'])->toBe(200)
            ->and(secondFactorRequest($aliceJar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)])['json']['ret'])->toBe(1);
    })->with([
        ['GET', '/auth/mfa'],
        ['POST', '/auth/totp'],
        ['GET', '/auth/fido'],
        ['POST', '/auth/fido'],
    ]);

    it('is not disturbed by a login without a second factor', function () {
        [$alice, $bob] = [secondFactorUser(), secondFactorUser()];
        $secret = secondFactorTotp($alice);
        [$aliceJar, $bobJar] = [[], []];
        secondFactorPassword($aliceJar, $alice);
        secondFactorPassword($bobJar, $bob);

        expect(secondFactorIsLoggedIn($bobJar, $bob))->toBeTrue()
            ->and(secondFactorRequest($aliceJar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)])['json']['ret'])->toBe(1);
    });

    it('ends after five wrong codes', function () {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        $jar = [];
        secondFactorPassword($jar, $user);
        $pending = $jar;

        for ($i = 1; $i <= 4; $i++) {
            expect(secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)])['json'])
                ->toBe(['ret' => 0, 'msg' => '验证码错误']);
        }

        $fifth = secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)]);

        expect($fifth['json'])->toBe(['ret' => 0, 'msg' => '验证失败次数过多，请重新登录'])
            ->and($jar)->not->toHaveKey('mfa_login')
            ->and(secondFactorKeys())->toBe([]);

        $sixth = secondFactorRequest($pending, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)]);

        expect($sixth['json']['ret'])->toBe(0)
            ->and($sixth['redirect'])->toBe('/auth/login')
            ->and(secondFactorIsLoggedIn($pending, $user))->toBeFalse();
    });

    it('counts wrong codes and refused security keys together', function () {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        $key = new SoftwareSecurityKey();
        $jar = [];
        secondFactorPassword($jar, $user);

        for ($i = 1; $i <= 2; $i++) {
            secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)]);
            $response = secondFactorRequest($jar, 'POST', '/auth/fido', $key->sign(['rpId' => 'test.example.com', 'challenge' => 'AAAA'], SECOND_FACTOR_ORIGIN));
            expect($response['json']['ret'] ?? null)->toBe(0);
        }

        expect(secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)])['json']['msg'])
            ->toBe('验证失败次数过多，请重新登录');
    });

    it('does not live longer because of a wrong code', function () {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        $redis = (new Cache())->initRedis();
        $jar = [];
        expect(secondFactorPassword($jar, $user)['redirect'])->toBe('/auth/mfa');
        [$key] = secondFactorKeys();
        $redis->expire($key, 100);
        secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)]);

        expect($redis->ttl($key))->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
    });

    it('allows five attempts even when they arrive at once', function () {
        $token = bin2hex(random_bytes(32));
        PendingLogin::create($token, ['userid' => 1]);
        $attempts = array_map(static fn (): ?int => PendingLogin::takeAttempt($token), range(1, 7));

        expect($attempts)->toBe([4, 3, 2, 1, 0, null, null])
            ->and(PendingLogin::end($token))->toBeTrue()
            ->and(PendingLogin::end($token))->toBeFalse()
            ->and(PendingLogin::takeAttempt($token))->toBeNull()
            ->and(secondFactorKeys())->toBe([]);
    });

    it('starts over when it has expired', function (string $method, string $path) {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        $jar = [];
        secondFactorPassword($jar, $user);
        (new Cache())->initRedis()->del(secondFactorKeys());

        $response = secondFactorRequest($jar, $method, $path, $method === 'POST' ? ['code' => secondFactorCode($secret)] : null);

        expect($response['status'])->toBe($path === '/auth/mfa' ? 302 : 200)
            ->and($response['location'] ?? $response['redirect'])->toBe('/auth/login')
            ->and($jar)->not->toHaveKey('mfa_login')
            ->and(secondFactorKeys())->toBe([]);
    })->with([
        ['GET', '/auth/mfa'],
        ['POST', '/auth/totp'],
        ['GET', '/auth/fido'],
        ['POST', '/auth/fido'],
    ]);

    it('accepts a registered security key', function () {
        [$user, $key, $jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];
        expect(secondFactorRegisterKey($user, $key, '/user/fido')['json'])->toBe(['ret' => 1, 'msg' => '注册成功']);

        secondFactorPassword($jar, $user);
        $options = secondFactorRequest($jar, 'GET', '/auth/fido');

        expect($options['status'])->toBe(200)
            ->and($options['json']['allowCredentials'])->toHaveCount(1);

        $response = secondFactorRequest($jar, 'POST', '/auth/fido', $key->sign($options['json'], SECOND_FACTOR_ORIGIN));

        expect($response['json']['msg'])->toBe('登录成功')
            ->and(secondFactorIsLoggedIn($jar, $user))->toBeTrue();
    });

    it('accepts a security key after the UUID of the user has changed', function () {
        [$user, $key, $jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];
        secondFactorRegisterKey($user, $key, '/user/fido');
        $user->uuid = Uuid::uuid4()->toString();
        $user->save();

        secondFactorPassword($jar, $user);
        $options = secondFactorRequest($jar, 'GET', '/auth/fido')['json'];

        expect(secondFactorRequest($jar, 'POST', '/auth/fido', $key->sign($options, SECOND_FACTOR_ORIGIN))['json']['msg'])->toBe('登录成功');
    });

    it('treats a malformed cookie as none', function (string $value, string $name = 'mfa_login') {
        $jar = [$name => $value];

        expect(secondFactorRequest($jar, 'GET', '/auth/mfa')['location'])->toBe('/auth/login');

        $jar = [$name => $value];

        expect(secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => '000000'])['redirect'])->toBe('/auth/login');
    })->with([['*'], ['abc'], [str_repeat('g', 64)], [str_repeat('a', 64) . '%0A'], [str_repeat('a', 65)], ['a', 'mfa_login[a]']]);

    it('answers a malformed second factor', function (string $path, array $body) {
        $user = secondFactorUser();
        secondFactorTotp($user);
        $jar = [];
        secondFactorPassword($jar, $user);
        $response = secondFactorRequest($jar, 'POST', $path, $body);

        expect($response['status'])->toBe(200)
            ->and($response['json']['ret'])->toBe(0);
    })->with([['/auth/totp', []], ['/auth/totp', ['code' => ['1']]], ['/auth/fido', []], ['/auth/fido', ['id' => 'a']]]);

    it('cannot be used again once it is done', function () {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        $jar = [];
        $before = time();
        $issued = secondFactorPassword($jar, $user)['cookies']['mfa_login'] ?? '';
        $after = time();
        preg_match('/; expires=([^;]+)/i', $issued, $expires);
        $pending = $jar;
        secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)]);

        expect(strtotime($expires[1] ?? ''))->toBeBetween($before + 300, $after + 300)
            ->and(strtolower($issued))->toContain('httponly')->toContain('secure')->toContain('samesite=lax')
            ->and(secondFactorIsLoggedIn($jar, $user))->toBeTrue()
            ->and($jar)->not->toHaveKey('mfa_login')
            ->and(secondFactorRequest($pending, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)])['redirect'])->toBe('/auth/login')
            ->and(secondFactorIsLoggedIn($pending, $user))->toBeFalse();
    });
});

describe('second factor turned off by an administrator', function () {
    $types = static fn (User $user): array => (new MFADevice())->where('userid', $user->id)->orderBy('type')->pluck('type')->all();

    beforeEach(function () {
        [$this->alice, $this->bob] = [secondFactorUser(), secondFactorUser()];

        foreach ([$this->alice, $this->bob] as $user) {
            secondFactorTotp($user);
            secondFactorDevice($user, 'fido', []);
            secondFactorDevice($user, 'passkey', []);
        }
    });

    it('is off for that user only and leaves the passkey', function () use ($types) {
        $admin = secondFactorUser();
        $admin->is_admin = 1;
        $admin->save();
        [$adminJar, $before, $after] = [[], [], []];
        secondFactorPassword($adminJar, $admin);

        expect(secondFactorPassword($before, $this->alice)['redirect'])->toBe('/auth/mfa')
            ->and(secondFactorRequest($adminJar, 'DELETE', '/admin/user/' . $this->alice->id . '/mfa')['json'])
            ->toBe(['ret' => 1, 'msg' => '已关闭两步验证'])
            ->and($types($this->alice))->toBe(['passkey'])
            ->and($types($this->bob))->toBe(['fido', 'passkey', 'totp'])
            ->and(secondFactorPassword($after, $this->alice)['redirect'])->toBe('/user')
            ->and(secondFactorIsLoggedIn($after, $this->alice))->toBeTrue();
    });

    it('is off for the address given to xcat', function () use ($types) {
        ob_start();
        (new Tool(['xcat', 'Tool', 'disableMfa', ' ' . strtoupper($this->alice->email)]))->boot();
        ob_end_clean();

        expect($types($this->alice))->toBe(['passkey'])
            ->and($types($this->bob))->toBe(['fido', 'passkey', 'totp']);
    });

    it('stays on when somebody else asks', function () use ($types) {
        [$user, $jar] = [secondFactorUser(), []];
        secondFactorPassword($jar, $user);
        secondFactorRequest($jar, 'DELETE', '/admin/user/' . $this->alice->id . '/mfa');

        expect($types($this->alice))->toBe(['fido', 'passkey', 'totp']);
    });
});

describe('failed logins', function () {
    $wrong = static fn (User $user): array => ['email' => $user->email, 'password' => 'wrong', 'remember_me' => 'false'];

    it('close the account to the address after ten of them', function () use ($wrong) {
        [$user, $other, $jar] = [secondFactorUser(), secondFactorUser(), []];

        for ($i = 1; $i <= 10; $i++) {
            expect(secondFactorRequest($jar, 'POST', '/auth/login', $wrong($user))['json']['msg'])->toBe('邮箱或者密码错误');
        }

        $eleventh = secondFactorPassword($jar, $user);

        expect($eleventh['redirect'])->toBeNull()
            ->and($eleventh['json']['ret'])->toBe(0)
            ->and(secondFactorPassword($jar, $other)['redirect'])->toBe('/user');
    });

    it('do not tell whether the address has an account', function () use ($wrong) {
        [$user, $jar] = [secondFactorUser(), []];
        $nobody = clone $user;
        $nobody->email = 'secondfactor' . bin2hex(random_bytes(6)) . '@example.invalid';
        $answers = static fn (User $who): array => array_map(
            static fn (): string => secondFactorRequest($jar, 'POST', '/auth/login', $wrong($who))['json']['msg'],
            range(1, 11)
        );

        expect($answers($nobody))->toBe($answers($user));
    });

    it('count wrong codes too', function () {
        [$user, $jar] = [secondFactorUser(), []];
        $secret = secondFactorTotp($user);

        for ($i = 1; $i <= 2; $i++) {
            secondFactorPassword($jar, $user);

            for ($j = 1; $j <= 4; $j++) {
                secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorWrongCode($secret)]);
            }
        }

        $response = secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)]);

        expect($response['json']['ret'])->toBe(0)
            ->and(secondFactorIsLoggedIn($jar, $user))->toBeFalse();
    });

    it('are forgotten after a login', function () use ($wrong) {
        [$user, $plain] = [secondFactorUser(), secondFactorUser()];
        $secret = secondFactorTotp($user);

        for ($i = 1; $i <= 12; $i++) {
            $jar = [];
            secondFactorRequest($jar, 'POST', '/auth/login', $wrong($plain));
            expect(secondFactorPassword($jar, $plain)['redirect'])->toBe('/user');
        }

        for ($i = 1; $i <= 6; $i++) {
            $jar = [];
            secondFactorPassword($jar, $user);
            expect(secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)])['json']['ret'])->toBe(1);
        }
    });
});

describe('passkey login', function () {
    it('keeps the challenges of two visitors apart and uses each once', function () {
        [$alice, $bob] = [secondFactorUser(), secondFactorUser()];
        [$aliceKey, $bobKey] = [new SoftwareSecurityKey(), new SoftwareSecurityKey()];

        foreach ([[$alice, $aliceKey], [$bob, $bobKey]] as [$user, $key]) {
            $options = WebAuthn::registerRequest($user);
            expect(WebAuthn::registerHandle($user, $key->register($options, SECOND_FACTOR_ORIGIN, 'passkey'))['ret'])->toBe(1);
        }

        [$aliceJar, $bobJar] = [[], []];
        $aliceOptions = secondFactorRequest($aliceJar, 'GET', '/auth/webauthn')['json'];
        $bobOptions = secondFactorRequest($bobJar, 'GET', '/auth/webauthn')['json'];
        $before = $aliceJar;
        $answer = $aliceKey->sign($aliceOptions, SECOND_FACTOR_ORIGIN);

        expect(secondFactorRequest($aliceJar, 'POST', '/auth/webauthn', $answer)['json']['ret'])->toBe(1)
            ->and(secondFactorRequest($bobJar, 'POST', '/auth/webauthn', $bobKey->sign($bobOptions, SECOND_FACTOR_ORIGIN))['json']['ret'])->toBe(1)
            ->and(secondFactorIsLoggedIn($aliceJar, $alice))->toBeTrue()
            ->and(secondFactorIsLoggedIn($bobJar, $bob))->toBeTrue()
            ->and(secondFactorRequest($before, 'POST', '/auth/webauthn', $answer)['json'])->toBe(['ret' => 0, 'msg' => '验证请求已过期，请重试', 'expired' => true]);
    });

    it('works after the UUID of the user has changed', function () {
        [$user, $key, $jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];
        secondFactorRegisterKey($user, $key, '/user/webauthn');
        $user->uuid = Uuid::uuid4()->toString();
        $user->save();
        $options = secondFactorRequest($jar, 'GET', '/auth/webauthn')['json'];

        expect(secondFactorRequest($jar, 'POST', '/auth/webauthn', $key->sign($options, SECOND_FACTOR_ORIGIN))['json']['msg'])->toBe('登录成功');
    });

    it('explains a missing challenge', function (array $jar) {
        $response = secondFactorRequest($jar, 'POST', '/auth/webauthn', (new SoftwareSecurityKey())->sign(['rpId' => 'test.example.com', 'challenge' => 'AAAA'], SECOND_FACTOR_ORIGIN));

        expect($response['status'])->toBe(200)
            ->and($response['json'])->toBe(['ret' => 0, 'msg' => '验证请求已过期，请重试', 'expired' => true]);
    })->with([[[]], [['webauthn_login' => '*']]]);
});

dataset('pages asked for', [
    'nothing' => [[], '/user'],
    'a page of the user' => [['redir' => '/user/edit'], '/user/edit'],
    'a page of the admin' => [['redir' => '/admin/ticket/5/view'], '/admin/ticket/5/view'],
]);

describe('page opened after signing in', function () {
    it('is the user centre unless another page was asked for', function (array $jar, string $page) {
        $user = secondFactorUser();

        expect(secondFactorPassword($jar, $user)['redirect'])->toBe($page);
    })->with([
        'nothing asked for' => [[], '/user'],
        'empty cookie' => [['redir' => ''], '/user'],
        'an order page' => [['redir' => '/user/order/create?product_id=1'], '/user/order/create?product_id=1'],
    ]);

    it('is the same after a second factor', function (array $jar, string $page) {
        $user = secondFactorUser();
        $secret = secondFactorTotp($user);
        secondFactorPassword($jar, $user);
        $response = secondFactorRequest($jar, 'POST', '/auth/totp', ['code' => secondFactorCode($secret)]);

        expect($response['json']['redir'])->toBe($page)
            ->and($response['redirect'])->toBe($page);
    })->with('pages asked for');

    it('is the same after a passkey', function (array $jar, string $page) {
        [$user, $key] = [secondFactorUser(), new SoftwareSecurityKey()];
        secondFactorRegisterKey($user, $key, '/user/webauthn');
        $options = secondFactorRequest($jar, 'GET', '/auth/webauthn')['json'];

        expect(secondFactorRequest($jar, 'POST', '/auth/webauthn', $key->sign($options, SECOND_FACTOR_ORIGIN))['json']['redir'])->toBe($page);
    })->with('pages asked for');
});

describe('second factor page', function () {
    it('has each dialog once', function () {
        [$user, $jar] = [secondFactorUser(), []];
        secondFactorTotp($user);
        secondFactorPassword($jar, $user);
        $page = secondFactorRequest($jar, 'GET', '/auth/mfa')['body'];

        expect(substr_count($page, 'id="success-dialog"'))->toBe(1)
            ->and(substr_count($page, 'id="fail-dialog"'))->toBe(1);
    });
});

describe('registering a second factor', function () {
    it('registers a passkey that can log in', function () {
        [$user, $key, $jar] = [secondFactorUser(), new SoftwareSecurityKey(), []];

        expect(secondFactorRegisterKey($user, $key, '/user/webauthn')['json'])->toBe(['ret' => 1, 'msg' => '注册成功']);

        $options = secondFactorRequest($jar, 'GET', '/auth/webauthn')['json'];

        expect(secondFactorRequest($jar, 'POST', '/auth/webauthn', $key->sign($options, SECOND_FACTOR_ORIGIN))['json']['msg'])->toBe('登录成功')
            ->and(secondFactorIsLoggedIn($jar, $user))->toBeTrue();
    });

    it('keeps the secrets of two users apart', function () {
        [$alice, $bob] = [secondFactorUser(), secondFactorUser()];
        [$aliceJar, $bobJar] = [[], []];
        secondFactorPassword($aliceJar, $alice);
        secondFactorPassword($bobJar, $bob);
        $aliceSecret = secondFactorRequest($aliceJar, 'GET', '/user/totp')['json']['token'];
        $bobSecret = secondFactorRequest($bobJar, 'GET', '/user/totp')['json']['token'];

        expect(secondFactorRequest($aliceJar, 'POST', '/user/totp', ['code' => secondFactorCode($aliceSecret)])['json']['ret'])->toBe(1)
            ->and(secondFactorRequest($bobJar, 'POST', '/user/totp', ['code' => secondFactorCode($bobSecret)])['json']['ret'])->toBe(1);
    });

    it('takes a code that is no text for a wrong one', function () {
        [$user, $jar] = [secondFactorUser(), []];
        secondFactorPassword($jar, $user);
        secondFactorRequest($jar, 'GET', '/user/totp');

        expect(secondFactorRequest($jar, 'POST', '/user/totp', ['code' => ['1']])['json'])
            ->toBe(['ret' => 0, 'msg' => '验证码错误']);
    });

    it('explains a request that has expired', function (string $path) {
        $user = secondFactorUser();
        $jar = [];
        secondFactorPassword($jar, $user);
        $options = ['rp' => ['id' => 'test.example.com'], 'challenge' => 'AAAA'];

        $response = secondFactorRequest($jar, 'POST', $path, (new SoftwareSecurityKey())->register($options, SECOND_FACTOR_ORIGIN, 'late'));

        expect($response['status'])->toBe(200)
            ->and($response['json'])->toBe(['ret' => 0, 'msg' => '注册请求已过期，请重试', 'expired' => true]);
    })->with(['/user/totp', '/user/fido', '/user/webauthn']);
});

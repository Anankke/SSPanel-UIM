<?php

declare(strict_types=1);

use App\Services\DB;
use App\Utils\LegacyPassword;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previous = [$_ENV, $_SERVER, $GLOBALS['user'] ?? null];
    $_ENV['salt'] = 'salt';
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'] + $_SERVER;
    $GLOBALS['user'] = null;
    $this->account = paymentUser('0');
    $this->account->pass = hash('sha256', 'correct horse' . 'salt');
    $this->account->save();
    $this->login = fn (string $password): ?array => json_decode(
        (string) $this->post('/auth/login', ['email' => $this->account->email, 'password' => $password])->getBody(),
        true
    );
    // Signing in sets cookies, for which it is too late once the test run has printed something.
    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'headers already sent'));
});

afterEach(function () {
    restore_error_handler();
    [$_ENV, $_SERVER, $GLOBALS['user']] = $this->previous;
    DB::connection()->rollBack();
});

it('stores the password of an earlier release the present way when its user signs in', function () {
    ($this->login)('correct horse');
    $stored = $this->account->fresh()->pass;

    expect(password_verify('correct horse', $stored))->toBeTrue();

    ($this->login)('correct horse');

    expect($this->account->fresh()->pass)->toBe($stored);
});

it('does so with one that came from V2Board', function () {
    $this->account->pass = LegacyPassword::imported('md5', md5('correct horse' . 'pepper'), 'pepper');
    $this->account->save();
    ($this->login)('correct horse');

    expect(password_verify('correct horse', $this->account->fresh()->pass))->toBeTrue();
});

it('leaves it alone when the password is wrong', function () {
    $stored = $this->account->pass;

    expect(($this->login)('wrong horse')['ret'])->toBe(0)
        ->and($this->account->fresh()->pass)->toBe($stored);
});

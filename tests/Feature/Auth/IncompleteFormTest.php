<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;
use App\Services\MFA\WebAuthn;
use Tests\Fixtures\SoftwareSecurityKey;

function incompleteForms(array $form, string ...$path): array
{
    $field = array_pop($path);
    $forms = [];

    foreach ([[], [$field => null], [$field => ['a']]] as $value) {
        $changed = $form;
        $part = &$changed;

        foreach ($path as $name) {
            $part = &$part[$name];
        }

        unset($part[$field]);
        $part += $value;
        unset($part);
        $forms[] = $changed;
    }

    return $forms;
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $GLOBALS['user'] = null;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    DB::connection()->rollBack();
});

it('refuses an incomplete form as any other', function (string $path, array $form) {
    $forms = array_merge(...array_map(static fn (string $field): array => incompleteForms($form, $field), array_keys($form)));
    $forms[] = array_diff_key($form, ['email' => '', 'password' => '', 'confirm_password' => '']);
    $forms[] = array_fill_keys(array_keys($form), null);
    $forms[] = ['password' => ['a'], 'confirm_password' => ['a']] + $form;
    $answers = array_map(function (array $form) use ($path): array {
        $response = $this->post($path, $form);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)['ret'] ?? null];
    }, $forms);

    expect(array_unique($answers, SORT_REGULAR))->toBe([[200, 0]]);
})->with([
    ['/auth/login', ['email' => 'nobody@example.com', 'password' => 'correct horse battery']],
    ['/auth/register', [
        'tos' => 'true',
        'name' => 'nobody',
        'email' => 'not an address',
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
        'invite_code' => '',
        'emailcode' => '',
    ]],
    ['/auth/send', ['email' => 'nobody@example.com']],
    ['/password/token', [
        'token' => 'no such token',
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
    ]],
]);

it('asks for the address when the form to reset a password has none', function () {
    foreach (incompleteForms(['email' => ''], 'email') as $form) {
        $response = $this->post('/password/reset', $form);

        expect($response->getStatusCode())->toBe(200)
            ->and(json_decode((string) $response->getBody(), true))->toBe(['ret' => 0, 'msg' => '未填写邮箱']);
    }
});

it('refuses an incomplete answer of a security key', function (string $type, Closure $ask, Closure $assert) {
    $user = paymentUser('0');
    $key = new SoftwareSecurityKey();
    $origin = 'https://test.example.com';
    WebAuthn::registerHandle($user, $type, $key->register(WebAuthn::registerRequest($user, $type), $origin, 'key'));
    $answer = static fn (): array => $key->sign($ask($user), $origin);
    $required = [
        ['id'], ['rawId'], ['type'], ['response'], ['response', 'clientDataJSON'], ['response', 'authenticatorData'], ['response', 'signature'],
    ];

    expect($assert($user, $answer())['ret'])->toBe(1);

    foreach ($required as $field) {
        for ($i = 0; $i < 3; $i++) {
            expect($assert($user, incompleteForms($answer(), ...$field)[$i]))->toMatchArray(['ret' => 0])->not->toHaveKey('expired');
        }
    }

    foreach ([['response', 'userHandle'], ['response', 'attestationObject']] as $field) {
        expect($assert($user, incompleteForms($answer(), ...$field)[2]))->toHaveKey('ret')->not->toHaveKey('expired');
    }
})->with([
    'second factor' => [
        'fido',
        static fn (User $user): array => WebAuthn::assertRequest($user, 'incomplete'),
        static fn (User $user, array $answer): array => WebAuthn::assertHandle($user, 'incomplete', $answer),
    ],
    'passkey' => [
        'passkey',
        static fn (): array => WebAuthn::loginRequest('incomplete'),
        static fn (User $user, array $answer): array => WebAuthn::loginHandle('incomplete', $answer),
    ],
]);

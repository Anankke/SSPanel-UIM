<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;
use App\Services\MFA\FIDO;
use App\Services\MFA\WebAuthn;
use Tests\Fixtures\SoftwareSecurityKey;

/**
 * The form without the field, with null and with a list in its place
 */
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

it('refuses an incomplete answer of a security key', function (Closure $assert) {
    $answer = (new SoftwareSecurityKey())->sign(['rpId' => 'test.example.com', 'challenge' => 'AAAA'], 'https://test.example.com');
    $fields = [
        ['id'], ['rawId'], ['type'], ['response'], ['response', 'clientDataJSON'], ['response', 'authenticatorData'],
        ['response', 'signature'], ['response', 'userHandle'], ['response', 'attestationObject'],
    ];

    foreach ($fields as $field) {
        foreach (incompleteForms($answer, ...$field) as $form) {
            expect($assert($form)['ret'])->toBe(0);
        }
    }
})->with([
    'second factor' => static fn (array $answer): array => FIDO::assertHandle(new User(), 'no such token', $answer),
    'passkey' => static function (array $answer): array {
        $token = bin2hex(random_bytes(32));
        WebAuthn::assertRequest($token);

        return WebAuthn::assertHandle($token, $answer);
    },
]);

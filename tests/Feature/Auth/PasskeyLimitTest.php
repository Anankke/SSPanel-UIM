<?php

declare(strict_types=1);

use App\Services\Account\AccountRefused;
use App\Services\Account\Login;
use App\Services\Cache;

it('starts thirty passkey logins a minute for one network', function () {
    $server = $_SERVER;
    $network = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::';
    shippedSettings(['enable_rate_limit' => '1']);
    $previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new App\Models\User();
    $GLOBALS['user']->isLogin = false;
    $redis = (new Cache())->initRedis();
    $before = $redis->keys('webauthn_challenge:login:*');

    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'headers already sent'));

    try {
        $answers = array_map(
            function (int $host) use ($network): array {
                $_SERVER['REMOTE_ADDR'] = $network . $host;

                return json_decode((string) $this->get('/auth/webauthn')->getBody(), true);
            },
            range(1, 31)
        );
    } finally {
        restore_error_handler();
        $_SERVER = $server;
        $GLOBALS['user'] = $previousUser;
    }

    expect($redis->keys('webauthn_challenge:login:*'))->toHaveCount(count($before) + 30)
        ->and($answers[29])->toHaveKey('challenge')
        ->and($answers[30])->toBe(['ret' => 0, 'msg' => '请求过于频繁，请稍后再试']);
});

it('counts the logins from one network together', function () {
    $server = $_SERVER;
    shippedSettings(['enable_rate_limit' => '1']);
    $network = '2001:db8:' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2)) . '::';
    $user = paymentUser('0');
    $try = static function (int $host) use ($network, $user): bool {
        $_SERVER['REMOTE_ADDR'] = $network . $host;

        try {
            Login::takeAttempt($user->id);
        } catch (AccountRefused) {
            return false;
        }

        return true;
    };

    try {
        expect(array_map($try, range(1, 11)))->toBe([...array_fill(0, 10, true), false]);

        Login::succeeded($user);

        expect($try(12))->toBeTrue();
    } finally {
        $_SERVER = $server;
        $user->delete();
    }
});

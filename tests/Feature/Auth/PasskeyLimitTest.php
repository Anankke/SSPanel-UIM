<?php

declare(strict_types=1);

use App\Services\Cache;

it('starts thirty passkey logins a minute for one address', function () {
    $server = $_SERVER;
    $_SERVER['REMOTE_ADDR'] = '2001:db8::' . bin2hex(random_bytes(2));
    shippedSettings(['enable_rate_limit' => '1']);
    $previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new App\Models\User();
    $GLOBALS['user']->isLogin = false;
    $redis = (new Cache())->initRedis();
    $before = $redis->keys('webauthn_assertion_*');

    // Cookies are set, for which it is too late once the test run has printed something.
    set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'headers already sent'));

    try {
        $answers = array_map(
            fn (): array => json_decode((string) $this->get('/auth/webauthn')->getBody(), true),
            range(1, 31)
        );
    } finally {
        restore_error_handler();
        $_SERVER = $server;
        $GLOBALS['user'] = $previousUser;
    }

    expect($redis->keys('webauthn_assertion_*'))->toHaveCount(count($before) + 30)
        ->and($answers[29])->toHaveKey('challenge')
        ->and($answers[30])->toBe(['ret' => 0, 'msg' => '请求过于频繁，请稍后再试']);
});

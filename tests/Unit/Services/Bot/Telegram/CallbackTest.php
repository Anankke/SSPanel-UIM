<?php

declare(strict_types=1);

const TELEGRAM_CALLBACK_GROUP = -1001234567890;

// A separate process, because ImControllerTest replaces Telegram\Bot\Api with a spy in this one.
function telegramCallback(int $chat, string $data, int $bound = 42, array $settings = [], array $env = []): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../../../../Fixtures/telegram-callback.php', (string) $chat, $data, (string) $bound, json_encode((object) $settings), json_encode((object) $env)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    proc_close($process);

    return json_decode($output, true) + ['errors' => $errors];
}

it('changes the UUID together with the connection password', function () {
    $result = telegramCallback(42, 'user.edit.update_passwd');

    expect($result['error'])->toBeNull()
        ->and($result['after']['passwd'])->not->toBe($result['before']['passwd'])
        ->and(strlen($result['after']['passwd']))->toBe(16)
        ->and($result['after']['uuid'])->not->toBe($result['before']['uuid']);
});

it('only answers the button when it refuses', function (int $chat, string $data, int $bound) {
    $result = telegramCallback($chat, $data, $bound);

    expect($result['error'])->toBeNull()
        ->and($result['errors'])->toBe('')
        ->and($result['sent'])->toBe(['answerCallbackQuery'])
        ->and($result['after'])->toBe($result['before']);
})->with([
    'nobody bound, group' => [TELEGRAM_CALLBACK_GROUP, 'user.checkin.42', 7],
    'nobody bound, private chat' => [42, 'user.edit', 7],
    'check-in button of someone else' => [TELEGRAM_CALLBACK_GROUP, 'user.checkin.7', 42],
    'check-in button without its owner' => [TELEGRAM_CALLBACK_GROUP, 'user.checkin', 42],
    'account data in a group' => [TELEGRAM_CALLBACK_GROUP, 'user.edit', 42],
    'connection password in a group' => [TELEGRAM_CALLBACK_GROUP, 'user.edit.update_passwd', 42],
]);

it('shows the menu for a button without a target', function () {
    $result = telegramCallback(42, 'user.');

    expect($result['error'])->toBeNull()
        ->and($result['errors'])->toBe('')
        ->and($result['sent'])->toBe(['editMessageText']);
});

it('changes the encryption method', function (string $method, bool $accepted) {
    $result = telegramCallback(42, 'user.edit.encrypt|' . $method);

    expect($result['error'])->toBeNull()
        ->and($result['before']['method'])->not->toBe($method)
        ->and($result['after']['method'])->toBe($accepted ? $method : $result['before']['method'])
        ->and($result['bodies'][0])->toContain($accepted ? $method : '发生错误');
})->with([
    'a method of the panel' => ['aes-256-gcm', true],
    'another method' => ['none', false],
]);

it('offers the subscriptions that are on', function (array $settings, array $formats) {
    $result = telegramCallback(42, 'user.subscribe', settings: $settings);
    parse_str($result['raw'][0], $sent);
    $rows = json_decode($sent['reply_markup'], true)['inline_keyboard'];

    expect($result['error'])->toBeNull()
        ->and(array_is_list($rows) && array_filter($rows, array_is_list(...)) === $rows)->toBeTrue()
        ->and(array_column(array_merge(...$rows), 'callback_data'))
        ->toBe([...array_map(static fn (string $format): string => 'user.subscribe|' . $format, $formats), 'user.index']);
})->with([
    'all' => [
        ['enable_ss_sub' => 1, 'enable_v2_sub' => 1, 'enable_trojan_sub' => 1],
        ['clash', 'singbox', 'sip008', 'ss', 'sip002', 'v2', 'trojan'],
    ],
    'no Shadowsocks' => [['enable_ss_sub' => 0, 'enable_v2_sub' => 1, 'enable_trojan_sub' => 1], ['clash', 'singbox', 'v2', 'trojan']],
    'only Trojan' => [['enable_ss_sub' => 0, 'enable_v2_sub' => 0, 'enable_trojan_sub' => 1], ['clash', 'singbox', 'trojan']],
    'only V2Ray' => [['enable_ss_sub' => 0, 'enable_v2_sub' => 1, 'enable_trojan_sub' => 0], ['clash', 'singbox', 'v2']],
]);

it('sends an invite link that works to a user who had none', function () {
    $result = telegramCallback(42, 'user.invite.get');

    expect($result['error'])->toBeNull()
        ->and($result['errors'])->toBe('')
        ->and($result['invite'])->toHaveCount(1)
        ->and($result['bodies'][0])->toContain('/auth/register?code=' . $result['invite'][0] . '"');
});

it('starts the invite link with an address of its own if there is one', function () {
    $result = telegramCallback(42, 'user.invite.get', env: ['inviteUrl' => 'https://go.example/?from=a&code=']);
    $link = 'https://go.example/?from=a&amp;code=' . $result['invite'][0];

    expect($result['error'])->toBeNull()
        ->and($result['errors'])->toBe('')
        ->and($result['bodies'][0])->toContain('<a href="' . $link . '">' . $link . '</a>');
});

it('says where an IP is only with a MaxMind key', function (string $log) {
    $text = static function (string $key) use ($log): string {
        $result = telegramCallback(42, 'user.center.' . $log, settings: ['subscribe_log' => 1, 'maxmind_license_key' => $key]);

        expect($result['error'])->toBeNull()
            ->and($result['errors'])->toBe('');

        return implode($result['bodies']);
    };

    expect($text(''))->toContain('192.0.2.1')->not->toContain('地理位置')->not->toContain('GeoIP2')
        ->and($text('key'))->toContain('192.0.2.1')->toContain('地理位置')->toContain('MaxMind GeoIP2');
})->with(['login_log', 'usage_log', 'subscribe_log']);

it('says why instead of sending a link to a user whose class is too low to invite', function () {
    $result = telegramCallback(42, 'user.invite.get', settings: ['invite_min_class' => 1]);

    expect($result['error'])->toBeNull()
        ->and($result['invite'])->toBe([])
        ->and($result['bodies'][0])->toContain('等级达到 1 级才能邀请');
});

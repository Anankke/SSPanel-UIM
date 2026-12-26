<?php

declare(strict_types=1);

// A separate process, because ImControllerTest replaces Telegram\Bot\Api with a spy in this one.
function telegramStart(string $chat, array $messages, array $settings = []): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../../../../Fixtures/telegram-start.php', $chat, json_encode($messages), json_encode((object) $settings)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    proc_close($process);

    expect($errors)->toBe('');

    return json_decode($output, true);
}

const TELEGRAM_START_INVALID = '绑定码无效或已过期，请回到网站刷新账户页，再点一次绑定按钮。';

it('binds the sender to the user of the code', function (int $sender) {
    $result = telegramStart('private', [[$sender, '/start {code}']]);

    expect($result['after'])->toBe([[4, (string) $sender], ...array_slice($result['before'], 1)])
        ->and($result['sent'])->toHaveCount(1)
        ->and($result['sent'][0]['text'])->toBe('绑定成功，网站账号：' . $result['email'])
        ->and($result['sent'][0])->not->toHaveKey('parse_mode')
        ->and($result['left'])->toBeFalse();
})->with(['a new account' => 42, 'an ID someone has in Discord' => 8]);

it('takes a code once', function () {
    $result = telegramStart('private', [[42, '/start {code}'], [43, '/start {code}']]);

    expect($result['after'])->toBe([[4, '42'], ...array_slice($result['before'], 1)])
        ->and($result['sent'][1]['text'])->toBe(TELEGRAM_START_INVALID);
});

it('changes nothing for a code that is no good', function (string $text) {
    $result = telegramStart('private', [[42, $text]]);

    expect($result['after'])->toBe($result['before'])
        ->and($result['sent'])->toHaveCount(1)
        ->and($result['sent'][0]['text'])->toBe(TELEGRAM_START_INVALID)
        ->and($result['left'])->toBeTrue();
})->with([
    'expired' => '/start {expired}',
    'of a deleted user' => '/start {nobody}',
    'made up' => '/start 0123456789abcdef0123456789abcdef',
    'with more behind it' => '/start {code}0',
    'not a code' => '/start 你好_*',
]);

it('refuses a sender who has an account already', function () {
    $result = telegramStart('private', [[7, '/start {code}']]);

    expect($result['after'])->toBe($result['before'])
        ->and($result['sent'])->toHaveCount(1)
        ->and($result['sent'][0]['text'])->toContain('/unbind');
});

it('ignores a code in a group', function (int $quiet, array $answers) {
    $result = telegramStart('supergroup', [[42, '/start@panel_bot {code}']], ['telegram_group_quiet' => $quiet]);

    expect($result['after'])->toBe($result['before'])
        ->and(array_column($result['sent'], 'text'))->toBe($answers)
        ->and($result['left'])->toBeTrue();
})->with([[0, ['?']], [1, []]]);

it('points to the help without a code', function () {
    $result = telegramStart('private', [[42, '/start']]);

    expect($result['after'])->toBe($result['before'])
        ->and(array_column($result['sent'], 'text'))->toBe(['发送 /help 获取帮助']);
});

<?php

declare(strict_types=1);

const TELEGRAM_CALLBACK_GROUP = -1001234567890;

// A separate process, because ImControllerTest replaces Telegram\Bot\Api with a spy in this one.
function telegramCallback(int $chat, string $data, int $bound = 42): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../../../../Fixtures/telegram-callback.php', (string) $chat, $data, (string) $bound],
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

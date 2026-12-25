<?php

declare(strict_types=1);

// A separate process, because ImControllerTest replaces Telegram\Bot\Api with a spy in this one.
function telegramGroupJoin(string $allowed): string
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../../../Fixtures/telegram-group-join.php', $allowed],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    return $output;
}

it('keeps the bot in a group on the allowed list', function (string $allowed) {
    expect(telegramGroupJoin($allowed))->toBe('sendMessage');
})->with([
    'integer IDs' => '[-1009876543210,-1001234567890]',
    'string IDs' => '["-1009876543210","-1001234567890"]',
    'a single ID saved without brackets' => '-1001234567890',
]);

it('takes the bot out of a group that is not on the allowed list', function (string $allowed) {
    expect(telegramGroupJoin($allowed))->toBe('leaveChat');
})->with([
    'empty list' => '[]',
    'other integer ID' => '[-1009876543210]',
    'other string ID' => '["-1009876543210"]',
    'other single ID saved without brackets' => '-1009876543210',
]);

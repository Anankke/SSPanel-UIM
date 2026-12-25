<?php

declare(strict_types=1);

// A separate process, because ImControllerTest replaces Telegram\Bot\Api with a spy in this one.
function telegramUnreachable(string $action): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../../../Fixtures/telegram-unreachable.php', $action],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['https_proxy' => 'http://127.0.0.1:9'] + getenv()
    );
    $output = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
    proc_close($process);

    return $output;
}

it('logs a failed notice', function (string $action) {
    [$page, $log] = telegramUnreachable($action);

    expect($page)->toBe('')
        ->and($log)->toContain('cURL error')
        ->and($log)->not->toContain('bot-secret');
})->with(['login', 'subscribe']);

it('tries to remove the user from the group when the account is unbound', function () {
    [$result, $log] = telegramUnreachable('unbind');

    expect($result)->toBe('[true,""]')
        ->and($log)->toContain('banChatMember')
        ->and($log)->not->toContain('bot-secret');
});

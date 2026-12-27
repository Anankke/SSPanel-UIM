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

function telegramGroupId(string $action, bool $admin, bool $reachable, array $settings): array
{
    $process = proc_open(
        [
            PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/../../../../Fixtures/telegram-group-id.php',
            $action, (string) (int) $admin, (string) (int) $reachable, json_encode($settings),
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    proc_close($process);

    expect($errors)->toBe('');

    return json_decode($output, true);
}

it('tells an admin the ID of a group in private', function (string $action, array $settings, array $then) {
    $result = telegramGroupId($action, true, true, $settings);

    expect($result['did'][0][0])->toBe('sendMessage')
        ->and($result['did'][0][1])->toBe('42')
        ->and($result['did'][0][2])->toStartWith('群组「Panel <b>」的 ID 是 -1001234567890，')
        ->and(array_map(static fn (array $call): array => array_slice($call, 0, 2), array_slice($result['did'], 1)))->toBe($then)
        ->and($result['offer'])->toBe(['id' => -1001234567890, 'title' => 'Panel <b>']);
})->with([
    'ping in a quiet group' => ['ping', ['telegram_group_quiet' => 1], []],
    'ping' => ['ping', ['telegram_group_quiet' => 0], [['sendMessage', '-1001234567890']]],
    'added to an allowed group' => ['join', ['allow_to_join_new_groups' => 1], [['sendMessage', '-1001234567890']]],
    'added to another group' => ['join', ['allow_to_join_new_groups' => 0], [['leaveChat', '-1001234567890']]],
]);

it('answers in the group when it cannot write to the admin', function () {
    expect(telegramGroupId('ping', true, false, ['telegram_group_quiet' => 1])['did'][0][1])->toBe('-1001234567890');
});

it('tells the ID of a group to nobody else', function (string $action, array $did) {
    $result = telegramGroupId($action, false, true, ['telegram_group_quiet' => 1, 'allow_to_join_new_groups' => 0]);

    expect(array_column($result['did'], 0))->toBe($did)
        ->and($result['offer'])->toBeNull();
})->with([['ping', []], ['join', ['leaveChat']]]);

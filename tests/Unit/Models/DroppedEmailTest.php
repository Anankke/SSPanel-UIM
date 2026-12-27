<?php

declare(strict_types=1);

use App\Models\DroppedEmail;

it('takes the address of the mail out of the reason', function (string $reason, string $kept) {
    expect(DroppedEmail::reasonWithout('Some.One@example.com', $reason))->toBe($kept);
})->with([
    ['550 <some.one@example.com>: no such user', '550 <***>: no such user'],
    ['alias other+tag@EXAMPLE.com is full', 'alias *** is full'],
    ['forwarded to some.one@example.net', 'forwarded to ***'],
    ['https://dm.aliyuncs.com/?ToAddress=Some.One%40example.com&Subject=x', 'https://dm.aliyuncs.com/?ToAddress=***&Subject=x'],
    ['sender panel@example.org is not verified', 'sender panel@example.org is not verified'],
    [str_repeat('原因', 200), str_repeat('原因', 127) . '原'],
]);

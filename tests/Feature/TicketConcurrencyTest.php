<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    importTestSettings();
    Config::set('mail_ticket', 0);
    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');
});

afterEach(function () {
    foreach ([EmailQueue::class, Ticket::class] as $model) {
        (new $model())->where('id', '>', 0)->delete();
    }

    (new User())->where('email', 'like', 'payment-%')->delete();
    Config::query()->delete();
});

it('keeps every reply when many arrive at the same moment', function () {
    $user = paymentUser('0');
    $ticket = (new Ticket())->create([
        'title' => 'title',
        'content' => '[{"comment_id":0,"commenter_type":"user","commenter_name":"u","comment":"first","datetime":0}]',
        'userid' => $user->id,
        'status' => 'open_wait_admin',
    ]);
    $moves = array_map(static fn (int $i): array => [
        ['user-reply', 'admin-reply', 'llm-reply'][$i % 3],
        $user->id,
        $ticket->id,
        'reply ' . $i,
    ], range(1, RACERS));

    expect(race($moves))->toBe(RACERS);

    $ticket->refresh();
    $comments = json_decode($ticket->content, true);
    $typed = array_column(array_filter($moves, static fn (array $move): bool => $move[0] !== 'llm-reply'), 3);

    expect(array_column($comments, 'comment_id'))->toBe(range(0, RACERS))
        ->and(array_diff(['first', ...$typed], array_column($comments, 'comment')))->toBe([])
        ->and($ticket->status)->toBe(end($comments)['commenter_type'] === 'user' ? 'open_wait_admin' : 'open_wait_user');
});

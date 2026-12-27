<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('enable_ticket', 1);
    Config::set('mail_ticket', 0);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $user = User::find(paymentUser('0')->id);
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

function ticketReplyTicket(int $userId): Ticket
{
    $ticket = new Ticket();
    $ticket->title = 'title';
    $ticket->content = '[{"comment_id":0,"comment":"first"}]';
    $ticket->userid = $userId;
    $ticket->datetime = time();
    $ticket->status = 'closed';
    $ticket->type = 'howto';
    $ticket->save();

    return $ticket;
}

function ticketReplySend(int $id, string $comment = 'second'): array
{
    return json_decode((string) test()->post('/user/ticket/' . $id, ['comment' => $comment])->getBody(), true) ?? [];
}

it('leaves a ticket alone when the reply is refused', function (Closure $given, string $comment) {
    $given($GLOBALS['user']);
    $ticket = ticketReplyTicket($GLOBALS['user']->id);
    $before = $ticket->fresh()->getAttributes();

    expect(ticketReplySend($ticket->id, $comment)['ret'] ?? null)->toBe(0)
        ->and($ticket->fresh()->getAttributes())->toBe($before);
})->with([
    'tickets turned off' => [static fn () => Config::set('enable_ticket', 0), 'second'],
    'shadow banned user' => [static function (User $user): void {
        $user->is_shadow_banned = 1;
    }, 'second'],
    'empty reply' => [static fn () => null, ''],
]);

it('answers a reply to the ticket of someone else', function () {
    expect(ticketReplySend(ticketReplyTicket($GLOBALS['user']->id + 1)->id)['ret'] ?? null)->toBe(0);
});

it('adds an accepted reply and opens the ticket again', function () {
    $ticket = ticketReplyTicket($GLOBALS['user']->id);
    ticketReplySend($ticket->id);

    expect(array_column(json_decode($ticket->fresh()->content, true), 'comment'))->toBe(['first', 'second'])
        ->and($ticket->fresh()->status)->toBe('open_wait_admin')
        ->and((new Ticket())->where('userid', $ticket->userid)->count())->toBe(1);
});

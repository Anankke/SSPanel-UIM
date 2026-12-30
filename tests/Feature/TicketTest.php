<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\IM\ImType;
use App\Services\Tickets;
use Tests\Fixtures\OpenAiDouble;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('mail_ticket', 0);
    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');
    OpenAiDouble::install();
    // SQLite gives the user of every test the same number, and the count of opened tickets goes by that.
    $redis = (new Cache())->initRedis();
    $redis->del($redis->keys('sspanel_ticket:*'));
    $this->previousUser = $GLOBALS['user'] ?? null;
    $user = User::find(paymentUser('0')->id);
    $user->isLogin = true;
    $user->is_admin = 1;
    $GLOBALS['user'] = $user;
    $this->ticket = fn (string $status): Ticket => (new Ticket())->create([
        'title' => 'title',
        'content' => '[{"comment_id":0,"commenter_type":"user","commenter_name":"u","comment":"first","datetime":0}]',
        'userid' => $GLOBALS['user']->id,
        'datetime' => time(),
        'status' => $status,
        'type' => 'howto',
    ]);
    $this->send = fn (string $path, array $form = ['comment' => 'second']): ?array => json_decode(
        (string) $this->post($path, $form)->getBody(),
        true
    );
});

afterEach(function () {
    OpenAiDouble::remove();
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('opens a ticket that waits for the admin', function () {
    $this->post('/user/ticket', ['title' => 'help', 'comment' => 'first', 'type' => 'billing']);
    $ticket = (new Ticket())->where('userid', $GLOBALS['user']->id)->sole();
    [$comment] = json_decode($ticket->content, true);

    expect([$ticket->title, $ticket->type, $ticket->status])->toBe(['help', 'billing', 'open_wait_admin'])
        ->and([$comment['comment_id'], $comment['commenter_type'], $comment['comment']])->toBe([0, 'user', 'first']);
});

it('says what a ticket or a reply lacks', function () {
    Config::set('ticket_limit', 1);
    $ticket = ($this->ticket)('open_wait_user');
    $full = ['title' => 'help', 'comment' => 'first', 'type' => 'billing'];
    $answer = fn (string $path, array $form): array => array_values(($this->send)($path, $form));

    expect($answer('/user/ticket', ['title' => '', 'comment' => ''] + $full))->toBe([0, '请填写工单主题、内容'])
        ->and($answer('/user/ticket', ['type' => ''] + $full))->toBe([0, '请填写工单类型'])
        ->and($answer('/user/ticket/' . $ticket->id, ['comment' => '']))->toBe([0, '请填写回复内容'])
        ->and(Ticket::query()->where('userid', $GLOBALS['user']->id)->count())->toBe(1);

    $this->post('/user/ticket', $full);

    expect($answer('/user/ticket', $full))->toBe([0, '最近 30 天开的工单已到上限，请在已有的工单里回复'])
        ->and(Ticket::query()->where('userid', $GLOBALS['user']->id)->count())->toBe(2);
});

it('lets a reply in any status decide who is next', function (string $from, string $path, string $by, string $to) {
    $ticket = ($this->ticket)($from);
    ($this->send)(sprintf($path, $ticket->id));
    $ticket->refresh();
    [$first, $second] = json_decode($ticket->content, true);

    expect($ticket->status)->toBe($to)
        ->and($first['comment'])->toBe('first')
        ->and([$second['comment_id'], $second['commenter_type']])->toBe([1, $by]);
})->with(['open_wait_admin', 'open_wait_user', 'closed'])->with([
    'of the user' => ['/user/ticket/%d', 'user', 'open_wait_admin'],
    'of an admin' => ['/admin/ticket/%d', 'admin', 'open_wait_user'],
    'of the LLM' => ['/admin/ticket/%d/llm_reply', 'llm', 'open_wait_user'],
]);

it('closes answered tickets that the user does not come back to', function () {
    Ticket::query()->delete();
    $now = new DateTimeImmutable();
    $ticket = static fn (string $status, string $opened, ?string $last): int => Ticket::query()->create([
        'title' => 'title',
        'content' => $last === null ? '[]' : json_encode([
            ['comment_id' => 0, 'comment' => 'first', 'datetime' => 0],
            ['comment_id' => 1, 'comment' => 'last', 'datetime' => $now->modify($last)->getTimestamp()],
        ]),
        'userid' => $GLOBALS['user']->id,
        'datetime' => $now->modify($opened)->getTimestamp(),
        'status' => $status,
        'type' => 'howto',
    ])->id;
    $closed = static function () use ($now): array {
        ob_start();
        Tickets::closeUnanswered($now);
        ob_end_clean();

        return Ticket::query()->where('status', 'closed')->orderBy('id')->pluck('id')->all();
    };
    $due = [$ticket('open_wait_user', '-9 days', '-2 days'), $ticket('open_wait_user', '-2 days', null)];
    $ticket('open_wait_user', '-9 days', '-47 hours');
    $ticket('open_wait_user', '-47 hours', null);
    $ticket('open_wait_admin', '-9 days', '-9 days');

    expect($closed())->toBe([]);

    Config::set('ticket_auto_close_days', 2);

    expect($closed())->toBe($due);
});

it('takes what the user writes even when the admins cannot be told', function () {
    Config::set('mail_ticket', 1);
    User::where('id', $GLOBALS['user']->id)->update([
        'is_admin' => 1,
        'im_type' => ImType::Slack->value,
        'contact_method' => 2,
    ]);
    $ticket = ($this->ticket)('open_wait_user');
    $proxy = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://127.0.0.1:9');

    try {
        $opened = $this->post('/user/ticket', ['title' => 'help', 'comment' => 'first', 'type' => 'billing']);
        $replied = $this->post('/user/ticket/' . $ticket->id, ['comment' => 'second']);
    } finally {
        putenv($proxy === false ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $proxy);
    }

    expect($opened->hasHeader('HX-Redirect'))->toBeTrue()
        ->and($replied->hasHeader('HX-Refresh'))->toBeTrue();
});

it('takes a reply to the ticket of a deleted user', function (string $path) {
    $deleted = paymentUser('0');
    $ticket = ($this->ticket)('open_wait_admin');
    $ticket->userid = $deleted->id;
    $ticket->save();
    $deleted->delete();

    expect($this->post(sprintf($path, $ticket->id), ['comment' => 'second'])->getHeaderLine('HX-Redirect'))->toBe(sprintf('/admin/ticket/%d/view?untold=1', $ticket->id))
        ->and($ticket->fresh()->status)->toBe('open_wait_user');
})->with(['/admin/ticket/%d', '/admin/ticket/%d/llm_reply']);

it('closes an open ticket once', function (string $from) {
    $ticket = ($this->ticket)($from);

    expect(($this->send)("/admin/ticket/{$ticket->id}/close"))->toBe(['ret' => 1, 'msg' => '工单关闭成功'])
        ->and(($this->send)("/admin/ticket/{$ticket->id}/close"))->toBe(['ret' => 0, 'msg' => '工单已关闭，无需重复操作'])
        ->and($ticket->fresh()->status)->toBe('closed');
})->with(['open_wait_admin', 'open_wait_user']);

it('says so when a ticket is gone', function () {
    $ticket = ($this->ticket)('open_wait_admin');
    $this->delete('/admin/ticket/' . $ticket->id);

    foreach (['/user/ticket/%d', '/admin/ticket/%d', '/admin/ticket/%d/llm_reply', '/admin/ticket/%d/close'] as $path) {
        expect(($this->send)(sprintf($path, $ticket->id)))->toBe(['ret' => 0, 'msg' => '工单不存在']);
    }

    expect($ticket->fresh())->toBeNull();
});

<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('enable_ticket', 1);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    $user = User::find(paymentUser('0')->id);
    $user->isLogin = true;
    $user->theme = 'tabler';
    $GLOBALS['user'] = $user;

    $this->ticket = function (string $status): int {
        $ticket = new Ticket();
        $ticket->title = 'title';
        $ticket->content = json_encode([
            ['comment_id' => 0, 'commenter_type' => 'user', 'commenter_name' => 'u', 'comment' => 'first', 'datetime' => time()],
        ]);
        $ticket->userid = $GLOBALS['user']->id;
        $ticket->datetime = time();
        $ticket->status = $status;
        $ticket->type = 'howto';
        $ticket->save();

        return $ticket->id;
    };
    $this->page = fn (string $uri): string => (string) $this->get($uri)->getBody();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    DB::connection()->rollBack();
});

it('says so when there are no tickets', function () {
    expect(($this->page)('/user/ticket'))->toContain('没有任何工单');
});

it('has no type for a ticket until the user picks one', function (string $theme) {
    $GLOBALS['user']->theme = $theme;

    expect(($this->page)('/user/ticket'))->toContain('<option value="">请选择工单类型</option>');
})->with(['tabler', 'material']);

it('marks closed tickets as done and offers no reply to them', function () {
    [$open, $closed] = [($this->ticket)('open_wait_admin'), ($this->ticket)('closed')];
    $list = ($this->page)('/user/ticket');

    expect($list)->not->toContain('没有任何工单')
        ->and(substr_count($list, 'card-stamp-icon bg-yellow'))->toBe(1)
        ->and(substr_count($list, 'card-stamp-icon bg-green'))->toBe(1)
        ->and(($this->page)("/user/ticket/{$open}/view"))->toContain('进行中')->toContain('data-bs-target="#add-reply"')
        ->and(($this->page)("/user/ticket/{$closed}/view"))->toContain('已结单')->not->toContain('data-bs-target="#add-reply"');
});

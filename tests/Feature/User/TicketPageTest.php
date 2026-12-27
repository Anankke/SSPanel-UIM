<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use App\Services\DB;
use App\Services\View;
use Tests\Fixtures\OpenAiDouble;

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

it('keeps and shows what is written in a ticket as it is', function (string $theme) {
    $text = static fn (string $by): string => $by . ': 延迟 < 200 ms 且丢包 < 5%，看一下 document.cookie，再点 <你的端口>，&lt; "照写"'
        . '<script>alert(1)</script>"><img src=x onerror=alert(1)>';
    $GLOBALS['user']->theme = $theme;
    $GLOBALS['user']->is_admin = 1;
    Config::set('mail_ticket', 0);
    Config::set('llm_backend', 'openai');
    Config::set('openai_api_key', 'key');
    OpenAiDouble::install();
    OpenAiDouble::$answer = $text('llm');

    try {
        $this->post('/user/ticket', ['title' => $text('title'), 'type' => 'howto', 'comment' => $text('first')]);
        $ticket = (new Ticket())->where('userid', $GLOBALS['user']->id)->sole();
        $this->post('/user/ticket/' . $ticket->id, ['comment' => $text('user')]);
        $this->post('/admin/ticket/' . $ticket->id, ['comment' => $text('admin')]);
        $this->post('/admin/ticket/' . $ticket->id . '/llm_reply');
    } finally {
        OpenAiDouble::remove();
    }

    $written = array_map($text, ['first', 'user', 'admin', 'llm']);
    $pages = [
        '/user/ticket' => [$text('title')],
        "/user/ticket/{$ticket->id}/view" => [$text('title'), ...$written],
        "/admin/ticket/{$ticket->id}/view" => [$text('title'), ...$written],
    ];

    expect($ticket->title)->toBe($text('title'))
        ->and(array_column(json_decode($ticket->fresh()->content, true), 'comment'))->toBe($written);

    foreach ($pages as $uri => $shown) {
        $html = ($this->page)($uri);
        $page = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

        expect($html)->not->toContain('<script>alert(1)')
            ->and($page->querySelector('[onerror="alert(1)"]'))->toBeNull();

        foreach ($shown as $one) {
            expect($page->body->textContent)->toContain($one);
        }
    }

    $list = json_decode((string) $this->post('/admin/ticket/ajax', ['draw' => 1, 'start' => 0, 'length' => 10])->getBody(), true);

    expect($list['tickets']['data'][0]['title'])->toBe($text('title'))
        ->and(($this->page)('/admin/ticket'))->toMatch("~data: 'title',\s+render: [\w$.]+\.render\.text\(\)~");
})->with(['tabler', 'material']);

it('marks closed tickets as done and offers a reply to them all the same', function () {
    [$open, $closed] = [($this->ticket)('open_wait_admin'), ($this->ticket)('closed')];
    $list = ($this->page)('/user/ticket');

    expect($list)->not->toContain('没有任何工单')
        ->and(substr_count($list, 'card-stamp-icon bg-yellow'))->toBe(1)
        ->and(substr_count($list, 'card-stamp-icon bg-green'))->toBe(1)
        ->and(($this->page)("/user/ticket/{$open}/view"))->toContain('进行中')->toContain('data-bs-target="#add-reply"')->not->toContain('回复后会重新打开')
        ->and(($this->page)("/user/ticket/{$closed}/view"))->toContain('已结单')->toContain('data-bs-target="#add-reply"')->toContain('回复后会重新打开');

    $GLOBALS['user']->theme = 'material';

    expect(($this->page)("/user/ticket/{$closed}/view"))->toContain('已结单')->toContain('id="reply-comment"')->toContain('回复后会重新打开');
});

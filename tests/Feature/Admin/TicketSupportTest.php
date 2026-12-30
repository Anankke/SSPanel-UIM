<?php

declare(strict_types=1);

use App\Command\Ticket as TicketCommand;
use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\IM\Discord;
use App\Services\IM\ImType;
use App\Services\Mail;
use App\Services\Tickets;
use App\Services\View;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tests\Fixtures\TelegramApiSpy;

require_once __DIR__ . '/../../../app/predefine.php';

const TICKET_SUBJECT = 'Subject-7f3 <i>&amp; "a"';
const TICKET_UNTOLD = '工单已保存，但通知没有发出去，不用再写一遍';
const TICKET_TEXT = "Text-7f3 <b>x</b> &lt;\n\n'b' *c* _d_\nlast";

beforeEach(function () {
    TelegramApiSpy::install();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Config::set('mail_ticket', 1);
    Config::set('appName', 'Site');
    $this->env = $_ENV;
    $_ENV['baseUrl'] = 'https://panel.example';
    unset($_ENV['mailUrl']);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    $this->user = User::find(paymentUser('0')->id);
    $this->inChat = fn (): bool => $this->user->update(['im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 2]);
    $this->signIn = static function (User $user, int $is_admin): void {
        $user->isLogin = true;
        $user->is_admin = $is_admin;
        $GLOBALS['user'] = $user;
    };
    ($this->signIn)(new User(), 1);
    $this->form = fn (array $form = []): array => $form + [
        'user' => (string) $this->user->id, 'title' => TICKET_SUBJECT, 'comment' => TICKET_TEXT,
    ];
    $this->open = function (array $form = []): Ticket {
        $address = $this->post('/admin/ticket/open', ($this->form)($form))->getHeaderLine('HX-Redirect');
        $ticket = Ticket::query()->where('userid', $this->user->id)->orderByDesc('id')->first();
        expect($address)->toBe('/admin/ticket/' . $ticket->id . '/view');

        return $ticket;
    };
    $this->refusal = fn (array $form): array => json_decode((string) $this->post('/admin/ticket/open', ($this->form)($form))->getBody(), true);
    $this->command = static function (array $args, string $input = 'text'): array {
        [$stdin, $stdout, $stderr] = array_map(static fn () => fopen('php://memory', 'w+'), [0, 1, 2]);
        fwrite($stdin, $input);
        rewind($stdin);
        $code = (new TicketCommand(null))->run($args, $stdin, $stdout, $stderr);

        return [$code, stream_get_contents($stdout, null, 0), stream_get_contents($stderr, null, 0)];
    };
    $this->mail = function (): array {
        $mail = (new EmailQueue())->where('to_email', $this->user->email)->sole();
        $mail->delete();
        $html = Mail::genHtml($mail->template, json_decode($mail->array, true));

        return [$mail->subject, Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('.midText')];
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('mails only a link unless told to send the content', function (array $notice) {
    $ticket = ($this->open)($notice);
    [$opened, $first] = ($this->mail)();
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => TICKET_TEXT] + $notice);
    [$replied, $second] = ($this->mail)();

    expect([$opened, $replied])->toBe(['Site-你有新的工单', 'Site-工单被回复'])
        ->and(trim($first->textContent))->toBe('你好，你有一张新的工单 #' . $ticket->id . '，请登录网站查看。')
        ->and(trim($second->textContent))->toBe('你好，有人回复了工单 #' . $ticket->id . '，请你查看。');

    foreach ([$first, $second] as $text) {
        expect($text->parentElement->querySelector('a')->getAttribute('href'))->toBe('https://panel.example/user/ticket/' . $ticket->id . '/view');
    }
})->with([
    'nothing said' => [[]],
    'link' => [['notice' => 'link']],
    'misspelt' => [['notice' => 'Content']],
    'a list' => [['notice' => ['content']]],
]);

it('mails the content the way it is written', function () {
    $ticket = ($this->open)(['notice' => 'content']);
    [$opened, $first] = ($this->mail)();
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => TICKET_TEXT, 'notice' => 'content']);
    [$replied, $second] = ($this->mail)();

    expect([$opened, $replied])->toBe(['Site-' . TICKET_SUBJECT, 'Site-工单被回复']);

    foreach ([['', $first, 2], ['你好，有人回复了工单 #' . $ticket->id . '，请你查看。', $second, 4]] as [$opening, $text, $breaks]) {
        expect(trim($text->textContent))->toStartWith($opening . TICKET_SUBJECT)->toContain(TICKET_TEXT)
            ->and($text->querySelectorAll('br')->length)->toBe(substr_count(TICKET_TEXT, "\n") + $breaks)
            ->and($text->querySelector('a'))->toBeNull()
            ->and($text->parentElement->querySelector('a')->getAttribute('href'))->toBe('https://panel.example/user/ticket/' . $ticket->id . '/view');
    }
});

it('says the same in chats', function () {
    ($this->inChat)();
    $ticket = ($this->open)();
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => TICKET_TEXT]);
    $whole = ($this->open)(['notice' => 'content']);
    $this->post('/admin/ticket/' . $whole->id, ['comment' => TICKET_TEXT, 'notice' => 'content']);
    $address = static fn (Ticket $to): string => 'https://panel.example/user/ticket/' . $to->id . '/view';
    $link = static fn (Ticket $to): array => ['text_link ' . $address($to), $address($to)];
    $content = TICKET_SUBJECT . "\n\n" . TICKET_TEXT . "\n\n查看或回复：\n" . $address($whole);
    $formats = [['bold', TICKET_SUBJECT], $link($whole)];

    expect(TelegramApiSpy::shown())->toBe([
        ['你好，你有一张新的工单 #' . $ticket->id . "，请登录网站查看。\n\n查看工单：\n" . $address($ticket), [$link($ticket)]],
        ['你好，有人回复了工单 #' . $ticket->id . "，请你查看。\n\n查看工单：\n" . $address($ticket), [$link($ticket)]],
        [$content, $formats],
        ['你好，有人回复了工单 #' . $whole->id . "，请你查看。\n\n" . $content, $formats],
    ])->and((new EmailQueue())->where('to_email', $this->user->email)->exists())->toBeFalse();
});

it('sends only a link to a chat when the text is too long for one', function (string $title, string $fits, string $more) {
    $ticket = ($this->open)(['title' => $title, 'comment' => $fits . $more, 'notice' => 'content']);
    expect(($this->mail)()[1]->textContent)->toContain($fits . $more);

    ($this->inChat)();
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => $fits, 'notice' => 'content']);
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => $fits . $more, 'notice' => 'content']);
    $long = ($this->open)(['title' => $title, 'comment' => $fits . $more, 'notice' => 'content']);
    [$whole, $replied, $opened] = TelegramApiSpy::shown();
    $address = static fn (Ticket $to): string => 'https://panel.example/user/ticket/' . $to->id . '/view';
    $link = static fn (Ticket $to): array => [['text_link ' . $address($to), $address($to)]];

    expect($whole[0])->toContain($title . "\n\n" . $fits)
        ->and($replied)->toBe(['你好，有人回复了工单 #' . $ticket->id . "，请你查看。\n\n查看工单：\n" . $address($ticket), $link($ticket)])
        ->and($opened)->toBe(['你好，你有一张新的工单 #' . $long->id . "，请登录网站查看。\n\n查看工单：\n" . $address($long), $link($long)]);
})->with([
    'words' => ['标题', str_repeat('字', 1498), '字'],
    'signs in the subject' => ['*' . str_repeat('标', 200) . '*', str_repeat('字', 1296), '字'],
    'signs in the text' => ['标题', str_repeat('[_]', 249) . '字字字字', '字'],
    'lists' => ['标题', str_repeat("-\n", 499) . '字', '字'],
]);

it('stays within what Discord takes', function (string $comment, bool $fits) {
    ($this->inChat)();
    $title = str_repeat('#', 255);
    $ticket = ($this->open)(['title' => $title, 'comment' => $comment, 'notice' => 'content']);
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => $comment, 'notice' => 'content']);
    $address = 'https://panel.example/user/ticket/' . $ticket->id . '/view';
    $messages = TelegramApiSpy::shown();
    expect($messages)->toHaveCount(2);

    foreach ($messages as [$text, $formats]) {
        $sent = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200, [], '{}')]));
        $stack->push(Middleware::history($sent));
        (new Discord(new Client(['handler' => $stack])))->sendHtml('1', nl2br(strtr(htmlspecialchars($text), [
            $title => '<b>' . $title . '</b>', $address => '<a href="' . $address . '">' . $address . '</a>',
        ])));

        expect(str_contains($text, $title . "\n\n" . $comment))->toBe($fits)
            ->and($formats)->toContain(['text_link ' . $address, $address])
            ->and(mb_strlen(json_decode((string) $sent[1]['request']->getBody(), true)['content']))->toBeLessThanOrEqual(2000);
    }
})->with([
    'all of it' => [str_repeat('\\*_~`|<>[]', 49), true],
    'only the link' => [str_repeat('\\*_~`|<>[]', 100), false],
]);

it('says that the ticket is saved when the notice cannot be sent', function (Closure $breaks) {
    $breaks->call($this);
    $log = ini_set('error_log', '/dev/null');
    $address = $this->post('/admin/ticket/open', ($this->form)())->getHeaderLine('HX-Redirect');
    $ticket = Ticket::query()->where('userid', $this->user->id)->sole();
    $view = '/admin/ticket/' . $ticket->id . '/view';
    $replied = $this->post('/admin/ticket/' . $ticket->id, ['comment' => TICKET_TEXT]);
    $line = $ticket->id . ' https://panel.example' . $view . PHP_EOL;

    expect([$address, $replied->getHeaderLine('HX-Redirect'), $replied->getHeaderLine('HX-Refresh')])->toBe([$view . '?untold=1', $view . '?untold=1', ''])
        ->and(($this->command)(['reply', (string) $ticket->id, '--close']))->toBe([0, $line, TICKET_UNTOLD . PHP_EOL])
        ->and($ticket->fresh()->status)->toBe('closed')
        ->and(json_decode($ticket->fresh()->content, true))->toHaveCount(3);

    [$code, $output, $errors] = ($this->command)(['open', (string) $this->user->id, 'subject']);
    ini_set('error_log', (string) $log);

    expect([$code, $errors])->toBe([0, TICKET_UNTOLD . PHP_EOL])
        ->and($output)->toStartWith(Ticket::query()->where('userid', $this->user->id)->max('id') . ' https://');
})->with([
    'a chat' => [function (): void {
        ($this->inChat)();
        TelegramApiSpy::$reachable = false;
    }],
    'the queue of mails' => [function (): void {
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_starts_with($query, 'insert') && str_contains($query, 'email_queue')) {
                throw new PDOException('full');
            }
        });
    }],
]);

it('says that a reply is saved when its user cannot be read', function () {
    $ticket = ($this->open)();
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (preg_match('/^select .* from [`"\[]user[`"\]]/', $query) === 1) {
            throw new PDOException('gone');
        }
    });
    $log = ini_set('error_log', '/dev/null');
    $address = $this->post('/admin/ticket/' . $ticket->id, ['comment' => 'answer'])->getHeaderLine('HX-Redirect');
    [$code, $output, $errors] = ($this->command)(['reply', (string) $ticket->id, '--close']);
    ini_set('error_log', (string) $log);

    expect($address)->toBe('/admin/ticket/' . $ticket->id . '/view?untold=1')
        ->and([$code, $errors])->toBe([0, TICKET_UNTOLD . PHP_EOL])
        ->and($output)->toStartWith($ticket->id . ' ')
        ->and($ticket->fresh()->status)->toBe('closed')
        ->and(json_decode($ticket->fresh()->content, true))->toHaveCount(3);
});

it('fails when a reply cannot be saved', function () {
    $ticket = ($this->open)();
    DB::connection()->beforeExecuting(static function (string $query): void {
        if (str_starts_with($query, 'update')) {
            throw new PDOException('full');
        }
    });

    expect(fn () => ($this->command)(['reply', (string) $ticket->id]))->toThrow(PDOException::class, 'full');
});

it('says that nobody was told when the user is gone', function () {
    $ticket = ($this->open)();
    $ticket->update(['userid' => 999999999]);

    expect($this->post('/admin/ticket/' . $ticket->id, ['comment' => 'answer'])->getHeaderLine('HX-Redirect'))->toEndWith('/view?untold=1')
        ->and(($this->command)(['reply', (string) $ticket->id])[2])->toBe(TICKET_UNTOLD . PHP_EOL);
});

it('shows on the ticket that the user was not told', function (string $theme) {
    ($this->signIn)(User::find(paymentUser('0')->id), 1);
    $GLOBALS['user']->theme = $theme;
    $view = '/admin/ticket/' . ($this->open)()->id . '/view';

    expect((string) $this->get($view . '?untold=1')->getBody())->toContain(TICKET_UNTOLD)
        ->and((string) $this->get($view)->getBody())->not->toContain(TICKET_UNTOLD);
})->with(['tabler', 'material']);

it('takes no blank for a user without an email', function (string $who) {
    $blank = paymentUser('0');
    $blank->email = '';
    $blank->save();

    expect(($this->refusal)(['user' => $who]))->toBe(['ret' => 0, 'msg' => '没有这个用户'])
        ->and(($this->command)(['open', $who, 'subject']))->toBe([1, '', '没有这个用户' . PHP_EOL])
        ->and(($this->command)(['check', $who]))->toBe([1, '', '没有这个用户' . PHP_EOL])
        ->and(($this->command)(['check', (string) $blank->id])[0])->toBe(0);
})->with(['nothing' => '', 'spaces' => '  ', 'a wide space' => '　']);

it('opens no ticket for a user who is banned', function (string $standing) {
    $ticket = ($this->open)();
    $why = '这个用户被封禁了，登录后只看得到封禁页，看不到工单';
    $this->user->account_standing = $standing;
    $this->user->save();

    expect(($this->refusal)([]))->toBe(['ret' => 0, 'msg' => $why])
        ->and(($this->command)(['open', (string) $this->user->id, 'subject']))->toBe([1, '', $why . PHP_EOL])
        ->and(($this->command)(['check', $this->user->email]))->toBe([1, '', $why . PHP_EOL])
        ->and(Ticket::query()->where('userid', $this->user->id)->count())->toBe(1)
        ->and($this->post('/admin/ticket/' . $ticket->id, ['comment' => 'answer'])->getHeaderLine('HX-Refresh'))->toBe('true')
        ->and(($this->command)(['reply', (string) $ticket->id])[0])->toBe(0);
})->with(['banned_manual', 'banned_detect']);

it('opens a ticket that the user sees and answers', function () {
    Config::set('ticket_limit', 1);
    Config::set('enable_v2board_api', 1);
    // On SQLite the users of all tests have the same ID, and so the same count of opened tickets.
    $redis = (new Cache())->initRedis();
    $redis->del($redis->keys('sspanel_ticket:*'));
    $admin = $GLOBALS['user'];
    ($this->signIn)($this->user->fresh(), 0);
    $this->post('/user/ticket', ['title' => 'own', 'type' => 'howto', 'comment' => 'own']);
    expect((string) $this->post('/user/ticket', ['title' => 'own', 'type' => 'howto', 'comment' => 'own'])->getBody())->toContain('"ret":0');

    $GLOBALS['user'] = $admin;
    $ticket = ($this->open)();
    [$comment] = json_decode($ticket->content, true);
    $api = json_decode((string) $this->get('/api/v1/user/ticket/fetch?id=' . $ticket->id, ['Authorization' => $this->user->api_token])->getBody(), true);

    expect([$ticket->title, $ticket->type, $ticket->status])->toBe([TICKET_SUBJECT, 'other', 'open_wait_user'])
        ->and([$comment['commenter_type'], $comment['commenter_name'], $comment['comment']])->toBe(['admin', 'Admin', TICKET_TEXT])
        ->and($api['data']['reply_status'])->toBe(1)
        ->and(array_column($api['data']['message'], 'is_me'))->toBe([false]);

    ($this->signIn)($this->user->fresh(), 0);
    $page = Dom\HTMLDocument::createFromString((string) $this->get('/user/ticket/' . $ticket->id . '/view')->getBody(), LIBXML_NOERROR);
    $this->post('/user/ticket/' . $ticket->id, ['comment' => 'answer']);

    expect($page->body->textContent)->toContain(TICKET_SUBJECT)->toContain(TICKET_TEXT)->toContain('Admin')
        ->and($ticket->fresh()->status())->toBe('进行中');
});

it('does not tell the admins of it', function () {
    $admin = User::find(paymentUser('0')->id);
    $admin->update(['is_admin' => 1]);
    ($this->open)();

    expect((new EmailQueue())->where('to_email', $admin->email)->exists())->toBeFalse();
});

it('finds the user by number or email', function () {
    expect(($this->open)(['user' => ' ' . strtoupper($this->user->email) . ' '])->userid)->toBe($this->user->id)
        ->and(($this->open)(['type' => 'billing'])->type)->toBe('billing');
});

it('says why it opens no ticket', function (array $form, string $why, array $settings = []) {
    foreach ($settings as $item => $value) {
        Config::set($item, $value);
    }

    $form = ($this->form)($form);

    expect(($this->refusal)($form))->toBe(['ret' => 0, 'msg' => $why])
        ->and(($this->command)(['open', $form['user'], $form['title'], '--type', $form['type'] ?? 'other'], $form['comment']))->toBe([1, '', $why . PHP_EOL])
        ->and(Ticket::query()->where('userid', $this->user->id)->count())->toBe(0)
        ->and((new EmailQueue())->where('to_email', $this->user->email)->exists())->toBeFalse();
})->with([
    'no such number' => [['user' => '999999999'], '没有这个用户'],
    'a number beyond any' => [['user' => str_repeat('9', 30)], '没有这个用户'],
    'no such email' => [['user' => 'nobody@example.com'], '没有这个用户'],
    'no subject' => [['title' => ' '], '请填写工单主题'],
    'nothing written' => [['title' => '', 'comment' => "\n"], '请填写工单主题、内容'],
    'no such type' => [['type' => 'nothing'], '没有这种工单类型'],
    'tickets are off' => [[], '工单系统没有启用，用户看不到工单', ['enable_ticket' => 0]],
]);

it('keeps the ticket when its subject is too long for a mail', function () {
    $title = str_repeat('长', 255);

    expect(($this->open)(['title' => $title, 'notice' => 'content'])->title)->toBe($title)
        ->and(($this->mail)()[0])->toBe('Site-' . str_repeat('长', 250));
});

it('opens a ticket from the command line', function () {
    [$code, $output, $errors] = ($this->command)(
        ['open', $this->user->email, '--type', 'account', TICKET_SUBJECT, '--notice', 'content'],
        TICKET_TEXT . "\n"
    );
    $ticket = Ticket::query()->where('userid', $this->user->id)->sole();

    expect([$code, $output, $errors])->toBe([0, $ticket->id . ' https://panel.example/admin/ticket/' . $ticket->id . '/view' . PHP_EOL, ''])
        ->and([$ticket->title, $ticket->type, json_decode($ticket->content)[0]->comment])->toBe([TICKET_SUBJECT, 'account', TICKET_TEXT])
        ->and(($this->mail)()[0])->toBe('Site-' . TICKET_SUBJECT);

    [$code, , $errors] = ($this->command)(['open', (string) $this->user->id, 'subject', '--notice', 'all']);

    expect($code)->toBe(0)
        ->and($errors)->toContain('--notice')
        ->and(($this->mail)()[0])->toBe('Site-你有新的工单');
});

it('explains the command when it is used wrongly', function (array $args) {
    [$code, $output, $errors] = ($this->command)($args);

    expect([$code, $output])->toBe([2, ''])
        ->and($errors)->toContain('php xcat Ticket')
        ->and(Ticket::query()->where('title', 'subject')->exists())->toBeFalse();
})->with([
    'nothing' => [[]],
    'another action' => [['close', '1', 'subject']],
    'no subject' => [['open', '1']],
    'a word too many' => [['open', '1', 'subject', 'text']],
    'an unknown option' => [['open', '1', 'subject', '--to', 'x']],
    'an option without its value' => [['open', '1', 'subject', '--type']],
]);

it('says what is wrong with a subject before it opens a ticket', function (array $args, string $why) {
    [$code, $output, $errors] = ($this->command)(['open', (string) $this->user->id, ...$args]);

    expect([$code, $output])->toBe([2, ''])
        ->and($errors)->toStartWith($why)->toContain('php xcat Ticket')
        ->and(Ticket::query()->where('userid', $this->user->id)->exists())->toBeFalse();
})->with([
    'like an option of the command' => [['--notice', '--notice', 'link'], '--notice 不是这里能用的选项，或者后面没有写值；主题不能以 -- 开头'],
    'the option taken for it' => [['--notice', 'link'], '要写用户和主题，主题有空格的加引号，不能以 -- 开头'],
    'like an option' => [['--refund', '--notice', 'link'], '--refund 不是'],
    'too long' => [[str_repeat('长', 256)], '主题最多 255 字，这个有 256 字'],
]);

it('takes a subject as long as it can be from the command line', function () {
    expect(($this->command)(['open', (string) $this->user->id, str_repeat('长', 255)])[0])->toBe(0)
        ->and(Ticket::query()->where('userid', $this->user->id)->sole()->title)->toBe(str_repeat('长', 255));
});

it('replies to a ticket from the command line', function (array $notice, string $opening, string $hint) {
    $ticket = ($this->open)();
    ($this->mail)();
    Tickets::close($ticket->id);
    [$code, $output, $errors] = ($this->command)(['reply', ...$notice, (string) $ticket->id], TICKET_TEXT . "\n");
    $ticket->refresh();
    $last = json_decode($ticket->content)[1];
    [$subject, $text] = ($this->mail)();

    expect([$code, $output])->toBe([0, $ticket->id . ' https://panel.example/admin/ticket/' . $ticket->id . '/view' . PHP_EOL])
        ->and($errors)->toBe($hint)
        ->and([$last->commenter_type, $last->comment, $ticket->status])->toBe(['admin', TICKET_TEXT, 'open_wait_user'])
        ->and($subject)->toBe('Site-工单被回复')
        ->and(trim($text->textContent))->toStartWith(str_replace('ID', (string) $ticket->id, $opening))
        ->and(str_contains($text->textContent, TICKET_TEXT))->toBe($notice === ['--notice', 'content']);
})->with([
    'nothing said' => [[], '你好，有人回复了工单 #ID，请你查看。', ''],
    'link' => [['--notice', 'link'], '你好，有人回复了工单 #ID，请你查看。', ''],
    'content' => [['--notice', 'content'], '你好，有人回复了工单 #ID，请你查看。' . TICKET_SUBJECT, ''],
    'misspelt' => [['--notice', 'all'], '你好，有人回复了工单 #ID，请你查看。', '--notice 只认 link 和 content，这次按 link 发' . PHP_EOL],
]);

it('says why it does not reply', function (?string $id, string $text, string $why) {
    $ticket = ($this->open)();
    ($this->mail)();

    expect(($this->command)(['reply', $id ?? (string) $ticket->id], $text))->toBe([1, '', $why . PHP_EOL])
        ->and($ticket->fresh()->content)->toBe($ticket->content)
        ->and((new EmailQueue())->where('to_email', $this->user->email)->exists())->toBeFalse();
})->with([
    'no such ticket' => ['999999999', 'text', '工单不存在'],
    'a number beyond any' => [str_repeat('9', 30), 'text', '工单不存在'],
    'nothing written' => [null, '', '请输入评论内容'],
    'only spaces and line breaks' => [null, " \n\t\r\n ", '请输入评论内容'],
]);

it('explains the command when a reply is asked for wrongly', function (array $args) {
    $ticket = ($this->open)();
    [$code, $output, $errors] = ($this->command)(['reply', ...str_replace('ID', (string) $ticket->id, $args)]);

    expect([$code, $output])->toBe([2, ''])
        ->and($errors)->toContain('open <')->toContain('reply <')
        ->and($ticket->fresh()->content)->toBe($ticket->content);
})->with([
    'no number' => [[]],
    'zero' => [['0']],
    'below zero' => [['-ID']],
    'not a number' => [['IDx']],
    'a word too many' => [['ID', 'text']],
    'an option of the other action' => [['ID', '--type', 'other']],
    'a value for an option that has none' => [['ID', '--close', 'yes']],
    'an option without its value' => [['ID', '--notice']],
]);

it('closes a ticket after the reply', function () {
    $ticket = ($this->open)();
    ($this->mail)();

    expect(($this->command)(['reply', '--close', (string) $ticket->id, '--notice', 'content'], TICKET_TEXT))
        ->toBe([0, $ticket->id . ' https://panel.example/admin/ticket/' . $ticket->id . '/view' . PHP_EOL, ''])
        ->and($ticket->fresh()->status)->toBe('closed')
        ->and(json_decode($ticket->fresh()->content)[1]->comment)->toBe(TICKET_TEXT)
        ->and(($this->mail)()[1]->textContent)->toContain(TICKET_TEXT);
});

it('leaves a ticket as it is when a reply that would close it is refused', function () {
    $ticket = ($this->open)();

    expect(($this->command)(['reply', (string) $ticket->id, '--close'], ' ')[0])->toBe(1)
        ->and($ticket->fresh()->status)->toBe('open_wait_user')
        ->and($ticket->fresh()->content)->toBe($ticket->content);
});

it('tells a reply without a close from no reply', function () {
    $ticket = ($this->open)();
    $gone = true;
    DB::connection()->beforeExecuting(static function (string $query, array $bindings) use (&$gone): void {
        if ($gone && in_array('closed', $bindings, true)) {
            throw new PDOException('gone');
        }
    });
    [$code, $output, $errors] = ($this->command)(['reply', (string) $ticket->id, '--close'], TICKET_TEXT);
    $gone = false;

    expect([$code, $output, $errors])->toBe([3, $ticket->id . ' https://panel.example/admin/ticket/' . $ticket->id . '/view' . PHP_EOL, '已经回复，但没有关闭：gone' . PHP_EOL])
        ->and($ticket->fresh()->status)->toBe('open_wait_user')
        ->and(json_decode($ticket->fresh()->content)[1]->comment)->toBe(TICKET_TEXT);
});

it('checks from the command line whether a user can be given a ticket', function (?string $who, int $on, array $result) {
    Config::set('enable_ticket', $on);

    expect(($this->command)(['check', $who ?? (string) $this->user->id]))->toBe($result)
        ->and(($this->command)(['check', $who ?? $this->user->email]))->toBe($result)
        ->and(Ticket::query()->where('userid', $this->user->id)->exists())->toBeFalse()
        ->and((new EmailQueue())->where('to_email', $this->user->email)->exists())->toBeFalse();
})->with([
    'yes' => [null, 1, [0, '', '']],
    'no such user' => ['999999999', 1, [1, '', '没有这个用户' . PHP_EOL]],
    'tickets are off' => [null, 0, [1, '', '工单系统没有启用，用户看不到工单' . PHP_EOL]],
]);

it('explains the command when a check is asked for wrongly', function (array $args) {
    [$code, $output, $errors] = ($this->command)(['check', ...$args]);

    expect([$code, $output])->toBe([2, ''])->and($errors)->toContain('check <');
})->with([
    'no user' => [[]],
    'a word too many' => [['1', '2']],
    'an option' => [['1', '--notice', 'link']],
]);

it('has a form for a new ticket and a choice of notices', function (string $theme) {
    ($this->signIn)(User::find(paymentUser('0')->id), 1);
    $GLOBALS['user']->theme = $theme;
    $ticket = ($this->open)();
    $page = fn (string $path): Dom\HTMLDocument => Dom\HTMLDocument::createFromString((string) $this->get($path)->getBody(), LIBXML_NOERROR);
    $list = $page('/admin/ticket');
    $for = $page('/admin/ticket?user=' . rawurlencode('"><i>'));
    $edit = $page('/admin/user/' . $this->user->id . '/edit');
    $view = $page('/admin/ticket/' . $ticket->id . '/view');
    $chosen = static fn (Dom\HTMLDocument $on, string $id): string => $on->querySelector($id . ' option[selected]')->getAttribute('value');
    $waits = static fn (Dom\HTMLDocument $on, string $path): ?string => $on->querySelector('[hx-post="' . $path . '"]')->getAttribute('hx-disabled-elt');

    expect($list->querySelector('#ticket-user')->getAttribute('value'))->toBe('')
        ->and($for->querySelector('#ticket-user')->getAttribute('value'))->toBe('"><i>')
        ->and($edit->querySelector('a[href="/admin/ticket?user=' . $this->user->id . '"]'))->not->toBeNull()
        ->and([$chosen($list, '#ticket-type'), $chosen($list, '#ticket-notice')])->toBe(['other', 'link'])
        ->and($chosen($view, '#reply-notice'))->toBe('link')
        ->and([$waits($list, '/admin/ticket/open'), $waits($view, '/admin/ticket/' . $ticket->id), $waits($view, '/admin/ticket/' . $ticket->id . '/llm_reply')])
        ->toBe(['this', 'this', 'this']);
})->with(['tabler', 'material']);

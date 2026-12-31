<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\LoginIp;
use App\Models\Node;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\SubscribeLog;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Account\ExpiryReminder;
use App\Services\Account\IdleAccounts;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Detect;
use App\Services\Health;
use App\Services\IM\ImType;
use App\Services\Mail;
use App\Services\NoticeLink;
use App\Services\Notification;
use App\Services\Password;
use App\Services\TicketDesk;
use App\Services\TicketNotice;
use App\Services\Tickets;
use App\Services\TicketSupport;
use App\Services\View;
use App\Services\Withdrawals;
use App\Utils\Tools;
use Tests\Fixtures\MailLab;
use Tests\Fixtures\TelegramApiSpy;

const NOTICE_SITE = 'https://panel.example';
const NOTICE_NAME = '<b>Tom</b> & "Jo" &amp; \'x\'';

beforeEach(function () {
    TelegramApiSpy::install();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->env = $_ENV;
    $this->previousUser = $GLOBALS['user'] ?? null;
    $_ENV['baseUrl'] = 'https://other.example';
    $_ENV['mailUrl'] = NOTICE_SITE;
    $this->site = NOTICE_SITE;
    $_SERVER['REMOTE_ADDR'] = '192.0.2.7';

    foreach ([
        'appName' => 'Site', 'telegram_token' => TelegramApiSpy::TOKEN, 'mail_ticket' => 1, 'withdraw_min' => 10, 'login_log' => 1,
        'notify_new_login' => 1, 'notify_new_subscribe' => 1, 'expire_remind_days' => 3, 'notify_limit_mode' => 'per', 'notify_limit_value' => '20',
        'class_expire_reset_traffic' => 0,
    ] as $item => $value) {
        Config::set($item, $value);
    }

    User::query()->update(['is_admin' => 0]);
    Node::query()->update(['online' => 0]);
    $this->reader = User::find(paymentUser('0')->id);
    $this->inMail = fn (): string => noticeMail($this->reader->email);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

function noticeMail(string $email): string
{
    $mail = EmailQueue::query()->where('to_email', $email)->sole();
    $mail->delete();

    return Mail::genHtml($mail->template, json_decode($mail->array));
}

function noticeSeen(string $html): array
{
    $page = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    [$button, $address] = $page->querySelectorAll('.midText ~ table a, .midText ~ a');
    expect($page->querySelectorAll('.midText a')->length)->toBe(0)
        ->and($address->getAttribute('href'))->toBe($button->getAttribute('href'));

    return [$page->querySelector('.midText')->textContent, $button->textContent, $button->getAttribute('href'), $address->textContent];
}

function noticeWords(string $text): string
{
    return preg_replace('/[\s|]+/u', '', $text);
}

function noticeQuietly(Closure $run): void
{
    ob_start();

    try {
        $run();
    } finally {
        ob_end_clean();
    }
}

function noticeAsker(): User
{
    $user = User::find(paymentUser('0')->id);
    $user->update(['user_name' => NOTICE_NAME, 'commission' => '30']);

    return $user;
}

function noticeNode(array $fields): int
{
    return nodeApiNode(14, [], ['name' => NOTICE_NAME, 'ipv4' => '192.0.2.1', ...$fields])->id;
}

function noticeOrder(User $user, array $fields = [], int $status = 1): Order
{
    $product = Product::query()->create([
        'type' => 'tabp', 'name' => NOTICE_NAME, 'price' => '9.99', 'status' => $status, 'stock' => -1,
        'content' => json_encode(['time' => 30, 'class_time' => 30, 'bandwidth' => 100, 'class' => 1, 'reset_days' => 10]),
        'limit' => '{"class_required":"","node_group_required":"","new_user_required":0}',
    ]);

    return Order::query()->create([
        'user_id' => $user->id, 'product_id' => $product->id, 'product_type' => 'tabp', 'product_name' => NOTICE_NAME, 'price' => '9.99',
        'product_content' => $product->content()->lasting($product->periods()[0])->toJson('tabp'),
        'status' => 'activated', 'update_time' => time() - 30 * 86400 + 60, 'auto_renew' => 1, ...$fields,
    ]);
}

function noticePayment(DateTimeImmutable $end): void
{
    Paylist::query()->insert([
        'userid' => noticeAsker()->id, 'total' => 5, 'status' => 1, 'tradeno' => bin2hex(random_bytes(8)), 'datetime' => $end->getTimestamp() - 60,
    ]);
}

dataset('notices to admins', [
    'new ticket' => [static function (): array {
        $ticket = TicketDesk::open(noticeAsker(), NOTICE_NAME, 'howto', 'text');

        return ['/admin/ticket/' . $ticket->id . '/view', '查看工单', '（' . NOTICE_NAME . '）开启了新的工单 #' . $ticket->id . '「' . NOTICE_NAME . '」'];
    }],
    'reply of the user' => [static function (): array {
        $user = noticeAsker();
        $ticket = Tickets::open($user, NOTICE_NAME, 'howto', 'text');
        TicketDesk::reply($user, $ticket->id, 'more');

        return ['/admin/ticket/' . $ticket->id . '/view', '查看工单', '回复了工单 #' . $ticket->id . '「' . NOTICE_NAME . '」'];
    }],
    'withdrawal' => [static function (): array {
        $user = noticeAsker();
        Withdrawals::apply($user->id, '12', 'USDT', 'account');

        return ['/admin/withdrawal', '处理提现申请', '用户 #' . $user->id . ' 申请提现 12.00 元'];
    }],
    'node offline' => [static function (): array {
        $id = noticeNode(['online' => 1, 'node_heartbeat' => time() - 86400]);
        Cron::detectNodeOffline();

        return ['/admin/node/' . $id . '/edit', '查看节点', NOTICE_NAME . ' 掉线了'];
    }],
    'node online' => [static function (): array {
        $id = noticeNode(['online' => 0, 'node_heartbeat' => time()]);
        Cron::detectNodeOffline();

        return ['/admin/node/' . $id . '/edit', '查看节点', NOTICE_NAME . ' 恢复上线了'];
    }],
    'node blocked' => [static function (): array {
        Config::set('detect_gfw_url', 'data:,{"status":"false"}');
        $id = noticeNode(['online' => 1]);
        Detect::gfw();

        return ['/admin/node/' . $id . '/edit', '查看节点', NOTICE_NAME . ' 被墙了'];
    }],
    'node no longer blocked' => [static function (): array {
        Config::set('detect_gfw_url', 'data:,{"status":"true"}');
        $id = noticeNode(['online' => 1, 'gfw_block' => 1]);
        Detect::gfw();

        return ['/admin/node/' . $id . '/edit', '查看节点', NOTICE_NAME . ' 溜出墙了'];
    }],
    'income of a day' => [static function (): array {
        noticePayment($end = new DateTimeImmutable('today'));
        Cron::sendDailyFinanceMail($end);

        return ['/admin/gateway', '查看网关记录', NOTICE_NAME];
    }],
    'income of a week' => [static function (): array {
        noticePayment($end = new DateTimeImmutable('today'));
        Cron::sendWeeklyFinanceMail($end);

        return ['/admin/gateway', '查看网关记录', '上周总收入笔数：1'];
    }],
    'income of a month' => [static function (): array {
        noticePayment($end = new DateTimeImmutable('today'));
        Cron::sendMonthlyFinanceMail($end);

        return ['/admin/gateway', '查看网关记录', '上月总收入笔数：1'];
    }],
]);

dataset('notices to users', [
    'ticket of an admin' => [static function (User $user): array {
        $ticket = TicketSupport::open($user, 'Subject', 'other', 'secret');

        return ['/user/ticket/' . $ticket->id . '/view', '查看工单', '你有一张新的工单 #' . $ticket->id];
    }],
    'ticket of an admin with its text' => [static function (User $user): array {
        $ticket = TicketSupport::open($user, NOTICE_NAME, 'other', "one\n" . NOTICE_NAME, TicketNotice::Content);

        return ['/user/ticket/' . $ticket->id . '/view', '查看或回复', NOTICE_NAME . "\n\none\n" . NOTICE_NAME];
    }],
    'reply of an admin' => [static function (User $user): array {
        $ticket = Tickets::open($user, 'Subject', 'other', 'text');
        TicketSupport::reply($ticket->id, 'secret');

        return ['/user/ticket/' . $ticket->id . '/view', '查看工单', '有人回复了工单 #' . $ticket->id];
    }],
    'reply of an admin with its text' => [static function (User $user): array {
        $ticket = Tickets::open($user, NOTICE_NAME, 'other', 'text');
        TicketSupport::reply($ticket->id, NOTICE_NAME, TicketNotice::Content);

        return ['/user/ticket/' . $ticket->id . '/view', '查看或回复', NOTICE_NAME . "\n\n" . NOTICE_NAME];
    }],
    'reply of the assistant' => [static function (User $user): array {
        $ticket = Tickets::open($user, 'Subject', 'other', 'text');
        TicketSupport::replyAsAssistant($ticket->id, 'secret');

        return ['/user/ticket/' . $ticket->id . '/view', '查看工单', 'AI助理回复了工单 #' . $ticket->id];
    }],
    'withdrawal paid' => [static function (User $user): array {
        $row = ['user_id' => $user->id, 'amount' => 12, 'method' => '', 'account' => '', 'create_time' => 1];
        Withdrawals::markPaid(Withdrawal::query()->create($row)->id);

        return ['/user/invite', '查看提现记录', '12.00 元已经打款'];
    }],
    'withdrawal rejected' => [static function (User $user): array {
        $row = ['user_id' => $user->id, 'amount' => 12, 'method' => '', 'account' => '', 'create_time' => 1];
        Withdrawals::reject(Withdrawal::query()->create($row)->id, NOTICE_NAME);

        return ['/user/invite', '查看提现记录', '原因：' . NOTICE_NAME];
    }],
    'class ended' => [static function (User $user): array {
        $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() - 60)]);
        Cron::expirePaidUserAccount();

        return ['/user/product', '选购套餐', '账号等级已经过期'];
    }],
    'class ends soon' => [static function (User $user): array {
        $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 86400)]);
        ExpiryReminder::send(new DateTimeImmutable());

        return ['/user/product', '去商店续费', '到期。要继续使用'];
    }],
    'free traffic starts over' => [static function (User $user): array {
        $user->update(['auto_reset_day' => 24, 'auto_reset_bandwidth' => 5]);
        Cron::resetFreeUserBandwidth(new DateTimeImmutable('2026-12-24 23:55'));

        return ['/user', '查看流量', '免费流量已经被重置为5GB'];
    }],
    'traffic of a plan starts over' => [static function (User $user): array {
        $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 86400 * 10)]);
        noticeOrder($user, ['update_time' => time() - 86400 * 20, 'next_reset_at' => time() - 10, 'auto_renew' => 0]);
        Cron::resetPlanTraffic();

        return ['/user', '查看流量', NOTICE_NAME . ' 进入新的周期'];
    }],
    'plan renewed' => [static function (User $user): array {
        $user->update(['money' => 20]);
        $old = noticeOrder($user);
        Cron::renewPlans();
        $new = Order::query()->where('user_id', $user->id)->where('id', '>', $old->id)->sole();

        return ['/user/order/' . $new->id . '/view', '查看订单', '自动续费 ' . NOTICE_NAME . '，金额 9.99 元'];
    }],
    'too little money to renew' => [static function (User $user): array {
        noticeOrder($user);
        Cron::renewPlans();

        return ['/user/money', '去充值', NOTICE_NAME . ' 时发现余额不足，需要 9.99 元'];
    }],
    'plan no longer sold' => [static function (User $user): array {
        $order = noticeOrder($user);
        Product::query()->where('id', $order->product_id)->delete();
        Cron::renewPlans();

        return ['/user/product', '选购套餐', NOTICE_NAME . ' 现在不能自动续费'];
    }],
    'traffic runs low' => [static function (User $user): array {
        $user->update(['class' => 1, 'transfer_enable' => 100, 'd' => 90]);
        Cron::sendPaidUserUsageLimitNotification();

        return ['/user/product', '前往商店', '剩余流量已经低于 20%'];
    }],
    'login from a new address' => [static function (User $user): array {
        (new LoginIp())->collectLoginIP('192.0.2.7', 0, $user->id);

        return ['/user/edit?tab=login_security#login_security', '修改密码', '192.0.2.7 地址登录了用户面板'];
    }],
    'subscription from a new address' => [static function (User $user): array {
        (new SubscribeLog())->add($user, 'clash', 'agent');

        return ['/user/edit?tab=use_safety#use_safety', '作废旧订阅', '192.0.2.7 地址订阅了新的节点'];
    }],
]);

$leads = function (Closure $notice): void {
    [$path, $button, $words] = noticeCase($notice, $this->reader);
    [$text, $label, $href, $address] = noticeSeen(($this->inMail)());

    expect([$label, $href, $address])->toBe([$button, $this->site . $path, $this->site . $path])
        ->and(noticeWords($text))->toContain(noticeWords($words));

    $this->reader->refresh()->update([
        'im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 2, 'class' => 0, 'traffic_notified' => 0,
        'expire_reminded_for' => null, 'money' => 0,
    ]);
    Order::query()->where('user_id', $this->reader->id)->delete();
    Node::query()->update(['online' => 0, 'type' => 0]);
    Paylist::query()->delete();
    LoginIp::query()->delete();
    SubscribeLog::query()->delete();
    [$path, $button, $words] = noticeCase($notice, $this->reader);
    [[$message, $formats]] = TelegramApiSpy::shown();
    $address = $this->site . $path;

    expect(TelegramApiSpy::$messages)->toHaveCount(1)
        ->and($message)->toContain($words)->toEndWith("\n\n" . $button . "：\n" . $address)
        ->and(substr_count($message, '://'))->toBe(1)
        ->and(array_values(array_filter($formats, static fn (array $format): bool => str_starts_with($format[0], 'text_link'))))
        ->toBe([['text_link ' . $address, $address]]);
};

function noticeCase(Closure $notice, User $reader): array
{
    $expected = [];
    noticeQuietly(static function () use ($notice, $reader, &$expected): void {
        $expected = $notice($reader);
    });

    return $expected;
}

it('leads the admin to the place', function (Closure $notice) use ($leads) {
    $this->reader->update(['is_admin' => 1]);
    $this->site = 'https://other.example';
    $leads->call($this, $notice);
})->with('notices to admins');

it('leads the user to the place', $leads)->with('notices to users');

it('tells of a new address only when someone got in from there', function () {
    $told = function (int $type): int {
        (new LoginIp())->collectLoginIP('192.0.2.7', $type, $this->reader->id);

        return EmailQueue::query()->where('to_email', $this->reader->email)->count();
    };

    expect([$told(1), $told(1), $told(0), $told(0), $told(1)])->toBe([0, 0, 1, 1, 1])
        ->and(LoginIp::query()->where('userid', $this->reader->id)->count())->toBe(5);
});

it('leads to a part of the page that is there', function (string $theme, string $part) {
    $this->reader->update(['theme' => $theme]);
    $this->reader->isLogin = true;
    $GLOBALS['user'] = $this->reader;
    View::$beginTime = microtime(true);
    $page = Dom\HTMLDocument::createFromString((string) $this->get('/user/edit?tab=use_safety')->getBody(), LIBXML_NOERROR);

    expect($page->querySelector(sprintf($part, 'login_security') . ' [hx-post="/user/edit/password"]'))->not->toBeNull()
        ->and($page->querySelector(sprintf($part, 'use_safety') . ' [hx-post="/user/edit/subscription_reset"]'))->not->toBeNull();
})->with([['tabler', '#%s'], ['material', '[data-tab="%s"]']]);

it('says the same in mails and chats', function () {
    $html = htmlspecialchars(NOTICE_NAME) . '<br><b>x</b>';
    $link = new NoticeLink(NOTICE_SITE . '/a?b=1&c="2"', NOTICE_NAME);
    $chat = User::find(paymentUser('0')->id);
    $chat->update(['im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 2]);
    Notification::notifyAllUser('title', $html, link: $link);
    [$text, $label, $href, $address] = noticeSeen(($this->inMail)());
    [[$message]] = TelegramApiSpy::shown();

    expect([$label, $href, $address])->toBe([NOTICE_NAME, $link->url, $link->url])
        ->and(noticeWords($message))->toBe(noticeWords($text . $label . '：' . 'https://panel.example/a?b=1&c="2"'));
});

it('mails an announcement with the page of all', function () {
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
    $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'true', 'email_notify_class' => 0, 'content' => '<p>news</p>']);
    $html = ($this->inMail)();

    expect($html)->toContain('<p>news</p>')
        ->and(array_slice(noticeSeen(str_replace('<p>news</p>', '', $html)), 1))
        ->toBe(['查看公告', NOTICE_SITE . '/user/announcement', NOTICE_SITE . '/user/announcement']);
});

it('leads from the daily report to the traffic', function () {
    Ann::query()->delete();
    $this->reader->update(['daily_mail_enable' => 1, 'user_name' => NOTICE_NAME, 'transfer_enable' => Tools::gbToB(10)]);
    noticeQuietly(Cron::sendDailyTrafficReport(...));
    [$text, $label, $href, $address] = noticeSeen(($this->inMail)());

    expect($text)->toContain(NOTICE_NAME)->toContain('总流量: 10GB')
        ->and([$label, $href, $address])->toBe(['查看流量', NOTICE_SITE . '/user', NOTICE_SITE . '/user']);

    $this->reader->update(['daily_mail_enable' => 2, 'im_type' => ImType::Telegram->value, 'im_value' => '42']);
    noticeQuietly(Cron::sendDailyTrafficReport(...));
    [[$message]] = TelegramApiSpy::shown();

    expect($message)->toBe(date('Y-m-d') . " 流量使用报告\n\n流量总计：10GB\n已用流量：0B\n剩余流量：10GB\n今日使用：0B\n\n查看流量：\n" . NOTICE_SITE . '/user');
});

it('sends the admins to what is wrong with the site', function (Closure $breaks, Closure $check, string $path, string $button) {
    $this->reader->update(['is_admin' => 1, 'im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 1]);
    $breaks();
    $check();
    [[$message]] = TelegramApiSpy::shown();

    expect($message)->toStartWith('Site：')->toEndWith("。\n\n" . $button . "：\nhttps://other.example" . $path);
})->with([
    'cron' => [static fn () => App\Models\ScheduledJob::query()->updateOrCreate(
        ['name' => 'email_queue'],
        ['started_at_s' => time() - 300, 'succeeded_at_s' => time() - 2000, 'error' => 'no room']
    ), Health::cronStarted(...), '/admin/system', '查看系统状态'],
    'mail' => [static function (): void {
        Config::set('mail_failures', 3);
        Config::set('mail_failing_since', time() - 700);
    }, Health::cronFinished(...), '/admin/syslog', '查看系统日志'],
]);

it('has a button for a new password', function () {
    $lab = new MailLab();
    $port = $lab->serve(['type' => 'smtp', 'content' => true]);

    try {
        foreach (MailLab::job('smtp', $port)['config'] as $item => $value) {
            Config::set($item, $value);
        }

        Password::sendResetEmail($this->reader->email);
        [, $content] = $lab->events($port);
    } finally {
        $lab->close();
    }

    [, $body] = explode("\n\n", base64_decode(substr($content, 8)), 2);
    [$text, $label, $href, $address] = noticeSeen($body);

    expect($text)->toContain('申请了密码重置')
        ->and($label)->toBe('重置密码')
        ->and($href)->toMatch('~^https://panel\.example/password/token/\w{64}$~')
        ->and($address)->toBe($href);
});

it('tells someone whose account is gone without a page to go to', function () {
    Config::set('idle_account_days', 30);
    User::query()->where('id', '!=', $this->reader->id)->update(['is_admin' => 1]);
    $this->reader->update(['last_use_time' => 0, 'reg_date' => '2020-01-01 00:00:00', 'class' => 0]);
    noticeQuietly(static fn () => IdleAccounts::delete(new DateTimeImmutable()));
    $page = Dom\HTMLDocument::createFromString(($this->inMail)(), LIBXML_NOERROR);

    expect(trim($page->querySelector('.midText')->textContent))->toBe('你好，你的账号已经 30 天没有使用，已被删除。')
        ->and($page->querySelectorAll('.midText ~ *')->length)->toBe(0);
});

it('sends what an earlier version has put into the queue', function (string $template) {
    $left = ['user' => $this->reader, 'title' => 'title', 'text' => 'see <a href="https://panel.example/user/product">shop</a>'];
    $left += array_fill_keys(['enable_traffic', 'used_traffic', 'unused_traffic', 'lastday_traffic'], '1GB');
    (new EmailQueue())->add($this->reader->email, 'subject', $template, $left);
    $html = ($this->inMail)();

    expect($html)->toContain($left['text'])
        ->and(substr_count($html, NOTICE_SITE . '/user/product'))->toBe(1);
})->with(['warn.tpl', 'finance.tpl', 'traffic_report.tpl']);

it('shows the address in a template that a site has kept', function () {
    $kept = BASE_PATH . '/resources/email/kept-' . bin2hex(random_bytes(4)) . '.tpl';
    file_put_contents($kept, '<html><body><p>{$text}</p></body></html>');

    try {
        Notification::notifyUser($this->reader, 'title', 'text', basename($kept), NoticeLink::to('/user/product', NOTICE_NAME));
        $html = ($this->inMail)();
        Notification::notifyUser($this->reader, 'title', 'text', basename($kept));
        $without = ($this->inMail)();
    } finally {
        unlink($kept);
    }

    $page = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect($page->querySelector('a')->getAttribute('href'))->toBe(NOTICE_SITE . '/user/product')
        ->and($page->body->textContent)->toBe('text' . NOTICE_NAME . NOTICE_SITE . '/user/product')
        ->and($without)->toBe('<html><body><p>text</p></body></html>');
});

it('tells the income of a busy day in full by mail and as far as it goes in a chat', function () {
    $end = new DateTimeImmutable('today');
    $payer = noticeAsker();
    $chat = User::find(paymentUser('0')->id);
    $chat->update(['is_admin' => 1, 'im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 2]);
    $this->reader->update(['is_admin' => 1]);

    foreach (range(1, 300) as $total) {
        Paylist::query()->insert(['userid' => $payer->id, 'total' => $total, 'status' => 1, 'tradeno' => bin2hex(random_bytes(8)), 'datetime' => $end->getTimestamp() - 60]);
    }

    noticeQuietly(static fn () => Cron::sendDailyFinanceMail($end));
    $mail = ($this->inMail)();
    [[$message]] = TelegramApiSpy::shown();
    $shown = substr_count($message, NOTICE_NAME);

    expect(substr_count($mail, htmlspecialchars(NOTICE_NAME)))->toBe(300)
        ->and(strpos($mail, '昨日总收入笔数：300'))->toBeLessThan(strpos($mail, '<table'))
        ->and($message)->toMatch('/^昨日总收入笔数：300\n昨日总收入金额：45150(\.0+)?\n\n金额 \| 用户ID/')
        ->and($shown)->toBeGreaterThan(30)->toBeLessThan(300)
        ->and($message)->toEndWith("\n……还有 " . (300 - $shown) . " 笔没列\n\n查看网关记录：\nhttps://other.example/admin/gateway");
});

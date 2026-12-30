<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Node;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;
use App\Services\IM\ImType;
use App\Services\Notification;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Tests\Fixtures\MailLab;
use Tests\Fixtures\TelegramApiSpy;

require_once __DIR__ . '/../../app/predefine.php';

beforeEach(function () {
    TelegramApiSpy::install();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    $this->env = $_ENV;
    $_ENV['baseUrl'] = 'https://panel.example';
    unset($_ENV['mailUrl']);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = User::find(paymentUser('0')->id);
    $this->user->update(['im_type' => ImType::Telegram->value, 'im_value' => '42', 'contact_method' => 2]);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('sends a link as a link', function () {
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
    $ticket = (new Ticket())->create([
        'title' => 'title', 'content' => '[]', 'userid' => $this->user->id, 'datetime' => time(), 'status' => 'open_wait_admin', 'type' => 'howto',
    ]);
    $this->post('/admin/ticket/' . $ticket->id, ['comment' => 'answer']);
    [[$text, $formats]] = TelegramApiSpy::shown();

    $address = 'https://panel.example/user/ticket/' . $ticket->id . '/view';

    expect($text)->toBe('你好，有人回复了工单 #' . $ticket->id . "，请你查看。\n\n查看工单：\n" . $address)
        ->and($formats)->toBe([['text_link ' . $address, $address]]);
});

it('keeps the name of a node as it is', function () {
    $name = '<HK>_01 &amp; *a*';
    $this->user->update(['is_admin' => 1]);
    $mailed = User::find(paymentUser('0')->id);
    $mailed->update(['is_admin' => 1]);
    Node::query()->update(['online' => 0]);
    $node = nodeApiNode(14, [], ['name' => $name, 'type' => 1, 'online' => 1, 'node_heartbeat' => time() - 86400]);
    ob_start();
    Cron::detectNodeOffline();
    ob_end_clean();
    $mail = (new EmailQueue())->where('to_email', $mailed->email)->sole();
    $address = 'https://panel.example/admin/node/' . $node->id . '/edit';

    expect(TelegramApiSpy::shown())->toBe([[
        '管理员你好，系统发现节点 ' . $name . " 掉线了，请你及时处理。\n\n查看节点：\n" . $address,
        [['text_link ' . $address, $address]],
    ]])
        ->and(json_decode($mail->array, true)['text'])->toContain(htmlspecialchars($name));
});

it('tells the other admins when some cannot be told', function () {
    User::query()->update(['is_admin' => 0]);
    $this->user->update(['is_admin' => 1]);
    User::find(paymentUser('0')->id)->update(['is_admin' => 1, 'im_type' => ImType::Telegram->value, 'im_value' => '43', 'contact_method' => 2]);
    $mailed = User::find(paymentUser('0')->id);
    $mailed->update(['is_admin' => 1]);
    TelegramApiSpy::$reachable = false;

    expect(static fn () => Notification::notifyAdmin('title', 'text'))->toThrow(TelegramSDKException::class, 'cURL error 28')
        ->and(TelegramApiSpy::$calls)->toBe(['sendMessage', 'sendMessage'])
        ->and((new EmailQueue())->where('to_email', $mailed->email)->count())->toBe(1);
});

it('tries the other groups when one cannot be told', function (string $send) {
    foreach (['enable_telegram_group_notify', 'enable_discord_channel_notify', 'enable_slack_channel_notify'] as $item) {
        Config::set($item, 1);
    }

    TelegramApiSpy::$reachable = false;
    $proxies = [getenv('HTTPS_PROXY'), getenv('NO_PROXY')];
    $lab = new MailLab();
    $port = $lab->serve(['type' => 'http']);
    putenv('HTTPS_PROXY=http://127.0.0.1:' . $port);
    putenv('NO_PROXY');

    try {
        expect(static fn () => Notification::$send('text'))->toThrow(TelegramSDKException::class, 'cURL error 28')
            ->and(array_count_values($lab->events($port))['connection'] ?? 0)->toBe(2);
    } finally {
        putenv($proxies[0] === false ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $proxies[0]);
        putenv($proxies[1] === false ? 'NO_PROXY' : 'NO_PROXY=' . $proxies[1]);
        $lab->close();
    }
})->with(['notifyUserGroup', 'notifyUserGroupHtml']);

<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\EmailQueue;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->env = $_ENV;
    $_ENV['mailUrl'] = 'https://mail.example';
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('mails an announcement only once it is published', function (string $status, bool $mailed) {
    $address = paymentUser('0')->email;

    $this->post('/admin/announcement', [
        'status' => $status,
        'sort' => '0',
        'email_notify_class' => '0',
        'email_notify' => 'true',
        'content' => 'news',
    ]);

    expect((new EmailQueue())->where('to_email', $address)->exists())->toBe($mailed);
})->with([
    'draft' => ['0', false],
    'published' => ['1', true],
    'pinned' => ['2', true],
]);

it('mails an announcement to the active users of the class', function () {
    [$member, $visitor, $banned] = [paymentUser('0'), paymentUser('0'), paymentUser('0')];
    $member->update(['class' => 2]);
    $visitor->update(['class' => 1]);
    $banned->update(['class' => 2, 'account_standing' => 'banned_manual']);

    $answer = $this->post('/admin/announcement', [
        'status' => 1, 'sort' => 0, 'email_notify' => 'true', 'email_notify_class' => 2, 'content' => '<p>news</p>',
    ]);
    $mails = EmailQueue::query()->whereIn('to_email', [$member->email, $visitor->email, $banned->email])->get();

    expect(json_decode((string) $answer->getBody(), true)['ret'])->toBe(1)
        ->and($mails->pluck('to_email')->all())->toBe([$member->email])
        ->and($mails[0]->template)->toBe('warn.tpl')
        ->and(json_decode($mails[0]->array)->text)->toBe('<p>news</p>')
        ->and(json_decode($mails[0]->array)->user->id)->toBe($member->id);
});

it('mails links and pictures of the site with the address of the site', function (string $html, string $mailed) {
    $member = paymentUser('0');
    $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'true', 'email_notify_class' => 0, 'content' => $html]);
    $mail = EmailQueue::query()->where('to_email', $member->email)->sole();
    $mail->delete();
    Ann::query()->where('content', '!=', $html)->delete();
    User::query()->update(['daily_mail_enable' => 0]);
    $member->update(['daily_mail_enable' => 1]);
    ob_start();
    Cron::sendDailyTrafficReport();
    ob_end_clean();

    expect(json_decode($mail->array)->text)->toBe($mailed)
        ->and(json_decode(EmailQueue::query()->where('to_email', $member->email)->sole()->array)->text)->toContain('<br><br>' . $mailed . '<br><br>')
        ->and(Ann::query()->latest('id')->value('content'))->toBe($html);
})->with([
    'from the page for a new one' => ['<p><a href="../../user/product?a=1&amp;b=2#c">商店</a></p>', '<p><a href="https://mail.example/user/product?a=1&amp;b=2#c">商店</a></p>'],
    'from the page of one' => ['<p><a href="../../../user/product">商店</a><img src="../../../local/a.png" alt=""></p>', '<p><a href="https://mail.example/user/product">商店</a><img src="https://mail.example/local/a.png" alt=""></p>'],
    'from the root' => ['<p><a href="/user">a</a> <img src="//cdn.example/a.png"></p>', '<p><a href="https://mail.example/user">a</a> <img src="https://cdn.example/a.png"></p>'],
    'nothing to change' => [
        "<P>5 < 6<br/><a href='https://a.example/x'>x</a> <a href=\"mailto:a@example.com\">y</a> <a href=\"#z\">z</a> <img src=\"data:image/png;base64,AA/+\">",
        "<P>5 < 6<br/><a href='https://a.example/x'>x</a> <a href=\"mailto:a@example.com\">y</a> <a href=\"#z\">z</a> <img src=\"data:image/png;base64,AA/+\">",
    ],
]);

it('mails a big announcement to everyone', function () {
    $users = array_map(static fn (): string => paymentUser('0')->email, range(1, 10));
    $content = '<img src="data:image/png;base64,' . str_repeat('A', 2000000) . '">';
    $answer = $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'true', 'email_notify_class' => 0, 'content' => $content]);

    expect(json_decode((string) $answer->getBody(), true)['ret'])->toBe(1)
        ->and(json_encode(DB::connection()->getQueryLog()))->not->toContain('AAAA')
        ->and(EmailQueue::query()->whereIn('to_email', $users)->pluck('to_email')->sort()->values()->all())->toBe(collect($users)->sort()->values()->all());
});

it('says that an announcement is too big for the database', function () {
    if (DB::statementLimit() === PHP_INT_MAX) {
        $this->markTestSkipped('this database takes all');
    }

    $member = paymentUser('0');
    User::query()->where('id', '!=', $member->id)->update(['class' => -1]);
    $send = fn (string $method, string $path, int $length, string $mail): array => json_decode((string) $this->json($method, $path, [
        'status' => 1, 'sort' => 0, 'email_notify' => $mail, 'email_notify_class' => 0, 'content' => str_repeat('a', $length),
    ])->getBody(), true);
    $most = DB::statementLimit();
    $count = Ann::query()->count();
    $refusal = ['ret' => 0, 'msg' => '内容太大，没有保存。请缩小图片，或换成图片链接'];

    expect($send('POST', '/admin/announcement', $most, 'true'))->toBe($refusal)
        ->and($send('POST', '/admin/announcement', $most, 'false'))->toBe($refusal)
        ->and(Ann::query()->count())->toBe($count)
        ->and($send('POST', '/admin/announcement', $most - 1000, 'true')['ret'])->toBe(1)
        ->and(EmailQueue::query()->where('to_email', $member->email)->sole()->hold(time()))->toBeTrue()
        ->and($send('PUT', '/admin/announcement/' . Ann::query()->max('id'), $most, 'false'))->toBe($refusal);
});

it('saves an announcement only together with all of its mails', function () {
    $users = array_map(static fn (): string => paymentUser('0')->email, range(1, 3));
    $count = Ann::query()->count();
    $inserts = 0;
    $insert = 'insert into ' . DB::connection()->getQueryGrammar()->wrapTable('email_queue');
    DB::connection()->beforeExecuting(static function (string $query) use ($insert, &$inserts): void {
        if (str_starts_with($query, $insert) && ++$inserts === 2) {
            throw new RuntimeException('no room');
        }
    });
    $content = str_repeat('a', 2000000);

    $answer = $this->post('/admin/announcement', ['status' => 1, 'sort' => 0, 'email_notify' => 'true', 'email_notify_class' => 0, 'content' => $content]);

    expect($inserts)->toBe(2)
        ->and($answer->getStatusCode())->toBe(500)
        ->and(Ann::query()->count())->toBe($count)
        ->and(EmailQueue::query()->whereIn('to_email', $users)->exists())->toBeFalse();
});

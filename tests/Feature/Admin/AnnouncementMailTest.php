<?php

declare(strict_types=1);

use App\Models\EmailQueue;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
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

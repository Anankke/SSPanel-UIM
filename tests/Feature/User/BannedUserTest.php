<?php

declare(strict_types=1);

use App\Models\EmailQueue;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->signIn = static function (int $id, string $theme = 'tabler'): void {
        $GLOBALS['user'] = User::find($id);
        $GLOBALS['user']->isLogin = true;
        $GLOBALS['user']->theme = $theme;
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('shows a banned user nothing but why', function (string $theme, Closure $ban, string $told) {
    $id = paymentUser('0')->id;
    $ban($id);
    ($this->signIn)($id, $theme);

    expect($this->get('/user/money')->getHeaderLine('Location'))->toBe('/user/banned')
        ->and((string) $this->get('/user/banned')->getBody())->toContain($told)->not->toContain('DetectBan');
})->with(['tabler', 'material'])->with([
    'by an administrator' => [fn (int $id) => AccountStanding::ban($id, 'too many devices'), 'too many devices'],
    'by the audit' => [
        fn (int $id) => User::where('id', $id)->update([
            'account_standing' => 'banned_detect',
            'banned_reason' => 'DetectBan',
        ]),
        '你的账户因为触发审计规则而被系统自动封禁',
    ],
]);

it('mails an announcement to users who are not banned', function () {
    [$admin, $banned, $free] = [paymentUser('0'), paymentUser('0'), paymentUser('0')];
    User::where('id', $admin->id)->update(['is_admin' => 1]);
    User::where('id', $banned->id)->update(['account_standing' => 'banned_manual']);
    ($this->signIn)($admin->id);

    $response = $this->post('/admin/announcement', [
        'status' => '1',
        'sort' => '0',
        'email_notify_class' => '0',
        'email_notify' => 'true',
        'content' => 'news',
    ]);

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(1)
        ->and(EmailQueue::query()->pluck('to_email')->all())->toContain($free->email)->not->toContain($banned->email);
});

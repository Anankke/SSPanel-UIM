<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Payback;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Models\Withdrawal;
use App\Services\DB;
use App\Services\Reward;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    Config::set('withdraw_min', 10);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->member = function (string $commission, array $fields = []): User {
        $user = paymentUser('5');
        $user->fill(['commission' => $commission, ...$fields])->save();

        return $user;
    };
    $this->as = function (User $user, bool $admin = false, string $theme = 'tabler'): void {
        $user = User::find($user->id);
        $user->isLogin = true;
        $user->is_admin = (int) $admin;
        $user->theme = $theme;
        $GLOBALS['user'] = $user;
    };
    $this->msg = function (string $path, array $body = []): string {
        $response = $this->post($path, $body);

        return $response->hasHeader('HX-Refresh') ? 'done' : json_decode((string) $response->getBody(), true)['msg'];
    };
    $this->withdraw = fn (string $amount, string $account = 'a@example.com', string $method = 'USDT'): string => ($this->msg)(
        '/user/invite/withdraw',
        ['amount' => $amount, 'method' => $method, 'account' => $account]
    );
    $this->purses = fn (User $user): array => [$user->fresh()->money, $user->fresh()->commission];
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('puts rewards into the commission when it can be withdrawn, and into the balance when not', function (int $minimum, array $purses, string $purse) {
    Config::set('withdraw_min', $minimum);
    Config::set('invite_reward_rate', '0.2');
    $inviter = ($this->member)('1');
    Reward::issuePaybackReward(paymentUser('0')->id, $inviter->id, 50, 7);

    expect(($this->purses)($inviter))->toBe($purses)
        ->and(UserMoneyLog::query()->where('user_id', $inviter->id)->sole()->only(['purse', 'before', 'after', 'amount']))
        ->toMatchArray(['purse' => $purse, 'amount' => '10.00']);
})->with([[10, [5.0, '11.00'], 'commission'], [0, [15.0, '1.00'], 'money']]);

it('gives an inviter his own rate, as often as he gets it', function (array $fields, array $site, string $commission) {
    foreach (['invite_reward_rate' => '0.1', 'invite_reward_mode' => 'reward_count', 'invite_reward_count_limit' => '1', ...$site] as $item => $value) {
        Config::set($item, $value);
    }

    $inviter = ($this->member)('0', $fields);
    $payer = paymentUser('0');
    Reward::issuePaybackReward($payer->id, $inviter->id, '50.00', 7);
    Reward::issuePaybackReward($payer->id, $inviter->id, '8.49', 8);
    Reward::issuePaybackReward($payer->id, $inviter->id, '0.01', 9);

    expect($inviter->fresh()->commission)->toBe($commission)
        ->and(Payback::query()->where('ref_by', $inviter->id)->where('ref_get', '<=', 0)->exists())->toBeFalse();
})->with([
    'that of the site' => [[], [], '5.00'],
    'a rate' => [['commission_rate' => '7.50'], [], '3.75'],
    'for every order' => [['commission_type' => 1], [], '5.85'],
    'both' => [['commission_rate' => '20', 'commission_type' => 1], [], '11.70'],
    'for the first order' => [['commission_type' => 2], ['invite_reward_count_limit' => '5'], '5.00'],
    'for every order where the site has a limit of money' => [['commission_type' => 1], ['invite_reward_mode' => 'reward_total', 'invite_reward_total_limit' => '1'], '5.85'],
    'nothing where the site gives nothing' => [[], ['invite_reward_rate' => '0'], '0.00'],
]);

it('tells an inviter his own rate', function (string $theme) {
    Config::set('invite_reward_rate', '0.1');
    ($this->as)(($this->member)('0', ['commission_rate' => '7.50']), theme: $theme);

    expect((string) $this->get('/user/invite')->getBody())->toContain('<code>7.5%</code>');
})->with(['tabler', 'material']);

it('turns no more into balance than there is', function (int $minimum) {
    Config::set('withdraw_min', $minimum);
    $user = ($this->member)('20.50');
    ($this->as)($user);
    $transfer = fn (string $amount): string => ($this->msg)('/user/invite/transfer', ['amount' => $amount]);

    foreach (['20.51', '999999999'] as $amount) {
        expect($transfer($amount))->toBe('佣金不够');
    }

    foreach (['', '0', '-5', '0.001', '1e1', 'abc'] as $amount) {
        expect($transfer($amount))->toStartWith('金额要大于 0');
    }

    expect(($this->purses)($user))->toBe([5.0, '20.50'])
        ->and($transfer('20.5'))->toBe('done')
        ->and($transfer('0.01'))->toBe('佣金不够')
        ->and(($this->purses)($user))->toBe([25.5, '0.00'])
        ->and(UserMoneyLog::query()->where('user_id', $user->id)->orderBy('id')->pluck('amount', 'purse')->all())
        ->toBe(['commission' => '-20.50', 'money' => '20.50']);
})->with([10, 0]);

it('takes what is asked for at once and gives it back when it is rejected', function () {
    $user = ($this->member)('30');
    ($this->as)($user);

    expect(($this->withdraw)('12.5'))->toBe('done')
        ->and(($this->purses)($user))->toBe([5.0, '17.50'])
        ->and(($this->withdraw)('12.5'))->toBe('你还有一笔提现没处理完');

    $asked = Withdrawal::query()->where('user_id', $user->id)->sole();
    ($this->as)($user, true);

    expect(($this->msg)('/admin/withdrawal/' . $asked->id . '/reject', ['reason' => ' ']))->toBe('请填写退回的原因')
        ->and(($this->msg)('/admin/withdrawal/' . $asked->id . '/reject', ['reason' => '账号 <不对>']))->toBe('已退回')
        ->and(($this->purses)($user))->toBe([5.0, '30.00'])
        ->and($asked->fresh()->only(['status', 'note']))->toBe(['status' => 'rejected', 'note' => '账号 <不对>'])
        ->and(EmailQueue::query()->where('to_email', $user->email)->sole()->array)->toContain('12.50')
        ->and(($this->msg)('/admin/withdrawal/' . $asked->id . '/reject', ['reason' => 'again']))->toContain('已经处理过了')
        ->and(($this->msg)('/admin/withdrawal/' . $asked->id . '/pay'))->toContain('已经处理过了')
        ->and(($this->purses)($user))->toBe([5.0, '30.00']);

    ($this->as)($user);
    expect(($this->withdraw)('10'))->toBe('done');
});

it('does not give back what was paid', function () {
    $user = ($this->member)('30');
    ($this->as)($user);
    ($this->withdraw)('30');
    $asked = Withdrawal::query()->where('user_id', $user->id)->sole();
    ($this->as)($user, true);

    expect(($this->msg)('/admin/withdrawal/' . $asked->id . '/pay'))->toBe('已记为打款')
        ->and(($this->msg)('/admin/withdrawal/' . $asked->id . '/reject', ['reason' => 'no']))->toContain('已经处理过了')
        ->and($asked->fresh()->status)->toBe('paid')
        ->and(($this->purses)($user))->toBe([5.0, '0.00']);
});

it('refuses to withdraw', function (string $amount, string $account, string $method, array $user, int $minimum, string $why) {
    Config::set('withdraw_min', $minimum);
    $user = ($this->member)('30', $user);
    ($this->as)($user);

    expect(($this->withdraw)($amount, $account, $method))->toContain($why)
        ->and(($this->purses)($user))->toBe([5.0, '30.00'])
        ->and(Withdrawal::query()->where('user_id', $user->id)->exists())->toBeFalse();
})->with([
    'less than the minimum' => ['9.99', 'a', 'USDT', [], 10, '满 10 元才能提现'],
    'more than there is' => ['30.01', 'a', 'USDT', [], 10, '佣金不够'],
    'below nothing' => ['-10', 'a', 'USDT', [], 10, '才能提现'],
    'in a way that the site does not have' => ['10', 'a', 'Cash', [], 10, '提现方式'],
    'to nowhere' => ['10', ' ', 'USDT', [], 10, '收款账号'],
    'from a restricted account' => ['10', 'a', 'USDT', ['is_shadow_banned' => 1], 10, '暂时不能用'],
    'when the site does not pay out' => ['10', 'a', 'USDT', [], 0, '不能提现'],
]);

it('shows the commission apart from the balance', function (string $theme) {
    $user = ($this->member)('30');
    ($this->as)($user, false, $theme);
    ($this->withdraw)('12', '<b>account</b>');
    ($this->msg)('/user/invite/transfer', ['amount' => '3']);
    ($this->as)($user, false, $theme);
    $invite = (string) $this->get('/user/invite')->getBody();
    $log = (string) $this->get('/user/money')->getBody();

    expect($invite)->toContain('15.00')->toContain('&lt;b&gt;account&lt;/b&gt;')->toContain('待处理')->toContain('/user/invite/transfer')
        ->not->toContain('/user/invite/withdraw')
        ->and($log)->toContain('佣金转入')->not->toContain('申请提现')->not->toContain('转入余额');
})->with(['tabler', 'material']);

it('leaves the page as it was on a site that does not pay out', function (string $theme) {
    Config::set('withdraw_min', 0);
    ($this->as)(($this->member)('0'), false, $theme);
    expect((string) $this->get('/user/invite')->getBody())->toContain('返利')->not->toContain('佣金')->not->toContain('提现');

    ($this->as)(($this->member)('1'), false, $theme);
    expect((string) $this->get('/user/invite')->getBody())->toContain('/user/invite/transfer')->not->toContain('/user/invite/withdraw');
})->with(['tabler', 'material']);

it('lists for the administrator who wants what, and where the rewards came from', function (string $theme) {
    $user = ($this->member)('30');
    ($this->as)($user);
    ($this->withdraw)('12', 'where-to');
    (new Payback())->add(10, 1, $user->id, 2.5, 7);
    (new Payback())->add(10, 1, $user->id + 1, 3.5, 8);
    ($this->as)($user, true, $theme);
    $list = fn (string $path, string $search): array => json_decode((string) $this->post($path, [
        'draw' => 1, 'start' => 0, 'length' => 10, 'search' => ['value' => $search],
    ])->getBody(), true);
    $rows = $list('/admin/withdrawal/ajax', '待处理')['withdrawals']['data'];

    expect((string) $this->get('/admin/withdrawal')->getBody())->toContain('退回提现申请')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['user_id' => $user->id, 'amount' => '12.00', 'method' => 'USDT', 'account' => 'where-to', 'status' => '待处理'])
        ->and($rows[0]['op'])->toContain('/admin/payback?ref_by=' . $user->id)
        ->and((string) $this->get('/admin/payback?ref_by=' . $user->id)->getBody())->toContain('/admin/payback/ajax?ref_by=' . $user->id)
        ->and(array_column($list('/admin/payback/ajax?ref_by=' . $user->id, '')['paybacks']['data'], 'ref_get'))->toEqual([2.5])
        ->and(array_column($list('/admin/money/ajax', '佣金')['money_logs']['data'], 'purse'))->toBe(['佣金'])
        ->and((string) $this->get('/admin/user/' . $user->id . '/edit')->getBody())->toContain('18.00')->toContain('commission_adjust')
        ->and((string) $this->get('/admin/setting/ref')->getBody())->toContain("支付宝\nUSDT");
})->with(['tabler', 'material']);

it('changes both when the administrator does, or none', function () {
    $user = ($this->member)('30');
    ($this->as)($user, true);
    $save = fn (array $fields): string => json_decode((string) $this->put('/admin/user/' . $user->id, $fields)->getBody(), true)['msg'];

    expect($save(['money_adjust' => '7', 'commission_adjust' => '-30.01']))->toBe('佣金不足，无法扣除')
        ->and(($this->purses)($user))->toBe([5.0, '30.00'])
        ->and($save(['money_adjust' => '7', 'commission_adjust' => '-10', 'commission_remark' => '线下付过']))->toBe('修改成功')
        ->and(($this->purses)($user))->toBe([12.0, '20.00'])
        ->and(UserMoneyLog::query()->where('user_id', $user->id)->orderBy('id')->pluck('remark', 'purse')->all())
        ->toBe(['money' => '管理员添加余额', 'commission' => '线下付过']);
});

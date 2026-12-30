<?php

declare(strict_types=1);

use App\Services\Import\ImportRefused;
use App\Services\Import\OldDatabase;
use App\Services\Import\OldOpening;
use App\Services\Import\OldTemplates;
use App\Services\Import\V2board;
use App\Services\Purchase\Period;
use App\Utils\Hash;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\OldV2board;

const OLD_NOW = '2026-12-25 12:00:00';

function oldSite(OldV2board $old, array $config = []): V2board
{
    return new V2board($old->db, $config + ['email_host' => 'smtp.example.com'], (int) strtotime(OLD_NOW));
}

function oldAccount(array $set = []): array
{
    return $set + ['email' => 'A@Example.com', 'password' => '$2y$10$hash', 'uuid' => 'ABC', 'token' => 'token', 'balance' => 0,
        'commission_balance' => 0, 'u' => 1, 'd' => 2, 'transfer_enable' => 3, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0, 'created_at' => 1700000000];
}

beforeEach(function () {
    $this->old = new OldV2board();
});

it('reads accounts with their money in yuan', function () {
    $this->old->add('v2_user', oldAccount(['balance' => 1050, 'commission_balance' => 5, 'telegram_id' => 9007199254740993]),
        oldAccount(['banned' => 1]));
    $this->old->add('v2_order', ['user_id' => 1, 'status' => 0, 'balance_amount' => 200], ['user_id' => 1, 'status' => 2, 'balance_amount' => 900]);
    [$first, $second] = iterator_to_array(oldSite($this->old)->users(), false);

    expect([$first->email, $first->uuid, $first->password_hash, $first->balance, $first->commission, $first->telegram_id])
        ->toBe(['a@example.com', 'abc', '$2y$10$hash', '12.50', '0.05', '9007199254740993'])
        ->and([$first->expires_at, $first->next_reset_at, $first->renews])->toBe([null, null, false])
        ->and($second->is_banned)->toBeTrue();
});

it('lets users sign in with the password that they have there', function (?string $algorithm, ?string $salt, string $hash) {
    $this->old->add('v2_user', oldAccount(['password' => $hash, 'password_algo' => $algorithm, 'password_salt' => $salt]));
    [$user] = iterator_to_array(oldSite($this->old)->users(), false);

    expect(Hash::checkPassword($user->password_hash, 'correct horse'))->toBeTrue()
        ->and(Hash::checkPassword($user->password_hash, 'wrong horse'))->toBeFalse();
})->with([
    [null, null, password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 4])],
    ['md5', null, md5('correct horse')],
    ['sha256', null, hash('sha256', 'correct horse')],
    ['md5salt', 'a:b', md5('correct horsea:b')],
    ['sha256salt', 'a:b', hash('sha256', 'correct horsea:b')],
]);

it('knows when the traffic of a user starts over next', function (?int $method, ?int $default, string $expires, ?string $next) {
    $this->old->add('v2_plan', ['reset_traffic_method' => $method]);
    $this->old->add('v2_user', oldAccount(['plan_id' => 1, 'group_id' => 1, 'expired_at' => strtotime($expires)]));
    [$user] = iterator_to_array(oldSite($this->old, ['reset_traffic_method' => $default])->users(), false);

    expect($user->next_reset_at === null ? null : date('Y-m-d H:i:s', $user->next_reset_at))->toBe($next);
})->with([
    'the first of the month' => [0, null, '2027-03-10 08:00:00', '2027-01-01 00:00:00'],
    'as the site says' => [null, 0, '2027-03-10 08:00:00', '2027-01-01 00:00:00'],
    'without a word from anybody' => [null, null, '2027-03-10 08:00:00', '2027-01-01 00:00:00'],
    'the day it ends, this month' => [1, null, '2027-03-28 08:00:00', '2026-12-28 00:00:00'],
    'the day it ends, today' => [1, null, '2027-03-25 08:00:00', '2027-01-25 00:00:00'],
    'the day it ends, next month' => [1, null, '2027-03-10 08:00:00', '2027-01-10 00:00:00'],
    'never' => [2, 0, '2027-03-10 08:00:00', null],
    'new year' => [3, null, '2028-03-10 08:00:00', '2027-01-01 00:00:00'],
    'the date it ends' => [4, null, '2028-03-10 08:00:00', '2027-03-10 00:00:00'],
    'the date it ends, later this year' => [4, null, '2027-12-30 08:00:00', '2026-12-30 00:00:00'],
    'after it has ended' => [0, null, '2026-12-01 08:00:00', null],
]);

it('takes the last day of a month that is too short', function () {
    $this->old->add('v2_plan', ['reset_traffic_method' => 1]);
    $this->old->add('v2_user', oldAccount(['plan_id' => 1, 'expired_at' => strtotime('2027-05-31')]));
    $site = new V2board($this->old->db, [], (int) strtotime('2027-02-03'));

    expect(date('Y-m-d', iterator_to_array($site->users(), false)[0]->next_reset_at))->toBe('2027-02-28');
});

it('reads plans with all they are sold for', function () {
    $this->old->add('v2_plan', [
        'group_id' => 2, 'name' => 'VIP', 'transfer_enable' => 200, 'show' => 1, 'renew' => 0, 'capacity_limit' => 3, 'reset_traffic_method' => 4,
        'month_price' => 1000, 'year_price' => 9999, 'onetime_price' => 0, 'reset_price' => 250,
        'content' => '<ul><li>流媒体&amp;AI</li><li> 5 台设备</li></ul>不限速<br>全球节点',
    ], ['name' => 'JSON', 'content' => '[{"feature":"流媒体","support":true},{"feature":"客服","support":false}]', 'reset_traffic_method' => 2, 'show' => 0, 'renew' => 1]);
    $this->old->add('v2_user', oldAccount(['plan_id' => 1, 'expired_at' => strtotime('2027-01-01')]), oldAccount(['plan_id' => 1]),
        oldAccount(['plan_id' => 1, 'expired_at' => strtotime('2026-01-01')]));
    [$vip, $other] = oldSite($this->old)->plans();

    expect(array_map(static fn (Period $period): array => [$period->days, $period->price], $vip->periods))->toBe([[30, '10.00'], [365, '99.99']])
        ->and([$vip->reset_price, $other->reset_price])->toBe(['2.50', null])
        ->and([$vip->lasting_price, $vip->stock, $vip->reset_days, $vip->is_sold, $vip->is_renewable])->toBe(['0.00', 1, 365, true, false])
        ->and($vip->description)->toBe("流媒体&AI\n5 台设备\n不限速\n全球节点")
        ->and([$other->description, $other->stock, $other->reset_days, $other->lasting_price])->toBe(["流媒体\n客服", -1, 0, null]);
});

it('reads plans in the order the shop lists them', function () {
    $this->old->add('v2_plan', ['name' => 'c', 'sort' => 3], ['name' => 'a', 'sort' => 1], ['name' => 'unsorted'], ['name' => 'b', 'sort' => 1]);

    expect(array_map(static fn ($plan): string => $plan->name, oldSite($this->old)->plans()))->toBe(['unsorted', 'a', 'b', 'c']);
});

it('reads paid orders only', function () {
    $this->old->add('v2_payment', ['name' => 'Alipay']);
    $this->old->add('v2_order',
        ['status' => 3, 'user_id' => 5, 'plan_id' => 1, 'period' => 'quarter_price', 'trade_no' => 'a', 'total_amount' => 300, 'balance_amount' => 200,
            'payment_id' => 1, 'paid_at' => 7, 'created_at' => 6],
        ['status' => 4, 'period' => 'onetime_price', 'trade_no' => 'b', 'total_amount' => 0, 'balance_amount' => 200, 'updated_at' => 9],
        ['status' => 0, 'period' => 'month_price', 'trade_no' => 'c'], ['status' => 2, 'period' => 'month_price', 'trade_no' => 'd'],
        ['status' => 3, 'period' => 'reset_price', 'trade_no' => 'e'], ['status' => 3, 'period' => 'deposit', 'trade_no' => 'f']);
    $orders = iterator_to_array(oldSite($this->old)->orders(), false);

    expect(array_map(static fn ($order): array => [$order->trade_no, $order->kind, $order->days, $order->price, $order->by_gateway, $order->gateway, $order->paid_at], $orders))
        ->toBe([['a', 'plan', 90, '5.00', '3.00', 'Alipay', 7], ['b', 'plan', 0, '2.00', '0.00', '', 9], ['e', 'reset', 0, '0.00', '0.00', '', 0], ['f', 'topup', 0, '0.00', '0.00', '', 0]]);
});

it('reads what is still to be done for paid orders', function () {
    $this->old->add('v2_plan', ['id' => 4]);
    $this->old->add('v2_order',
        ['status' => 1, 'type' => 3, 'plan_id' => 4, 'period' => 'month_price', 'trade_no' => 'a', 'surplus_amount' => 1500, 'refund_amount' => 500],
        ['status' => 1, 'type' => 2, 'plan_id' => 4, 'period' => 'month_price', 'trade_no' => 'b'],
        ['status' => 1, 'type' => 2, 'plan_id' => 4, 'period' => 'onetime_price', 'trade_no' => 'c'],
        ['status' => 1, 'type' => 9, 'plan_id' => 0, 'period' => 'deposit', 'trade_no' => 'd', 'total_amount' => 10000],
        ['status' => 3, 'type' => 3, 'plan_id' => 4, 'period' => 'month_price', 'trade_no' => 'e', 'refund_amount' => 500]);
    $site = oldSite($this->old, ['deposit_bounus' => ['50:5', '100:12.5', '200:50']]);

    expect(array_map(static fn ($order): ?OldOpening => $order->opening, iterator_to_array($site->orders(), false)))
        ->toEqual([new OldOpening('5.00'), new OldOpening(), new OldOpening('0.00'), new OldOpening(bonus: '12.50'), null])
        ->and($site->obstacles())->toBe([]);

    $this->old->add('v2_order', ['status' => 1, 'plan_id' => 9, 'period' => 'month_price', 'trade_no' => 'lost']);

    expect($site->obstacles())->toHaveCount(1)->and($site->obstacles()[0])->toContain('lost');
});

it('gives inviters what the old site had not paid yet', function (array $config, array $purses, int $left) {
    $this->old->add('v2_user', oldAccount(['balance' => 1, 'commission_balance' => 10]), oldAccount(['invite_user_id' => 1]), oldAccount(['invite_user_id' => 2]),
        oldAccount(['invite_user_id' => 3]));
    $order = ['user_id' => 4, 'invite_user_id' => 3, 'commission_balance' => 333, 'total_amount' => 3330, 'commission_status' => 0];
    $this->old->add('v2_order', $order + ['status' => 3, 'trade_no' => 'waits'], $order + ['status' => 1, 'trade_no' => 'opens'],
        ['commission_status' => 1, 'status' => 3, 'trade_no' => 'due', 'invite_user_id' => 9] + $order, ['commission_status' => 1, 'commission_balance' => 100, 'status' => 3, 'trade_no' => 'due'] + $order,
        $order + ['status' => 2, 'trade_no' => 'cancelled'], $order + ['status' => 4, 'trade_no' => 'replaced'],
        ['commission_status' => 2] + $order + ['status' => 3, 'trade_no' => 'paid'], ['commission_status' => 3] + $order + ['status' => 3, 'trade_no' => 'refused']);
    $site = oldSite($this->old, $config);

    expect(array_map(static fn ($user): array => [$user->balance, $user->commission], iterator_to_array($site->users(), false)))->toBe($purses)
        ->and(count(iterator_to_array($site->commissions(), false)))->toBe(count(array_unique(array_map(serialize(...), iterator_to_array($site->commissions(), false)))))
        ->and(array_sum($site->leftBehind()))->toBe($left);
})->with([
    'to one level' => [[], [['0.01', '0.10'], ['0.00', '0.00'], ['0.00', '7.66'], ['0.00', '0.00']], 0],
    'into the balance' => [['withdraw_close_enable' => 1], [['0.11', '0.00'], ['0.00', '0.00'], ['7.66', '0.00'], ['0.00', '0.00']], 0],
    'to three levels, rounded each time' => [
        ['commission_distribution_enable' => 1, 'commission_distribution_l1' => 50, 'commission_distribution_l2' => '30', 'commission_distribution_l3' => 10],
        [['0.01', '0.86'], ['0.00', '2.30'], ['0.00', '3.84'], ['0.00', '0.00']], 0,
    ],
    'past a level that gets nothing' => [
        ['commission_distribution_enable' => 1, 'commission_distribution_l2' => 100],
        [['0.01', '0.10'], ['0.00', '0.00'], ['0.00', '7.66'], ['0.00', '0.00']], 0,
    ],
    'only those that somebody has confirmed' => [['commission_auto_check_enable' => 0], [['0.01', '0.10'], ['0.00', '0.00'], ['0.00', '1.00'], ['0.00', '0.00']], 2],
]);

it('reads coupons and says what cannot be kept', function () {
    $now = (int) strtotime(OLD_NOW);
    $this->old->add('v2_coupon',
        ['code' => 'A', 'type' => 1, 'value' => 550, 'show' => 1, 'limit_plan_ids' => '["1","3"]', 'limit_use' => 4, 'started_at' => 1, 'ended_at' => 2],
        ['code' => 'B', 'type' => 2, 'value' => 15, 'show' => 0, 'limit_period' => '["month_price"]', 'started_at' => 1],
        ['code' => 'C', 'type' => 2, 'value' => 15, 'limit_period' => '["reset_price","yearly","two_year_price","onetime_price"]', 'started_at' => $now + 5],
        ['code' => 'D', 'type' => 2, 'value' => 15, 'limit_period' => '["reset_price"]']);
    [$a, $b, $c, $d] = oldSite($this->old)->coupons();

    expect([$a->value, $a->is_percentage, $a->plan_ids, $a->uses_left, $a->uses_per_user, $a->unfit])->toBe(['5.50', false, [1, 3], 4, null, ''])
        ->and([$b->value, $b->is_percentage, $b->is_enabled])->toBe(['15', true, false])
        ->and([$a->periods, $b->periods, $c->periods])->toBe([[], [30], [365, 730, 3650]])
        ->and([$b->unfit, $c->unfit, $c->starts_at])->toBe(['', '', $now + 5])
        ->and($d->unfit)->toContain('重置流量包');
});

it('keeps the unused invite codes, the one that was looked at most first', function () {
    $this->old->add('v2_invite_code', ['user_id' => 1, 'code' => 'few', 'status' => 0, 'pv' => 2], ['user_id' => 1, 'code' => 'most', 'status' => 0, 'pv' => 9],
        ['user_id' => 1, 'code' => 'used', 'status' => 1, 'pv' => 99], ['user_id' => 2, 'code' => 'other', 'status' => 0, 'pv' => 0]);

    expect(oldSite($this->old)->inviteCodes())->toEqual([1 => ['most', 'few'], 2 => ['other']]);
});

it('reads tickets and tells who has to answer', function () {
    $this->old->add('v2_ticket', ['user_id' => 7, 'subject' => 'a', 'status' => 0], ['user_id' => 7, 'subject' => 'b', 'status' => 1]);
    $this->old->add('v2_ticket_message', ['ticket_id' => 1, 'user_id' => 7, 'message' => 'q'], ['ticket_id' => 1, 'user_id' => 1, 'message' => 'a'],
        ['ticket_id' => 2, 'user_id' => 7, 'message' => 'q']);
    [$answered, $closed] = iterator_to_array(oldSite($this->old)->tickets(), false);

    expect([$answered->waits_for_admin, array_column($answered->messages, 'by_user')])->toBe([false, [true, false]])
        ->and([$closed->is_closed, $closed->waits_for_admin])->toBe([true, true]);
});

it('counts what stays behind', function () {
    $this->old->add('v2_payment', ['name' => 'Stripe']);
    $this->old->add('v2_knowledge', ['category' => 'c', 'title' => 't', 'body' => '{{siteName}} {{subscribeUrl}}'], ['category' => 'c', 'title' => 't', 'body' => '<a onclick="copy(\'x\')">x</a><a onclick = "window.jump(1)">y</a>'],
        ['category' => 'c', 'title' => 't', 'body' => '<a onclick="copy(1)">x</a><a onclick=" buy(1)">y</a>']);
    $reward = ['status' => 3, 'trade_no' => 'x', 'invite_user_id' => 1, 'commission_balance' => 5];
    $this->old->add('v2_order', $reward + ['commission_status' => 0], $reward + ['commission_status' => 1], $reward + ['commission_status' => 2]);
    $site = oldSite($this->old, ['commission_auto_check_enable' => 0]);

    expect(array_values($site->leftBehind()))->toBe([1, 1, 1])
        ->and($site->articles()[0]->html)->toBe('<p>{{siteName}} {{subscribeUrl}}</p>')
        ->and($site->articles()[0]->title)->toBe('【c】t');
});

it('reads what only the fork has', function () {
    $old = new OldV2board(['v2_user' => ['device_limit', 'auto_renewal'], 'v2_plan' => ['device_limit'],
        'v2_giftcard' => ['id', 'code', 'type', 'value', 'limit_use', 'started_at', 'ended_at', 'created_at']]);
    $old->add('v2_user', oldAccount(['device_limit' => 4, 'auto_renewal' => 1]));
    $old->add('v2_giftcard', ['code' => ' Card ', 'type' => 1, 'value' => 3000, 'limit_use' => 1, 'started_at' => 1, 'ended_at' => 1900000000],
        ['code' => 'half', 'type' => 1, 'value' => 3050, 'limit_use' => 1, 'started_at' => 1, 'ended_at' => 1900000000],
        ['code' => 'days', 'type' => 2, 'value' => 30, 'limit_use' => 1, 'started_at' => 1, 'ended_at' => 1900000000],
        ['code' => 'spent', 'type' => 1, 'value' => 3000, 'limit_use' => 0, 'started_at' => 1, 'ended_at' => 1900000000]);
    $site = oldSite($old);
    [$user] = iterator_to_array($site->users(), false);

    expect([$user->device_limit, $user->renews])->toBe([4, true])
        ->and(array_map(static fn ($card): array => [$card->code, $card->balance], $site->giftCards()))->toBe([['card', 30]])
        ->and(array_values($site->leftBehind()))->toBe([2]);
});

it('warns about what does not come along', function () {
    expect(oldSite($this->old)->warnings())->toBe([])
        ->and(oldSite($this->old, ['show_subscribe_method' => '2', 'recaptcha_enable' => 1, 'email_host' => null])->warnings())->toHaveCount(3);
});

it('lets the same addresses sign up', function (mixed $suffixes, string $list) {
    $config = ['email_whitelist_enable' => '1', 'email_whitelist_suffix' => $suffixes];

    expect(oldSite($this->old, $config)->settings())->toMatchArray(['mail_filter' => '1', 'mail_filter_list' => $list])
        ->and(oldSite($this->old, ['email_whitelist_enable' => 0] + $config)->settings())->not->toHaveKey('mail_filter')
        ->and(oldSite($this->old, ['email_gmail_limit_enable' => 1])->warnings())->toHaveCount(1);
})->with([
    [['QQ.com', ' example.com ', null], '["qq.com","example.com"]'],
    ['["qq.com"]', '["qq.com"]'],
    ['qq.com,163.com', '["qq.com","163.com"]'],
    [null, '["gmail.com","qq.com","163.com","yahoo.com","sina.com","126.com","outlook.com","yeah.net","foxmail.com"]'],
]);

it('sends mail through the same server', function (string $port, ?string $encryption, string $ssl) {
    $site = oldSite($this->old, ['app_name' => 'Fast', 'email_port' => $port, 'email_encryption' => $encryption, 'email_username' => 'me@example.com', 'email_password' => 'secret']);

    expect($site->settings())->toMatchArray(['email_driver' => 'smtp', 'smtp_host' => 'smtp.example.com', 'smtp_port' => $port, 'smtp_username' => 'me@example.com',
        'smtp_password' => 'secret', 'smtp_sender' => 'me@example.com', 'smtp_name' => 'Fast', 'smtp_ssl' => $ssl]);
})->with([['465', 'ssl', '1'], ['465', 'tls', '1'], ['587', 'tls', '1'], ['2525', 'tls', '0'], ['25', null, '0']]);

it('takes over one payment method for each gateway here, the ones in use first', function () {
    $epay = ['url' => 'https://pay.example.com/', 'pid' => 1000, 'key' => 'k'];
    $this->old->add('v2_payment',
        ['payment' => 'EPay', 'enable' => 0, 'sort' => 1, 'config' => json_encode(['pid' => 7] + $epay)],
        ['payment' => 'EPay', 'enable' => 1, 'sort' => 2, 'config' => json_encode($epay + ['type' => 'wxpay'])],
        ['payment' => 'EPayQrcode', 'enable' => 1, 'sort' => 3, 'config' => json_encode($epay + ['type' => 'alipay'])],
        ['payment' => 'StripeAlipay', 'enable' => 1, 'sort' => 4, 'config' => json_encode(['currency' => 'usd', 'stripe_sk_live' => 'sk', 'stripe_webhook_key' => 'old'])],
        ['payment' => 'AlipayF2F', 'enable' => 1, 'sort' => 5, 'config' => json_encode(['app_id' => '', 'private_key' => 'p', 'public_key' => 'q'])],
        ['payment' => 'Coinbase', 'enable' => 1, 'sort' => 6, 'config' => '{}']);
    $site = oldSite($this->old);

    expect($site->settings())->toMatchArray(['epay_url' => 'https://pay.example.com', 'epay_pid' => '1000', 'epay_key' => 'k', 'epay_sign_type' => 'md5',
        'epay_alipay' => '1', 'epay_wechat' => '1', 'epay_qq' => '0', 'epay_usdt' => '0', 'stripe_api_key' => 'sk', 'stripe_currency' => 'USD'])
        ->not->toHaveKeys(['f2f_pay_app_id'])->not->toHaveKeys(['payment_gateway'])->not->toHaveKeys(['stripe_endpoint_secret'])
        ->and(array_values($site->leftBehind()))->toBe([3])
        ->and($site->warnings())->toHaveCount(1)
        ->and($site->warnings()[0])->toContain('易支付、Stripe', '还没有启用', 'Set Webhook');
});

it('keeps the commission apart if users could withdraw it', function (array $config, array $purses, array $settings, int $warnings) {
    $this->old->add('v2_user', oldAccount(['balance' => 1050, 'commission_balance' => 5]));
    $site = oldSite($this->old, $config);
    [$user] = iterator_to_array($site->users(), false);

    expect([$user->balance, $user->commission])->toBe($purses)
        ->and($site->settings())->toMatchArray($settings)
        ->and($site->warnings())->toHaveCount($warnings);
})->with([
    'as it came' => [[], ['10.50', '0.05'], ['withdraw_min' => '100', 'withdraw_methods' => "支付宝\nUSDT\nPaypal"], 0],
    'any amount' => [['withdraw_close_enable' => 0, 'commission_withdraw_limit' => '0', 'commission_withdraw_method' => ['微信']],
        ['10.50', '0.05'], ['withdraw_min' => '1', 'withdraw_methods' => '微信'], 0],
    'as Xboard writes it' => [['commission_withdraw_limit' => '20.5', 'commission_withdraw_method' => '["USDT","银行卡"]'],
        ['10.50', '0.05'], ['withdraw_min' => '21', 'withdraw_methods' => "USDT\n银行卡"], 0],
    'closed' => [['withdraw_close_enable' => '1'], ['10.55', '0.00'], ['withdraw_min' => '0'], 1],
]);

it('ends a plan for another one as the old site did', function (array $config, string $plan_change) {
    expect(oldSite($this->old, $config)->settings()['plan_change'])->toBe($plan_change);
})->with([[[], 'credit'], [['surplus_enable' => '1'], 'credit'], [['surplus_enable' => 0], 'void']]);

it('reminds users and closes tickets as the old site did', function () {
    $this->old->add('v2_user', oldAccount(['remind_expire' => 0]), oldAccount(['remind_expire' => 1, 'remind_traffic' => 0]), oldAccount());
    $site = oldSite($this->old);

    expect($site->settings())->toMatchArray(['expire_remind_days' => '1', 'ticket_auto_close_days' => '1'])
        ->and(array_map(static fn ($user): array => [$user->wants_expiry_reminders, $user->wants_traffic_reminders], iterator_to_array($site->users(), false)))
        ->toBe([[false, true], [true, false], [true, true]])
        ->and($site->leftBehind())->toBe([]);
});

it('has our settings do what the old site did', function (array $config, array $settings) {
    expect(oldSite($this->old, $config)->settings())->toMatchArray($settings);
})->with([
    'as it came' => [[], ['appName' => 'V2Board', 'reg_mode' => 'open', 'reg_email_verify' => '0', 'invite_mode' => 'reward', 'invite_reward_rate' => '0.1',
        'invite_code_limit' => '5', 'invite_reward_count_limit' => '1', 'notify_limit_mode' => 'per', 'traffic_log' => '1', 'enable_login_bind_ip' => '0', 'purchase_resets_traffic' => '2']],
    'with its own mind' => [['app_name' => 'Fast', 'invite_force' => 1, 'email_verify' => '1', 'invite_commission' => '25', 'commission_first_time_enable' => 0, 'invite_gen_limit' => '20'],
        ['appName' => 'Fast', 'invite_code_limit' => '20', 'reg_mode' => 'invite', 'reg_email_verify' => '1', 'invite_reward_rate' => '0.25', 'invite_reward_count_limit' => '100000']],
    'closed, without rewards' => [['stop_register' => 1, 'invite_force' => 1, 'invite_commission' => 0], ['reg_mode' => 'close', 'invite_mode' => 'reg_only']],
    'with levels of inviters' => [['commission_distribution_enable' => 1, 'commission_distribution_l1' => 50], ['invite_reward_rate' => '0.05']],
]);

it('takes the logo along', function (mixed $logo, string $taken, int $warnings) {
    $site = oldSite($this->old, ['app_url' => 'https://old.example.com', 'logo' => $logo]);

    expect($site->settings()['site_logo'])->toBe($taken)
        ->and($site->warnings())->toHaveCount($warnings);
})->with([
    'none' => [null, '', 0],
    'on another host' => ['https://cdn.example.com/logo.png', 'https://cdn.example.com/logo.png', 0],
    'on the old site' => ['http://old.example.com/logo.png', 'http://old.example.com/logo.png', 1],
    'no address' => ['logo.png', '', 0],
]);

it('knows where back ends and clients go', function (array $config, array $addresses) {
    expect(oldSite($this->old, $config)->addresses())->toBe($addresses);
})->with([
    [[], []],
    [['app_url' => 'http://Panel.example.com:8443/'], ['webAPIUrl' => 'https://panel.example.com:8443', 'subUrl' => 'https://panel.example.com:8443']],
    [['app_url' => 'https://a.example.com', 'subscribe_url' => 'https://s1.example.com,https://s2.example.com'],
        ['webAPIUrl' => 'https://a.example.com', 'subUrl' => 'https://s1.example.com']],
]);

it('lets inviters keep what they get', function (array $config, array $user, array $gets, string $mode) {
    $this->old->add('v2_user', oldAccount($user), oldAccount());
    $site = oldSite($this->old, $config);
    [$own, $other] = iterator_to_array($site->users(), false);

    expect([$own->commission_rate, $own->commission_type])->toBe($gets)
        ->and([$other->discount, $other->commission_rate, $other->commission_type])->toBe([0, '0.00', 0])
        ->and($site->settings()['invite_mode'])->toBe($mode)
        ->and($site->leftBehind())->toBe([]);
})->with([
    'a rate' => [[], ['commission_rate' => 25, 'discount' => 10], ['25.00', 0], 'reward'],
    'only how often' => [[], ['commission_type' => 1], ['0.00', 1], 'reward'],
    'a part of a rate' => [['commission_distribution_enable' => 1, 'commission_distribution_l1' => 50], ['commission_rate' => 15, 'commission_type' => 2], ['7.50', 2], 'reward'],
    'a rate where nobody else has one' => [['invite_commission' => 0], ['commission_rate' => 20], ['20.00', 0], 'reward'],
    'nothing where nobody has' => [['invite_commission' => 0], ['commission_rate' => 0], ['0.00', 0], 'reg_only'],
]);

it('turns the Markdown of articles into HTML and leaves the variables in it', function () {
    $this->old->add('v2_knowledge', ['category' => 'c', 'title' => 't', 'body' => "# 下载\n\n1. 导入 {{subscribeUrl}}\n\n<!--access start-->\n[一键](clash://install-config?url={{urlEncodeSubscribeUrl}})\n<!--access end-->"],
        ['category' => 'c', 'title' => 't', 'body' => '<p>欢迎 <b>{{siteName}}</b></p>']);
    [$first, $second] = oldSite($this->old)->articles();

    expect($first->html)->toContain('<h1>下载</h1>', '<li>导入 {{subscribeUrl}}</li>', 'href="clash://install-config?url={{urlEncodeSubscribeUrl}}"', '<!--access start-->', '<!--access end-->')
        ->and($second->html)->toBe('<p>欢迎 <b>{{siteName}}</b></p>');
});

it('keeps the lines of a notice', function () {
    $this->old->add('v2_notice', ['title' => 't', 'content' => "a < b\nc"], ['title' => 't', 'content' => "<p>a</p>\n<p>b</p>"]);
    [$html, $text] = oldSite($this->old)->notices();

    expect($text->html)->toBe("a &lt; b<br />\nc")->and($html->html)->toBe("<p>a</p>\n<p>b</p>");
});

it('counts what an old plan paid of an order', function () {
    $this->old->add('v2_order',
        ['status' => 3, 'period' => 'year_price', 'trade_no' => 'up', 'total_amount' => 20000, 'balance_amount' => 3500, 'surplus_amount' => 12500],
        ['status' => 3, 'period' => 'month_price', 'trade_no' => 'down', 'total_amount' => 0, 'surplus_amount' => 50000, 'refund_amount' => 48500]);
    $orders = iterator_to_array(oldSite($this->old)->orders(), false);

    expect(array_map(static fn ($order): array => [$order->price, $order->by_gateway, $order->by_old_plan], $orders))
        ->toBe([['360.00', '200.00', '125.00'], ['15.00', '0.00', '15.00']]);
});

it('finds the templates that the site has of its own', function () {
    $directory = sys_get_temp_dir() . '/' . uniqid('v2board');
    mkdir($directory . '/resources/rules', 0700, true);

    foreach ([
        '.env' => "DB_CONNECTION=sqlite\nDB_DATABASE=old.sqlite\n",
        'old.sqlite' => '',
        'v2board.php' => '<?php return [];',
        'resources/rules/custom.clash.yaml' => 'proxy-groups: []',
        'resources/rules/default.surge.conf' => '[Proxy]',
        'custom.surfboard.conf' => '[General]',
        'resources/rules/custom.stash.yaml' => 'proxy-groups: [stash]',
        'custom.sing-box.json' => '{"experimental":{},"outbounds":[{"type":"direct","tag":"DIRECT"},{"type":"selector","tag":"节点选择","outbounds":["自动选择"]},'
            . '{"type":"urltest","tag":"自动选择","outbounds":[]},{"type":"selector","tag":"#流媒体","outbounds":[]},{"type":"selector","tag":"国内","outbounds":["DIRECT"]}]}',
        'custom.sing-box.old.json' => '{}',
    ] as $name => $content) {
        file_put_contents($directory . '/' . $name, $content);
    }

    try {
        expect(OldDatabase::open($directory)->templates())->toEqual(new OldTemplates('proxy-groups: []', null, '[General]', 'proxy-groups: [stash]', ['outbounds' => [
            ['type' => 'direct', 'tag' => 'DIRECT'],
            ['type' => 'selector', 'tag' => '节点选择', 'outbounds' => ['自动选择', '{nodes}']],
            ['type' => 'urltest', 'tag' => '自动选择', 'outbounds' => ['{nodes}']],
            ['type' => 'selector', 'tag' => '#流媒体', 'outbounds' => ['{nodes}']],
            ['type' => 'selector', 'tag' => '国内', 'outbounds' => ['DIRECT']],
        ]], ['旧版 sing-box']));
    } finally {
        (new Filesystem())->deleteDirectory($directory);
    }
});

it('says what is missing when the files of the old site are not there', function () {
    expect(static fn () => OldDatabase::open('/nowhere'))->toThrow(ImportRefused::class, '.env');
});

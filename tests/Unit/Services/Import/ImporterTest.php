<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\Config;
use App\Models\Docs;
use App\Models\GiftCard;
use App\Models\InviteCode;
use App\Models\Invoice;
use App\Models\Link;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserCoupon;
use App\Models\UserMoneyLog;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Import\Importer;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldCommission;
use App\Services\Import\OldCoupon;
use App\Services\Import\OldGiftCard;
use App\Services\Import\OldOrder;
use App\Services\Import\OldPlan;
use App\Services\Import\OldText;
use App\Services\Import\OldTicket;
use App\Services\Import\OldUser;
use App\Services\Import\Report;
use App\Services\Purchase\Period;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Utils\Tools;
use Tests\Fixtures\OldShop;

const OLD_PLAN = ['id' => 4, 'name' => 'VIP', 'description' => "流媒体\n不限速", 'group_id' => 1, 'traffic_gb' => 100, 'speed_limit' => 50,
    'device_limit' => 3, 'reset_days' => 30, 'lasting_price' => null, 'is_sold' => true, 'is_renewable' => true, 'stock' => -1, 'created_at' => 1700000000];

beforeEach(function () {
    DB::init();

    if (DB::connection()->getDriverName() === 'sqlsrv') {
        $this->markTestSkipped('It does not take numbers from the old site.');
    }

    DB::connection()->beginTransaction();

    foreach ([User::class, Product::class, Order::class, Invoice::class, App\Models\Node::class, Link::class, InviteCode::class, Paylist::class] as $model) {
        $model::query()->delete();
    }

    importTestSettings();
    $this->now = time();
    $this->site = new OldShop();
    $this->site->plans = [new OldPlan(...OLD_PLAN, periods: [new Period(30, '10.00'), new Period(365, '100.00')])];
});

afterEach(function () {
    DB::connection()->rollBack();
});

function oldUser(int $id, array $set = []): OldUser
{
    return new OldUser(...$set + [
        'id' => $id,
        'email' => 'old' . $id . '@example.com',
        'password_hash' => password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]),
        'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
        'subscribe_token' => md5('token' . $id),
        'balance' => '0.00',
        'commission' => '0.00',
        'up' => 10,
        'down' => 20,
        'traffic' => Tools::gbToB(100),
        'plan_id' => null,
        'group_id' => null,
        'expires_at' => null,
        'next_reset_at' => null,
        'speed_limit' => 0,
        'device_limit' => 0,
        'renews' => false,
        'is_banned' => false,
        'is_admin' => false,
        'is_staff' => false,
        'invited_by' => null,
        'telegram_id' => null,
        'remark' => '',
        'registered_at' => 1700000000,
        'last_login_at' => 1700000001,
        'last_used_at' => 1700000002,
    ]);
}

function oldOrder(int $id, int $user_id, array $set = []): OldOrder
{
    return new OldOrder(...$set + [
        'id' => $id,
        'kind' => 'plan',
        'user_id' => $user_id,
        'plan_id' => 4,
        'days' => 30,
        'trade_no' => 'trade' . $id,
        'price' => '10.00',
        'by_gateway' => '10.00',
        'gateway' => 'Alipay',
        'coupon_id' => null,
        'created_at' => 1700000000,
        'paid_at' => 1700000100,
    ]);
}

function runImport(OldShop $site): Report
{
    return Importer::run($site, time());
}

it('brings accounts over with what they have', function () {
    $this->site->users = [
        oldUser(7, ['balance' => '1.50', 'commission' => '2.25', 'telegram_id' => '9007199254', 'plan_id' => 4, 'group_id' => 1,
            'expires_at' => $this->now + 86400 * 5, 'speed_limit' => 20, 'device_limit' => 2]),
        oldUser(9, ['invited_by' => 7, 'is_banned' => true, 'password_hash' => null]),
        oldUser(11, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now - 60]),
        oldUser(12, ['plan_id' => 4, 'group_id' => 1]),
    ];
    $this->site->inviteCodes = [7 => 'AbCdEf12', 99 => 'gone'];
    $report = runImport($this->site);
    $users = User::query()->orderBy('id')->get()->keyBy('id');

    expect($users->keys()->all())->toBe([7, 9, 11, 12])
        ->and($users[7]->only(['email', 'user_name', 'class', 'node_group', 'node_speedlimit', 'node_iplimit', 'u', 'd', 'im_type', 'im_value']))
        ->toBe(['email' => 'old7@example.com', 'user_name' => 'old7', 'class' => 1, 'node_group' => 0, 'node_speedlimit' => 20,
            'node_iplimit' => 2, 'u' => 10, 'd' => 20, 'im_type' => 4, 'im_value' => '9007199254'])
        ->and([$users[7]->money, $users[7]->commission])->toBe([1.5, '2.25'])
        ->and(UserMoneyLog::query()->where('user_id', 7)->orderBy('id')->pluck('amount', 'purse')->all())->toBe(['money' => '1.50', 'commission' => '2.25'])
        ->and(strtotime($users[7]->class_expire))->toBe($this->now + 86400 * 5)
        ->and(password_verify('secret', $users[7]->pass))->toBeTrue()
        ->and([$users[9]->ref_by, $users[9]->account_standing, $users[9]->class])->toBe([7, 'banned_manual', 0])
        ->and(password_verify('secret', $users[9]->pass))->toBeFalse()
        ->and($users[11]->class)->toBe(0)
        ->and([$users[12]->class, $users[12]->class_expire])->toBe([1, '2099-12-31 00:00:00'])
        ->and(Link::query()->where('userid', 7)->value('token'))->toBe(md5('token7'))
        ->and(InviteCode::query()->pluck('user_id', 'code')->all())->toBe(['abcdef12' => 7])
        ->and(paymentUser('0')->id)->toBeGreaterThan(12)
        ->and(implode("\n", $report->notes))->toContain('1 个用户的密码');
});

it('sells plans by their periods and without end', function () {
    $this->site->plans[] = new OldPlan(...['id' => 5, 'lasting_price' => '300.00', 'is_sold' => false, 'is_renewable' => false, 'stock' => 8] + OLD_PLAN, periods: [new Period(90, '25.00')]);
    $this->site->plans[] = new OldPlan(...['id' => 6, 'lasting_price' => '50.00', 'reset_price' => '5.00'] + OLD_PLAN, periods: []);
    runImport($this->site);
    $products = Product::query()->orderBy('id')->get()->keyBy('id');
    $vip = $products[4]->content();

    expect($products->keys()->all())->toBe([4, 5, 6, 7])
        ->and([$products[4]->price, $products[4]->status, $products[4]->stock])->toBe(['10.00', 1, -1])
        ->and([$vip->time, $vip->class, $vip->bandwidth, $vip->reset_days, $vip->speed_limit, $vip->ip_limit])->toBe([30, 1, 100, 30, 50, 3])
        ->and($products[4]->period(365)?->price)->toBe('100.00')
        ->and($vip->highlights())->toBe(['流媒体', '不限速'])
        ->and([$products[5]->price, $products[5]->status, $products[5]->stock])->toBe(['25.00', 0, 8])
        ->and([$products[7]->name, $products[7]->price, $products[7]->content()->time, $products[7]->content()->reset_days])
        ->toBe(['VIP（一次性）', '300.00', 3650, 0])
        ->and([$products[6]->name, $products[6]->price, $products[6]->content()->reset_price])->toBe(['VIP', '50.00', '5.00'])
        ->and($products->map(static fn (Product $product): bool => $product->canAutoRenew())->all())->toBe([4 => true, 5 => false, 6 => true, 7 => false])
        ->and($products->sortBy('display_order')->pluck('id', 'display_order')->all())->toBe([1 => 4, 2 => 5, 3 => 7, 4 => 6]);
});

it('keeps paid orders and lets the last one run', function () {
    $ends = $this->now + 86400 * 12;
    $resets = $this->now + 86400 * 3;
    $this->site->users = [oldUser(7, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $ends, 'next_reset_at' => $resets, 'renews' => true])];
    $this->site->orders = [
        oldOrder(20, 7),
        oldOrder(21, 7, ['price' => '100.00', 'by_gateway' => '60.00', 'days' => 365, 'coupon_id' => 2]),
        oldOrder(22, 7, ['kind' => 'reset', 'price' => '3.00', 'by_gateway' => '0.00']),
        oldOrder(23, 7, ['kind' => 'topup', 'plan_id' => 0, 'price' => '5.00', 'by_gateway' => '5.00']),
        oldOrder(24, 7, ['plan_id' => 99]),
    ];
    $this->site->coupons = [new OldCoupon(2, 'SPRING', true, '10', [4], 5, 1, true, '', 1700000000, $this->now + 1000)];
    $this->site->commissions = [new OldCommission(7, 3, 'trade21', '100.00', '10.00', 1700000200)];
    runImport($this->site);
    $orders = Order::query()->orderBy('id')->get()->keyBy('id');

    expect($orders->pluck('status', 'id')->all())
        ->toBe([20 => 'expired', 21 => 'activated', 22 => 'activated', 23 => 'activated', 24 => 'expired'])
        ->and($orders->pluck('product_type', 'id')->all())
        ->toBe([20 => 'tabp', 21 => 'tabp', 22 => 'reset', 23 => 'topup', 24 => 'tabp'])
        ->and(PlanTime::endOf($orders[21]))->toBe($ends)
        ->and([$orders[21]->next_reset_at, $orders[21]->auto_renew, $orders[21]->coupon])->toBe([$resets, 1, 'spring'])
        ->and($orders[21]->content()->time)->toBe(365)
        ->and($orders[24]->product_name)->toBe('旧站的套餐 #99')
        ->and(Invoice::query()->where('order_id', 21)->sole()->only(['status', 'price']))->toBe(['status' => 'paid_gateway', 'price' => '60.00'])
        ->and(Invoice::query()->where('order_id', 22)->sole()->status)->toBe('paid_balance')
        ->and(Paylist::query()->orderBy('invoice_id')->pluck('total', 'invoice_id')->all())->toBe([20 => '10.00', 21 => '60.00', 23 => '5.00', 24 => '10.00'])
        ->and(Payback::query()->where('userid', 7)->sole()->invoice_id)->toBe(21);
});

it('keeps what an order cost although an old plan paid a part of it', function () {
    $this->site->users = [oldUser(7, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now + 86400 * 15, 'up' => 0, 'down' => 0])];
    $this->site->orders = [
        oldOrder(20, 7, ['price' => '30.00', 'by_gateway' => '5.00', 'by_old_plan' => '20.00']),
        oldOrder(21, 7, ['price' => '30.00', 'by_gateway' => '0.00', 'by_old_plan' => '30.00']),
    ];
    $this->site->settings = ['plan_change' => 'credit'];
    runImport($this->site);
    $invoices = Invoice::query()->orderBy('id')->get();

    expect(array_map(static fn (Invoice $invoice): array => [$invoice->price, $invoice->status], $invoices->all()))->toBe([['5.00', 'paid_gateway'], ['0.00', 'paid_balance']])
        ->and(array_column(json_decode($invoices[0]->content, true), 'price'))->toBe(['30.00', '-20.00', '-5.00'])
        ->and(PlanValue::of(User::query()->find(7)))->toBe('15.00')
        ->and(Config::obtain('plan_change'))->toBe('credit');
});

it('gives a running order to those who got their plan without one', function () {
    $this->site->users = [
        oldUser(7, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now + 86400 * 100]),
        oldUser(8, ['plan_id' => 4, 'group_id' => 1]),
        oldUser(9, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now - 5]),
        oldUser(10),
        oldUser(11, ['group_id' => 1, 'expires_at' => $this->now + 86400 * 60]),
    ];
    $this->site->orders = [oldOrder(20, 8)];
    $report = runImport($this->site);
    $given = Order::query()->where('id', '>', 20)->orderBy('id')->get();

    expect($report->counts['没有订单、补了一张的套餐'])->toBe(3)
        ->and($given->pluck('user_id')->all())->toBe([7, 8, 11])
        ->and([$given[2]->product_name, PlanTime::endOf($given[2]), User::query()->find(11)->class])
        ->toBe(['旧站管理员开通', $this->now + 86400 * 60, 1])
        ->and(PlanTime::endOf($given[0]))->toBe($this->now + 86400 * 100)
        ->and($given[1]->content()->time)->toBe(3650)
        ->and(Invoice::query()->where('order_id', $given[0]->id)->sole()->status)->toBe('paid_admin');
});

it('has nothing to tell anybody in the first run of the jobs', function () {
    $this->site->users = [
        oldUser(7, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now + 86400 * 5]),
        oldUser(8, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now - 86400]),
        oldUser(9, ['plan_id' => 4, 'group_id' => 1]),
        oldUser(10),
        oldUser(11, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now + 86400 * 5, 'up' => 1 << 40, 'down' => 0, 'traffic' => 1 << 40]),
    ];
    $this->site->orders = [oldOrder(20, 7), oldOrder(21, 8)];
    $this->site->settings = ['notify_limit_mode' => 'per', 'notify_limit_value' => '20'];
    runImport($this->site);
    $before = [User::query()->orderBy('id')->get()->toArray(), Order::query()->orderBy('id')->get()->toArray()];
    App\Models\EmailQueue::query()->delete();

    runOrderJobs();
    ob_start();
    Cron::expirePaidUserAccount();
    Cron::sendPaidUserUsageLimitNotification();
    ob_end_clean();

    expect(App\Models\EmailQueue::query()->count())->toBe(0)
        ->and([User::query()->orderBy('id')->get()->toArray(), Order::query()->orderBy('id')->get()->toArray()])->toBe($before);
});

it('brings coupons, cards and texts over', function () {
    $this->site->users = [oldUser(7)];
    $this->site->coupons = [
        new OldCoupon(1, 'Fixed', false, '5.00', [], null, null, true, '', 1700000000, $this->now + 1000),
        new OldCoupon(2, 'used', true, '20', [], 0, null, true, '', 1700000000, $this->now + 1000),
        new OldCoupon(3, 'monthly', true, '20', [], null, null, true, '只限某几种周期', 1700000000, $this->now + 1000),
        new OldCoupon(4, 'gone', true, '20', [77], null, null, true, '', 1700000000, $this->now + 1000),
    ];
    $this->site->giftCards = [new OldGiftCard('card-1', 30, 1700000000)];
    $this->site->notices = [new OldText(2, 'New <b>', '<p>new</p>', 0, true, 1700000000), new OldText(1, 'Old', 'old', 0, false, 1600000000)];
    $this->site->articles = [new OldText(5, '【教程】安装', 'body', 3, true, 1700000000)];
    $this->site->tickets = [new OldTicket(3, 7, 'Help', false, true, [
        ['by_user' => true, 'text' => 'question', 'at' => 1700000000],
        ['by_user' => false, 'text' => 'answer', 'at' => 1700000100],
    ], 1700000000)];
    $report = runImport($this->site);
    $limits = UserCoupon::query()->whereIn('code', ['fixed', 'used', 'monthly', 'gone'])->pluck('limit', 'code')
        ->map(static fn (string $limit): array => [json_decode($limit)->disabled, json_decode($limit)->product_id])->all();
    $ticket = Ticket::query()->where('userid', 7)->sole();
    $notices = Ann::query()->orderByDesc('id')->take(2)->get();

    expect($limits)->toEqual(['fixed' => [0, ''], 'used' => [1, ''], 'monthly' => [1, ''], 'gone' => [0, '0']])
        ->and(GiftCard::query()->where('card', 'card-1')->sole()->balance)->toBe(30)
        ->and($notices[0]->content)->toBe('<h3>New &lt;b&gt;</h3><p>new</p>')
        ->and($notices->pluck('status')->all())->toBe([1, 0])
        ->and(Docs::query()->where('title', '【教程】安装')->exists())->toBeTrue()
        ->and($ticket->status)->toBe('open_wait_admin')
        ->and(array_column(json_decode($ticket->content, true), 'commenter_type'))->toBe(['user', 'admin'])
        ->and(implode("\n", $report->notes))->toContain('优惠券 monthly 只限某几种周期');
});

it('fills an empty site only, and leaves it empty when something is in the way', function () {
    $this->site->obstacles = ['旧站有 1 张订单付了款还在开通'];
    expect(fn () => runImport($this->site))->toThrow(ImportRefused::class, '还在开通');

    $this->site->obstacles = [];
    $this->site->plans = [new OldPlan(...['traffic_gb' => 0] + OLD_PLAN, periods: [new Period(30, '10.00')])];
    $this->site->users = [oldUser(7)];
    expect(fn () => runImport($this->site))->toThrow(ImportRefused::class, '没有流量')
        ->and(User::query()->count())->toBe(0);

    paymentUser('0');
    expect(fn () => runImport($this->site))->toThrow(ImportRefused::class, '空库');
});

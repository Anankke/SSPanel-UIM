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
use App\Services\Entitlement;
use App\Services\Import\EarlierImport;
use App\Services\Import\Importer;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldCommission;
use App\Services\Import\OldCoupon;
use App\Services\Import\OldGiftCard;
use App\Services\Import\OldNode;
use App\Services\Import\OldOpening;
use App\Services\Import\OldOrder;
use App\Services\Import\OldPlan;
use App\Services\Import\OldText;
use App\Services\Import\OldTicket;
use App\Services\Import\OldTrial;
use App\Services\Import\OldUser;
use App\Services\Import\Report;
use App\Services\Purchase\Period;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Utils\Tools;
use Illuminate\Database\QueryException;
use Tests\Fixtures\OldShop;

const OLD_PLAN = ['id' => 4, 'name' => 'VIP', 'description' => "流媒体\n不限速", 'group_id' => 1, 'traffic_gb' => 100, 'speed_limit' => 50,
    'device_limit' => 3, 'reset_days' => 30, 'lasting_price' => null, 'is_sold' => true, 'is_renewable' => true, 'stock' => -1, 'created_at' => 1700000000];

beforeEach(function () {
    DB::init();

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
        oldUser(9, ['invited_by' => 7, 'is_banned' => true, 'discount' => 15, 'wants_traffic_reminders' => false]),
        oldUser(11, ['plan_id' => 4, 'group_id' => 1, 'expires_at' => $this->now - 60]),
        oldUser(12, ['plan_id' => 4, 'group_id' => 1]),
    ];
    $this->site->inviteCodes = [7 => ['zZfirst1', 'AbCdEf12', 'ABCDEF12'], 99 => ['gone']];
    runImport($this->site);
    $users = User::query()->orderBy('id')->get()->keyBy('id');

    expect($users->keys()->all())->toBe([7, 9, 11, 12])
        ->and($users[7]->only(['email', 'user_name', 'class', 'node_group', 'node_speedlimit', 'node_iplimit', 'u', 'd', 'im_type', 'im_value']))
        ->toBe(['email' => 'old7@example.com', 'user_name' => 'old7', 'class' => 1, 'node_group' => 0, 'node_speedlimit' => 20,
            'node_iplimit' => 2, 'u' => 10, 'd' => 20, 'im_type' => 4, 'im_value' => '9007199254'])
        ->and([$users[7]->money, $users[7]->commission])->toBe([1.5, '2.25'])
        ->and(UserMoneyLog::query()->where('user_id', 7)->orderBy('id')->pluck('amount', 'purse')->all())->toBe(['money' => '1.50', 'commission' => '2.25'])
        ->and(strtotime($users[7]->class_expire))->toBe($this->now + 86400 * 5)
        ->and(password_verify('secret', $users[7]->pass))->toBeTrue()
        ->and([$users[7]->discount, $users[9]->discount])->toBe([0, 15])
        ->and([$users[7]->remind_traffic, $users[9]->remind_expire, $users[9]->remind_traffic])->toBe([1, 1, 0])
        ->and([$users[9]->ref_by, $users[9]->account_standing, $users[9]->class])->toBe([7, 'banned_manual', 0])
        ->and($users[11]->class)->toBe(0)
        ->and([$users[12]->class, $users[12]->class_expire])->toBe([1, '2099-12-31 00:00:00'])
        ->and(Link::query()->where('userid', 7)->value('token'))->toBe(md5('token7'))
        ->and(InviteCode::query()->pluck('user_id', 'code')->all())->toEqual(['zzfirst1' => 7, 'abcdef12' => 7])
        ->and(InviteCode::of(7))->toBe('zzfirst1')
        ->and(paymentUser('0')->id)->toBeGreaterThan(12);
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

it('sells a plan without traffic as one without traffic', function () {
    $this->site->plans = [new OldPlan(...['traffic_gb' => 0] + OLD_PLAN, periods: [new Period(30, '10.00'), new Period(365, '100.00')])];
    $this->site->users = [oldUser(7, ['balance' => '10.00'])];
    $report = runImport($this->site);
    $product = Product::query()->sole();
    Purchase::payWithBalance(Purchase::create(7, $product->id, ''));
    $user = User::query()->sole();

    expect([$product->status, $product->content()->bandwidth, $product->period(365)?->price])->toBe([1, 0, '100.00'])
        ->and([$user->class, $user->transfer_enable])->toBe([1, 0])
        ->and(implode("\n", $report->notes))->toContain('流量是 0');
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

it('goes on with orders that are paid and not opened', function (array $user, array $order, array $gets) {
    $this->site->plans[] = new OldPlan(...['id' => 5, 'traffic_gb' => 500] + OLD_PLAN, periods: [new Period(30, '30.00')]);
    $this->site->settings = ['purchase_resets_traffic' => '2', 'plan_change' => 'credit'];
    $this->site->users = [oldUser(7, $user + ['balance' => '1.00', 'renews' => true])];
    $this->site->orders = [oldOrder(20, 7), oldOrder(21, 7, $order)];
    $report = runImport($this->site);

    expect($report->counts['其中还没开通、由定时任务接着开通的'])->toBe(1)
        ->and(User::query()->sole()->money)->toBe(1.0);

    runOrderJobs();
    runOrderJobs();
    $user = User::query()->sole();
    $opened = Order::query()->latest('id')->first();

    expect([$opened->status, sprintf('%.2F', $user->money), $user->transfer_enable / Tools::gbToB(1), PlanValue::daysLeft($user)])->toBe(['activated', ...$gets])
        ->and(Order::query()->where('auto_renew', 1)->pluck('id')->all())->toBe($opened->product_type === 'tabp' ? [$opened->id] : [20])
        ->and($opened->product_type === 'tabp' ? PlanValue::current($user)?->id : $opened->id)->toBe($opened->id)
        ->and(Order::query()->where('user_id', 7)->where('product_type', 'tabp')->where('status', 'activated')->count())->toBeLessThanOrEqual(2);
})->with(function () {
    $on_plan = ['plan_id' => 4, 'group_id' => 1, 'expires_at' => time() + 86400 * 15 - 100, 'up' => 0, 'down' => 0];

    return [
        'the first plan' => [[], ['opening' => new OldOpening('0.00')], ['1.00', 100, 30]],
        'more of the same' => [$on_plan, ['opening' => new OldOpening()], ['1.00', 100, 45]],
        'another plan, settled when it was placed' => [
            $on_plan, ['plan_id' => 5, 'price' => '30.00', 'by_gateway' => '25.00', 'by_old_plan' => '5.00', 'opening' => new OldOpening('0.00')], ['1.00', 500, 30],
        ],
        'another plan, with something left of the old one' => [
            $on_plan, ['plan_id' => 5, 'price' => '30.00', 'by_gateway' => '0.00', 'by_old_plan' => '30.00', 'opening' => new OldOpening('2.50')], ['3.50', 500, 30],
        ],
        'another plan after one that nobody ordered' => [
            ['plan_id' => 5] + $on_plan, ['plan_id' => 4, 'opening' => new OldOpening('0.00')], ['1.00', 100, 30],
        ],
        'a topup' => [$on_plan, ['kind' => 'topup', 'plan_id' => 0, 'price' => '100.00', 'opening' => new OldOpening(bonus: '12.50')], ['113.50', 100, 15]],
    ];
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
        new OldCoupon(3, 'monthly', true, '20', [], null, null, true, '只限重置流量包', 1700000000, $this->now + 1000),
        new OldCoupon(5, 'yearly', true, '20', [], null, null, true, '', 1700000000, $this->now + 1000, $this->now + 500, [365, 730]),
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

    $yearly = UserCoupon::query()->where('code', 'yearly')->sole();

    expect([$yearly->periods(), $yearly->startsAt(), json_decode($yearly->limit)->disabled])->toBe([[365, 730], $this->now + 500, 0])
        ->and($limits)->toEqual(['fixed' => [0, ''], 'used' => [1, ''], 'monthly' => [1, ''], 'gone' => [0, '0']])
        ->and(GiftCard::query()->where('card', 'card-1')->sole()->balance)->toBe(30)
        ->and($notices[0]->content)->toBe('<h3>New &lt;b&gt;</h3><p>new</p>')
        ->and($notices->pluck('status')->all())->toBe([1, 0])
        ->and(Docs::query()->where('title', '【教程】安装')->value('id'))->toBe(5)
        ->and($ticket->status)->toBe('open_wait_admin')
        ->and(array_column(json_decode($ticket->content, true), 'commenter_type'))->toBe(['user', 'admin'])
        ->and(implode("\n", $report->notes))->toContain('优惠券 monthly 只限重置流量包');
});

it('takes a site of any size and goes on from its numbers', function () {
    // Above every ID that other tests have used up.
    $ids = range(1000001, 1000450);
    $this->site->plans = [new OldPlan(...['id' => 1000000] + OLD_PLAN, periods: [new Period(30, '10.00')])];
    $this->site->users = array_map(static fn (int $id): OldUser => oldUser($id, ['password_hash' => 'x', 'balance' => '1.00', 'commission' => '2.00']), $ids);
    $this->site->orders = array_map(static fn (int $id): OldOrder => oldOrder($id + 1000000, $id), $ids);
    $this->site->inviteCodes = array_combine($ids, array_map(static fn (int $id): array => ['code' . $id], $ids));
    $this->site->commissions = array_map(static fn (int $id): OldCommission => new OldCommission($id, 1000001, 'trade' . ($id + 1000000), '1.00', '0.10', 1700000200), $ids);
    $this->site->nodes = [new OldNode('trojan', 1000000, null, 'node', 'old.example.com', 14, [], '1', [1], true, 0)];
    runImport($this->site);
    $invoice = paymentInvoice(paymentUser('0'), '1.00');
    $product = Product::query()->sole()->replicate();
    $product->save();

    expect(User::query()->orderBy('id')->pluck('id')->all())->toBe([...$ids, 1000451])
        ->and([$invoice->user_id, $invoice->order_id, $invoice->id])->toBe([1000451, 2000451, 2000451])
        ->and([$product->id, nodeApiNode(14)->id])->toBe([1000001, 1000001])
        ->and(UserMoneyLog::query()->whereIn('purse', ['money', 'commission'])->where('user_id', '>', 1000000)->count())->toBe(900)
        ->and([InviteCode::query()->count(), Paylist::query()->count(), Payback::query()->where('ref_by', 1000001)->count()])->toBe([450, 450, 450]);
});

it('leaves nothing behind when the database refuses a row halfway, and can be run again', function () {
    $this->site->users = [oldUser(7)];
    $this->site->orders = [oldOrder(20, 7), oldOrder(20, 7)];
    expect(fn () => runImport($this->site))->toThrow(QueryException::class)
        ->and([User::query()->count(), Product::query()->count(), Order::query()->count(), Invoice::query()->count()])->toBe([0, 0, 0, 0]);

    $this->site->orders = [oldOrder(20, 7)];
    runImport($this->site);
    expect([User::query()->sole()->id, Product::query()->sole()->id, Order::query()->sole()->id])->toBe([7, 4, 20]);
});

it('gives new users the trial of the old site, and a plan of its own traffic when they buy one', function () {
    $this->site->plans[] = new OldPlan(...['id' => 5, 'traffic_gb' => 500] + OLD_PLAN, periods: [new Period(30, '10.00')]);
    $this->site->settings = ['purchase_resets_traffic' => '2', 'plan_change' => 'credit'];
    $this->site->trial = new OldTrial(4, 30);
    $report = runImport($this->site);
    $user = paymentUser('10.00');
    Entitlement::register($user);
    $user->save();

    expect([$user->class, $user->transfer_enable, $user->node_speedlimit, $user->node_iplimit, $user->node_group])->toBe([1, Tools::gbToB(100), 50, 3, 0])
        ->and(PlanValue::daysLeft($user))->toBe(2)
        ->and(end($report->notes))->toContain('30 小时', '2 天');

    Purchase::payWithBalance(Purchase::create($user->id, 5, ''));

    expect($user->refresh()->transfer_enable)->toBe(Tools::gbToB(500));
});

it('knows its own data from that of the site', function () {
    paymentUser('0');
    expect(EarlierImport::find())->toBeNull();
    User::query()->delete();

    $this->site->users = [oldUser(7, ['balance' => '10.00', 'plan_id' => 4, 'group_id' => 1])];
    $this->site->orders = [oldOrder(20, 7, ['paid_at' => $this->now - 70, 'opening' => new OldOpening()])];
    Importer::run($this->site, $this->now - 60);
    runOrderJobs();
    $earlier = EarlierImport::find();
    expect([$earlier->at, $earlier->payments, $earlier->changes_of_balance, $earlier->users])->toBe([$this->now - 60, 0, 0, 0])
        ->and($earlier->summary())->toStartWith('没有查到');

    Purchase::payWithBalance(Purchase::create(7, 4, ''));
    paymentUser('0');
    $earlier = EarlierImport::find();
    expect([$earlier->payments, $earlier->changes_of_balance, $earlier->users])->toBe([1, 1, 1])
        ->and($earlier->summary())->toContain('1 张、余额变动 1 笔、新注册的用户 1 个');
});

it('fills an empty site only, and leaves it empty when something is in the way', function () {
    $this->site->obstacles = ['旧站有 1 张订单付了款，套餐却已经删了'];
    expect(fn () => Importer::check($this->site))->toThrow(ImportRefused::class, '已经删了');

    $this->site->obstacles = [];
    $this->site->users = [oldUser(7), oldUser(7)];
    expect(fn () => runImport($this->site))->toThrow(QueryException::class)
        ->and(Product::query()->count())->toBe(0);

    paymentUser('0');
    expect(fn () => runImport($this->site))->toThrow(ImportRefused::class, '空库');
});

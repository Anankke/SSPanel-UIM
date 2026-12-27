<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refused;
use App\Services\Wallet;
use App\Utils\Tools;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
});

function planProduct(array $content = [], array $attributes = []): Product
{
    return (new Product())->create([
        'type' => 'tabp',
        'name' => 'Plan',
        'price' => '10',
        'content' => json_encode([
            'time' => '30',
            'bandwidth' => '100',
            'class' => '1',
            'class_time' => '30',
            'node_group' => '7',
            'speed_limit' => '0',
            'ip_limit' => '3',
            ...$content,
        ]),
        'limit' => '{"class_required":"","node_group_required":"","new_user_required":0}',
        'status' => 1,
        'stock' => -1,
        ...$attributes,
    ]);
}

function planUser(string $money = '100', int $class = 0, int $days = 0): User
{
    $user = paymentUser($money);
    $user->class = $class;
    $user->class_expire = Tools::toDateTime(time() + $days * 86400);
    $user->node_group = 5;
    $user->u = Tools::gbToB(20);
    $user->transfer_enable = Tools::gbToB(50);
    $user->save();

    return $user->fresh();
}

function planBuy(User $user, Product $product, bool $auto_renew = false, ?int $days = null, string $coupon = ''): Order
{
    $invoice = Purchase::create($user->id, $product->id, $coupon, $auto_renew, $days);
    Purchase::payWithBalance($invoice);

    return (new Order())->find($invoice->order_id);
}

function planOrder(User $user, Product $product, array $attributes = []): Order
{
    return (new Order())->create([
        'user_id' => $user->id,
        'product_id' => $product->id,
        'product_type' => 'tabp',
        'product_name' => $product->name,
        'product_content' => $product->content,
        'price' => $product->price,
        'status' => 'activated',
        'create_time' => time(),
        'update_time' => time(),
        ...$attributes,
    ]);
}

function planMails(User $user): int
{
    return (new EmailQueue())->where('to_email', $user->email)->count();
}

function daysLeft(User $user): float
{
    return round((strtotime($user->fresh()->class_expire) - time()) / 86400, 2);
}

it('starts a plan as soon as it is paid when the site says so', function () {
    Config::set('activate_immediately', '1');
    $user = planUser();

    $order = planBuy($user, planProduct());
    $user->refresh();

    expect($order->status)->toBe('activated')
        ->and($user->class)->toBe(1)
        ->and($user->node_group)->toBe(7)
        ->and($user->transfer_enable)->toBe(Tools::gbToB(100))
        ->and($user->u)->toBe(0)
        ->and(daysLeft($user))->toBe(30.0);
});

it('leaves the group and limits of the user alone when the product names none', function () {
    Config::set('activate_immediately', '1');
    $user = planUser();
    $user->node_iplimit = 9;
    $user->save();

    planBuy($user, planProduct(['node_group' => null, 'ip_limit' => null]));

    expect($user->fresh()->node_group)->toBe(5)
        ->and($user->fresh()->node_iplimit)->toBe(9);
});

it('adds the days of the same class to those left, waiting or not', function (string $immediately) {
    Config::set('activate_immediately', $immediately);
    $user = planUser('100', 1, 12);
    $running = planOrder($user, planProduct(), [
        'update_time' => time() - ($immediately === '1' ? 18 : 31) * 86400,
    ]);

    $order = planBuy($user, planProduct());
    runOrderJobs();

    expect($order->fresh()->status)->toBe('activated')
        ->and($running->fresh()->status)->toBe($immediately === '1' ? 'activated' : 'expired')
        ->and(daysLeft($user))->toBe(42.0);
})->with(['0', '1']);

it('starts the next plan when the class of the running one was ended early', function (int $auto_renew) {
    $user = planUser('100', 1, -1);
    $running = planOrder($user, planProduct(), [
        'update_time' => time() - 10 * 86400,
        'next_reset_at' => time() + 20 * 86400,
        'auto_renew' => $auto_renew,
    ]);
    $next = planOrder($user, planProduct(), ['status' => 'pending_activation']);
    $last = planOrder($user, planProduct(), ['status' => 'pending_activation']);

    runOrderJobs();
    runOrderJobs();
    $running->refresh();

    expect($running->status)->toBe('expired')
        ->and($running->auto_renew)->toBe(0)
        ->and($running->next_reset_at)->toBe(0)
        ->and($next->fresh()->status)->toBe('activated')
        ->and($last->fresh()->status)->toBe('pending_activation')
        ->and($user->fresh()->class)->toBe(1)
        ->and($user->fresh()->money)->toBe(100.0)
        ->and(daysLeft($user))->toBe(30.0);
})->with([0, 1]);

it('has the next plan wait for one whose class was not ended early', function (array $content, int $class, float $days) {
    $user = planUser('100', $class);
    $user->update(['class_expire' => Tools::toDateTime(time() + (int) ($days * 86400))]);
    $running = planOrder($user, planProduct($content), ['update_time' => time() - 10 * 86400]);
    $next = planOrder($user, planProduct($content), ['status' => 'pending_activation']);

    runOrderJobs();

    expect($running->fresh()->status)->toBe('activated')
        ->and($next->fresh()->status)->toBe('pending_activation');
})->with([
    'still running' => [[], 1, 20.0],
    'a class shorter than the plan' => [['class_time' => '9'], 1, -1.0],
    'no class' => [['class' => '0', 'class_time' => '0'], 0, -20.0],
    'a class that ended less than a day early' => [['class_time' => '10'], 1, -0.5],
]);

it('keeps renewing a plan whose days were traded away', function () {
    $user = planUser('100', 1, -1);
    $order = planOrder($user, planProduct(), ['update_time' => time() - 10 * 86400, 'auto_renew' => 1]);

    runOrderJobs();

    expect($order->fresh()->status)->toBe('activated')
        ->and($order->fresh()->auto_renew)->toBe(1)
        ->and((new Order())->where('user_id', $user->id)->count())->toBe(1)
        ->and($user->fresh()->money)->toBe(100.0);
});

it('ends the plans of another class when a new one starts at once', function () {
    Config::set('activate_immediately', '1');
    $user = planUser('100', 1, 12);
    $old = planOrder($user, planProduct(['reset_days' => 30]), [
        'update_time' => time() - 18 * 86400,
        'next_reset_at' => time() - 10,
        'auto_renew' => 1,
    ]);

    planBuy($user, planProduct(['class' => '2']));
    runOrderJobs();
    $old->refresh();

    expect($old->status)->toBe('expired')
        ->and($old->auto_renew)->toBe(0)
        ->and($user->fresh()->class)->toBe(2)
        ->and(daysLeft($user))->toBe(30.0);
});

it('adds the traffic of a plan to what is left when the site says so', function () {
    Config::set('activate_immediately', '1');
    Config::set('purchase_resets_traffic', '0');
    $user = planUser('100', 1, 12);

    planBuy($user, planProduct());

    expect($user->fresh()->transfer_enable)->toBe(Tools::gbToB(150))
        ->and($user->fresh()->u)->toBe(Tools::gbToB(20));
});

it('stops the other renewals of the user once a plan is paid, not before and not for traffic', function () {
    $user = planUser();
    $old = planOrder($user, planProduct(), ['status' => 'expired', 'auto_renew' => 1]);

    $traffic = planProduct(['bandwidth' => '5'], ['type' => 'bandwidth']);
    planBuy($user, $traffic, true);
    $invoice = Purchase::create($user->id, planProduct()->id, '', true);
    expect($old->fresh()->auto_renew)->toBe(1)
        ->and((new Order())->where('product_id', $traffic->id)->sole()->auto_renew)->toBe(0);

    Purchase::payWithBalance($invoice);
    expect($old->fresh()->auto_renew)->toBe(0)
        ->and((new Order())->find($invoice->order_id)->auto_renew)->toBe(1);
});

it('renews a plan just before it ends without losing or gaining a second', function (string $immediately) {
    Config::set('activate_immediately', $immediately);
    $end = time() + 300;
    $product = planProduct(['reset_days' => 10], ['status' => 0, 'stock' => 0]);
    $user = planUser('25', 1);
    $user->class_expire = Tools::toDateTime($end);
    $user->save();
    $old = planOrder($user, $product, ['update_time' => $end - 30 * 86400, 'auto_renew' => 1]);

    runOrderJobs();
    runOrderJobs();
    $new = (new Order())->where('product_id', $product->id)->where('id', '!=', $old->id)->sole();
    $user->refresh();

    expect($old->fresh()->only(['status', 'auto_renew']))->toBe(['status' => 'expired', 'auto_renew' => 0])
        ->and($new->only(['status', 'auto_renew', 'update_time', 'next_reset_at']))->toBe([
            'status' => 'activated',
            'auto_renew' => 1,
            'update_time' => $end,
            'next_reset_at' => $end + 10 * 86400,
        ])
        ->and((new Invoice())->where('order_id', $new->id)->sole()->status)->toBe('paid_balance')
        ->and($user->class_expire)->toBe(Tools::toDateTime($end + 30 * 86400))
        ->and($user->money)->toBe(15.0)
        ->and($user->u)->toBe(0)
        ->and($user->transfer_enable)->toBe(Tools::gbToB(100))
        ->and($product->fresh()->only(['stock', 'sale_count']))->toBe(['stock' => 0, 'sale_count' => 1])
        ->and(planMails($user))->toBe(1);
})->with(['0', '1']);

it('does not renew before the plan of the order itself is about to end', function () {
    $user = planUser('100', 0);
    planOrder($user, planProduct(), ['update_time' => time() - 29 * 86400, 'auto_renew' => 1]);

    runOrderJobs();

    expect($user->fresh()->money)->toBe(100.0);
});

it('tells the user once that the balance is short and renews ten minutes after a top-up', function () {
    $user = planUser('3', 1);
    $old = planOrder($user, planProduct(), ['update_time' => time() - 30 * 86400 - 10, 'auto_renew' => 1]);

    runOrderJobs();
    runOrderJobs();
    expect($old->fresh()->only(['status', 'auto_renew']))->toBe(['status' => 'expired', 'auto_renew' => 1])
        ->and(planMails($user))->toBe(1);

    Wallet::credit($user->id, '20', 'top-up');
    runOrderJobs();
    expect($user->fresh()->money)->toBe(23.0);

    (new UserMoneyLog())->where('user_id', $user->id)->update(['create_time' => time() - 601]);
    runOrderJobs();
    expect($user->fresh()->money)->toBe(13.0)
        ->and($old->fresh()->auto_renew)->toBe(0)
        ->and(daysLeft($user))->toBe(30.0);
});

it('gives up a renewal when the product is gone or cannot renew any more', function (bool $gone, string $money, int $notified) {
    $user = planUser($money);
    $product = planProduct();
    $order = planOrder($user, $product, [
        'update_time' => time() - 30 * 86400,
        'auto_renew' => 1,
        'renew_notified' => $notified,
    ]);

    if ($gone) {
        $product->delete();
    } else {
        $product->update(['content' => json_encode(['auto_renew' => 0] + json_decode($product->content, true))]);
    }

    runOrderJobs();
    runOrderJobs();

    expect($order->fresh()->auto_renew)->toBe(0)
        ->and((new Order())->where('user_id', $user->id)->count())->toBe(1)
        ->and($user->fresh()->money)->toBe((float) $money)
        ->and(planMails($user))->toBe(1);
})->with([
    'gone' => [true, '100', 0],
    'cannot renew' => [false, '100', 0],
    'cannot renew, and the user was told to top up' => [false, '3', 1],
]);

it('sells a plan that cannot renew without the renewal that was asked for', function () {
    $order = planBuy(planUser(), planProduct(['auto_renew' => 0]), true);

    expect($order->status)->toBe('activated')
        ->and($order->auto_renew)->toBe(0)
        ->and($order->product_content)->not->toContain('auto_renew');
});

it('starts the traffic over every period, once however many were missed', function () {
    $user = planUser('0', 1, 200);
    $bought = time() - 95 * 86400;
    $order = planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), [
        'update_time' => $bought,
        'next_reset_at' => $bought + 30 * 86400,
    ]);

    runOrderJobs();
    expect($user->fresh()->only(['u', 'transfer_enable']))->toBe(['u' => 0, 'transfer_enable' => Tools::gbToB(100)])
        ->and($order->fresh()->next_reset_at)->toBe($bought + 120 * 86400)
        ->and($order->fresh()->update_time)->toBe($bought)
        ->and(planMails($user))->toBe(1);

    (new User())->where('id', $user->id)->update(['u' => 5]);
    runOrderJobs();
    expect($user->fresh()->u)->toBe(5);
});

it('does not start the traffic over for a class that ended', function () {
    $user = planUser('0', 1, -1);
    $order = planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), [
        'update_time' => time() - 31 * 86400,
        'next_reset_at' => time() - 86400,
    ]);

    runOrderJobs();

    expect($user->fresh()->u)->toBe(Tools::gbToB(20))
        ->and($order->fresh()->next_reset_at)->toBeGreaterThan(time());
});

it('goes on with the traffic periods while days bought twice are left', function (bool $followed) {
    $user = planUser('0', 1, 300);
    $order = planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), [
        'status' => 'expired',
        'update_time' => time() - 370 * 86400,
        'next_reset_at' => time() - 10,
    ]);

    if ($followed) {
        planOrder($user, planProduct());
    }

    runOrderJobs();

    expect($user->fresh()->u)->toBe($followed ? Tools::gbToB(20) : 0)
        ->and($order->fresh()->next_reset_at > time())->toBe(! $followed);
})->with([false, true]);

it('follows the newest of several plans that start the traffic over', function () {
    $user = planUser('0', 1, 200);
    $old = planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), ['next_reset_at' => time() - 10]);
    planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), ['next_reset_at' => time() + 86400]);

    runOrderJobs();

    expect($user->fresh()->u)->toBe(Tools::gbToB(20))
        ->and($old->fresh()->next_reset_at)->toBeGreaterThan(time());
});

it('tells the next reset only while the class lasts until then', function (int $resets_in, int $ends_in, bool $told) {
    $now = time();
    $user = planUser('0', 1);
    $user->update(['class_expire' => Tools::toDateTime($now + $ends_in * 86400), 'auto_reset_day' => 1]);
    planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), ['next_reset_at' => $now + $resets_in * 86400]);

    expect(PlanTime::nextReset($user))->toBe($told ? $now + $resets_in * 86400 : null);
})->with([
    'in the middle of the year' => [10, 200, true],
    'in the last days of the year' => [10, 4, false],
    'when both come together' => [10, 10, false],
]);

it('tells no reset without a plan that has periods', function () {
    $user = planUser('0', 1, 200);
    $user->update(['auto_reset_day' => 1]);
    planOrder($user, planProduct());

    expect(PlanTime::nextReset($user))->toBeNull();
});

it('lets the owner turn a renewal on and off while the order lives', function () {
    $user = planUser();
    $running = planOrder($user, planProduct());
    $ended = planOrder($user, planProduct(), ['status' => 'expired', 'auto_renew' => 1]);

    Purchase::setAutoRenew($running->id, $user->id, true);
    Purchase::setAutoRenew($ended->id, $user->id, false);

    expect($running->fresh()->auto_renew)->toBe(1)
        ->and($ended->fresh()->auto_renew)->toBe(0)
        ->and(static fn () => Purchase::setAutoRenew($ended->id, $user->id, true))->toThrow(Refused::class)
        ->and(static fn () => Purchase::setAutoRenew($running->id, paymentUser('0')->id, false))->toThrow(Refused::class)
        ->and($running->fresh()->auto_renew)->toBe(1);
});

it('lets the owner turn a renewal off but not on when the plan cannot renew', function (bool $gone) {
    $user = planUser();
    $product = planProduct(['auto_renew' => 0]);
    $on = planOrder($user, $product, ['auto_renew' => 1]);
    $off = planOrder($user, $product);

    if ($gone) {
        $product->delete();
    }

    Purchase::setAutoRenew($on->id, $user->id, false);

    expect($on->fresh()->auto_renew)->toBe(0)
        ->and(static fn () => Purchase::setAutoRenew($off->id, $user->id, true))->toThrow(Refused::class, '这个套餐不能自动续费')
        ->and($off->fresh()->auto_renew)->toBe(0);
})->with([false, true]);

describe('a product with several periods', function () {
    beforeEach(function () {
        Config::set('activate_immediately', '1');
        $this->product = planProduct(['periods' => [['days' => 90, 'price' => '25.00'], ['days' => 365, 'price' => '80.00']]]);
    });

    it('sells each for its own price and days', function (?int $days, int $lasts, string $price) {
        $user = planUser('100');
        $order = planBuy($user, $this->product, days: $days);
        $line = json_decode((new Invoice())->where('order_id', $order->id)->sole()->content)[0];

        expect($order->price)->toBe($price)
            ->and($user->fresh()->money)->toBe(100 - (float) $price)
            ->and([$order->content()->time, $order->content()->class_time])->toBe([$lasts, $lasts])
            ->and(daysLeft($user))->toBe((float) $lasts)
            ->and([$line->name, $line->price])->toBe([$this->product->name . '（' . $lasts . ' 天）', $price]);
    })->with([
        'its own' => [null, 30, '10.00'],
        'a quarter' => [90, 90, '25.00'],
        'a year' => [365, 365, '80.00'],
    ]);

    it('sells no other', function () {
        expect(fn () => planBuy(planUser(), $this->product, days: 60))->toThrow(Refused::class, '这个周期已经不卖了');
    });

    it('renews for as long as before at the price of today', function () {
        $user = planUser('100');
        $order = planBuy($user, $this->product, true, 90);
        (new Order())->where('id', $order->id)->update(['update_time' => time() - 90 * 86400]);
        $this->product->update(['content' => str_replace('25.00', '30.00', $this->product->content)]);

        runOrderJobs();
        $next = (new Order())->where('user_id', $user->id)->latest('id')->first();

        expect($next->id)->not->toBe($order->id)
            ->and($next->price)->toBe('30.00')
            ->and($next->content()->time)->toBe(90)
            ->and($user->fresh()->money)->toBe(45.0);
    });

    it('renews a period that is no longer sold at the price it had, without the coupon', function () {
        (new UserCoupon())->create([
            'code' => 'free',
            'content' => '{"type":"percentage","value":"100"}',
            'limit' => '{"product_id":"","use_time":"-1","total_use_time":"-1","new_user":0,"disabled":0}',
            'use_count' => 0,
            'create_time' => time(),
            'expire_time' => 0,
        ]);
        $user = planUser('100');
        $order = (new Order())->find(Purchase::create($user->id, $this->product->id, 'free', true, 90)->order_id);
        (new Order())->where('id', $order->id)->update(['update_time' => time() - 90 * 86400]);
        $this->product->update(['content' => json_encode(['periods' => []] + json_decode($this->product->content, true))]);

        runOrderJobs();
        $next = (new Order())->where('user_id', $user->id)->latest('id')->first();

        expect($order->price)->toBe('0.00')
            ->and($next->price)->toBe('25.00')
            ->and($next->content()->time)->toBe(90)
            ->and($user->fresh()->money)->toBe(75.0);
    });

    it('renews once the balance covers the period, whatever the product itself costs', function () {
        $this->product->update(['price' => '200']);
        $user = planUser('25');
        $order = planOrder($user, $this->product, [
            'product_content' => $this->product->content()->lasting($this->product->period(90))->toJson('tabp'),
            'update_time' => time() - 90 * 86400,
            'auto_renew' => 1,
            'renew_notified' => 1,
        ]);

        runOrderJobs();

        expect($order->fresh()->status)->toBe('expired')
            ->and($user->fresh()->money)->toBe(0.0);
    });

    it('renews an order without periods as the product is sold now when its days are not', function () {
        $user = planUser('100');
        planOrder($user, $this->product, [
            'product_content' => json_encode(['time' => 60, 'class' => 1, 'class_time' => 60, 'bandwidth' => 100]),
            'price' => '0',
            'update_time' => time() - 60 * 86400,
            'auto_renew' => 1,
        ]);

        runOrderJobs();
        $next = (new Order())->where('user_id', $user->id)->latest('id')->first();

        expect([$next->price, $next->content()->time])->toBe(['10.00', 30])
            ->and($user->fresh()->money)->toBe(90.0);
    });
});

it('stops the traffic periods of a plan that ran out once a newer one without them follows', function () {
    $start = time() - 370 * 86400;
    $user = planUser('0', 1, 25);
    $old = planOrder($user, planProduct(['time' => '365', 'reset_days' => 30]), [
        'update_time' => $start,
        'next_reset_at' => time() + 86400,
    ]);
    planOrder($user, planProduct());

    runOrderJobs();
    expect($old->fresh()->status)->toBe('expired');

    $old->fresh()->update(['next_reset_at' => time() - 10]);
    runOrderJobs();

    expect($user->fresh()->u)->toBe(Tools::gbToB(20))
        ->and($old->fresh()->next_reset_at)->toBe(0);
});

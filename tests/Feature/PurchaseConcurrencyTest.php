<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Purchase\Purchase;
use App\Utils\Tools;

beforeEach(function () {
    DB::init();
    importTestSettings();
});

afterEach(function () {
    foreach ([Invoice::class, Order::class, Payback::class, Paylist::class, Product::class, UserCoupon::class, UserMoneyLog::class] as $model) {
        (new $model())->where('id', '>', 0)->delete();
    }

    (new User())->where('email', 'like', 'payment-%')->delete();
    Config::query()->delete();
});

function raceAttempt(User $user, Invoice $invoice, string $total): string
{
    $paylist = new Paylist();
    $paylist->userid = $user->id;
    $paylist->total = $total;
    $paylist->invoice_id = $invoice->id;
    $paylist->tradeno = bin2hex(random_bytes(8));
    $paylist->gateway = 'EPay Alipay';
    $paylist->save();

    return $paylist->tradeno;
}

function raceProduct(int $stock): Product
{
    $product = new Product();
    $product->type = 'tabp';
    $product->name = 'Race';
    $product->price = '10';
    $product->content = '{}';
    $product->limit = '{"class_required":"","node_group_required":"","new_user_required":0}';
    $product->status = 1;
    $product->stock = $stock;
    $product->save();

    return $product;
}

/**
 * What the user buys after this has to wait, so that it can still be cancelled.
 */
function raceRunningPlan(User $user): void
{
    $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 30 * 86400)]);
    $order = (new Order())->find(paymentInvoice($user, '10', 'paid_admin')->order_id);
    $order->product_content = '{"time":"30","class":"1","class_time":"30"}';
    $order->status = 'activated';
    $order->update_time = time();
    $order->save();
}

function raceMoney(User $user): float
{
    $money = (new User())->find($user->id)->money;

    expect(round((float) (new UserMoneyLog())->where('user_id', $user->id)->sum('amount'), 2))
        ->toBe(round($money - $user->money, 2));

    return $money;
}

it('settles a payment once', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '70', 'partially_paid');
    $tradeno = raceAttempt($user, $invoice, '100');

    race(array_fill(0, RACERS, ['notify', $user->id, $tradeno]));

    expect(raceMoney($user))->toBe(30.0)
        ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway')
        ->and((new Order())->find($invoice->order_id)->status)->toBe('activated');
});

it('takes the price of an invoice once and keeps the rest as balance', function () {
    $user = paymentUser('25');
    $invoice = paymentInvoice($user, '10');
    $moves = [];

    for ($i = 0; $i < RACERS / 2; $i++) {
        $moves[] = ['notify', $user->id, raceAttempt($user, $invoice, '10')];
        $moves[] = ['balance', $user->id, $invoice->id];
    }

    race($moves);

    expect(raceMoney($user))->toBe(25.0 + 10 * RACERS / 2 - 10)
        ->and((new Invoice())->find($invoice->id)->isPaid())->toBeTrue()
        ->and((new Order())->find($invoice->order_id)->status)->toBe('activated');
});

it('charges the balance once for one invoice', function () {
    $user = paymentUser('100');
    $invoice = paymentInvoice($user, '10');

    expect(race(array_fill(0, RACERS, ['balance', $user->id, $invoice->id])))->toBe(1)
        ->and(raceMoney($user))->toBe(90.0);
});

it('gives back all that was paid for a cancelled order', function () {
    $user = paymentUser('10');
    raceRunningPlan($user);
    $invoice = paymentInvoice($user, '10');
    $moves = [];

    for ($i = 0; $i < RACERS / 4; $i++) {
        $moves[] = ['notify', $user->id, raceAttempt($user, $invoice, '10')];
        $moves[] = ['balance', $user->id, $invoice->id];
        $moves[] = ['cancel', $user->id, $invoice->order_id];
    }

    race($moves);

    expect(raceMoney($user))->toBe(10.0 + 10 * RACERS / 4)
        ->and((new Order())->find($invoice->order_id)->status)->toBe('cancelled');
});

it('gives back the part from the balance of a cancelled order', function () {
    $user = paymentUser('4');
    raceRunningPlan($user);
    $invoice = Purchase::payWithBalance(paymentInvoice($user, '10'));
    $moves = [];

    for ($i = 0; $i < RACERS / 2; $i++) {
        $moves[] = ['notify', $user->id, raceAttempt($user, $invoice, '6')];
        $moves[] = ['cancel', $user->id, $invoice->order_id];
    }

    race($moves);

    expect(raceMoney($user))->toBe(4.0 + 6 * RACERS / 2)
        ->and((new Order())->find($invoice->order_id)->status)->toBe('cancelled');
});

it('counts the stock and the sales', function (int $stock) {
    $product = raceProduct($stock);
    $users = array_map(static fn (): User => paymentUser('0'), range(1, RACERS));

    $sold = race(array_map(static fn (User $user): array => ['buy', $user->id, $product->id], $users));
    $product->refresh();

    expect($sold)->toBe($stock === -1 ? RACERS : $stock)
        ->and($product->stock)->toBe($stock === -1 ? -1 : 0)
        ->and($product->sale_count)->toBe($sold)
        ->and((new Order())->where('product_id', $product->id)->count())->toBe($sold);
})->with([1, 5, -1]);

it('counts how often a coupon is used', function (string $limit) {
    $product = raceProduct(-1);
    $coupon = new UserCoupon();
    $coupon->code = 'race' . bin2hex(random_bytes(4));
    $coupon->content = '{"type":"percentage","value":"10"}';
    $coupon->limit = json_encode([
        'product_id' => '',
        'use_time' => '-1',
        'total_use_time' => '-1',
        'new_user' => '0',
        'disabled' => 0,
        $limit => '3',
    ]);
    $coupon->expire_time = 0;
    $coupon->save();
    $user = paymentUser('0');

    $sold = race(array_map(static fn (): array => [
        'buy',
        $limit === 'use_time' ? $user->id : paymentUser('0')->id,
        $product->id,
        strtoupper($coupon->code),
    ], range(1, RACERS)));

    expect($sold)->toBe(3)
        ->and((new UserCoupon())->find($coupon->id)->use_count)->toBe(3)
        ->and((new Order())->where('product_id', $product->id)->pluck('coupon')->all())
        ->toBe(array_fill(0, 3, $coupon->code));
})->with(['use_time', 'total_use_time']);

it('counts the invite rewards of a user', function () {
    Config::set('invite_mode', 'reward');
    Config::set('invite_reward_mode', 'reward_count');
    Config::set('invite_reward_rate', '0.1');
    Config::set('invite_reward_count_limit', '2');
    $inviter = paymentUser('0');
    $user = paymentUser('0');
    $user->ref_by = $inviter->id;
    $user->save();

    race(array_map(static fn (): array => [
        'notify',
        $user->id,
        raceAttempt($user, paymentInvoice($user, '10'), '10'),
    ], range(1, RACERS)));

    expect((new Payback())->where('userid', $user->id)->count())->toBe(2)
        ->and(raceMoney($inviter))->toBe(2.0)
        ->and((new Invoice())->where('user_id', $user->id)->where('status', 'paid_gateway')->count())->toBe(RACERS);
});

it('adds a top-up to the balance once', function () {
    $user = paymentUser('0');
    $invoice = Purchase::createTopup($user->id, '10.00');
    $notify = ['notify', $user->id, raceAttempt($user, $invoice, '10')];
    $cron = ['cron', $user->id, $invoice->order_id];

    race(array_merge(...array_fill(0, RACERS / 2, [$notify, $cron])));

    expect(raceMoney($user))->toBe(10.0)
        ->and((new Order())->find($invoice->order_id)->status)->toBe('activated');
});

it('pays an order back once, while the next plan starts', function () {
    $user = paymentUser('0');
    raceRunningPlan($user);
    $plan = (new Order())->where('user_id', $user->id)->sole();
    $next = (new Order())->find(paymentInvoice($user, '20', 'paid_gateway')->order_id);
    $next->product_content = $plan->product_content;
    $next->status = 'pending_activation';
    $next->save();

    race(array_merge(...array_fill(0, RACERS / 2, [['refund', $user->id, $plan->id], ['cron', $user->id, $next->id]])));

    expect(raceMoney($user))->toBe(10.0)
        ->and($plan->fresh()->status)->toBe('refunded')
        ->and($next->fresh()->status)->toBe('activated')
        ->and((new User())->find($user->id)->class)->toBe(1);
});

it('pays an order back or renews it', function () {
    $user = paymentUser('50');
    raceRunningPlan($user);
    $product = raceProduct(-1);
    $product->content = '{"time":"30","class":"1","class_time":"30","bandwidth":"1"}';
    $product->save();
    $plan = (new Order())->where('user_id', $user->id)->sole();
    $plan->update(['product_id' => $product->id, 'auto_renew' => 1, 'update_time' => time() - 30 * 86400 + 60]);

    race(array_merge(...array_fill(0, RACERS / 2, [['refund', $user->id, $plan->id], ['renew', $user->id, 0]])));

    $renewed = (new Order())->where('user_id', $user->id)->where('id', '!=', $plan->id)->pluck('status')->all();
    expect([$plan->fresh()->status, raceMoney($user), $renewed])
        ->toBeIn([['refunded', 60.0, []], ['expired', 40.0, ['activated']]]);
});

it('activates an order once', function () {
    $user = paymentUser('0');
    $order = (new Order())->find(paymentInvoice($user, '10')->order_id);
    $order->product_type = 'bandwidth';
    $order->product_content = '{"bandwidth":"2"}';
    $order->status = 'pending_activation';
    $order->save();

    race(array_fill(0, RACERS / 2, ['cron', $user->id, $order->id]));

    expect((new User())->find($user->id)->transfer_enable)->toBe(Tools::gbToB(2))
        ->and((new Order())->find($order->id)->status)->toBe('activated');
});

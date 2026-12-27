<?php

declare(strict_types=1);

use App\Controllers\Admin\CouponController;
use App\Controllers\User\CouponController as UserCouponController;
use App\Controllers\User\OrderController;
use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\DB;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refused;
use App\Utils\Tools;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
});

afterEach(function () {
    unset($GLOBALS['user']);
    DB::connection()->rollBack();
});

const PURCHASE_PLAN = [
    'time' => '30',
    'bandwidth' => '100',
    'class' => '1',
    'class_time' => '30',
    'node_group' => '0',
    'speed_limit' => '0',
    'ip_limit' => '3',
];

function purchaseProduct(string $price = '100', array $attributes = []): Product
{
    return (new Product())->create([
        'type' => 'tabp',
        'name' => 'Plan',
        'price' => $price,
        'content' => json_encode(PURCHASE_PLAN),
        'limit' => '{"class_required":"","node_group_required":"","new_user_required":0}',
        'status' => 1,
        'stock' => -1,
        ...$attributes,
    ]);
}

function purchaseCoupon(string $code, string $type, string $value, array $limit = []): UserCoupon
{
    return (new UserCoupon())->create([
        'code' => $code,
        'content' => json_encode(['type' => $type, 'value' => $value]),
        'limit' => json_encode([
            'product_id' => '',
            'use_time' => '-1',
            'total_use_time' => '-1',
            'new_user' => '0',
            'disabled' => 0,
            ...$limit,
        ]),
        'expire_time' => 0,
    ]);
}

function purchaseOrder(User $user, string $status, array $attributes = []): Order
{
    return (new Order())->create([
        'user_id' => $user->id,
        'product_type' => 'tabp',
        'product_content' => json_encode(PURCHASE_PLAN),
        'price' => '100',
        'status' => $status,
        'create_time' => time(),
        'update_time' => time(),
        ...$attributes,
    ]);
}

/**
 * What the user buys after this has to wait.
 */
function purchaseRunningPlan(User $user): Order
{
    $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 30 * 86400)]);

    return purchaseOrder($user, 'activated');
}

function purchaseAttempt(User $user, Invoice $invoice): Paylist
{
    return Purchase::startPayment($invoice, $user->id, 'Test', '10.00', 'USD');
}

function purchasePost(array $controller, array $body): ResponseInterface
{
    $factory = new HttpFactory();

    return $controller(
        (new DecoratedServerRequestFactory($factory))->createServerRequest('POST', '/')->withParsedBody($body),
        (new DecoratedResponseFactory($factory, $factory))->createResponse(),
        []
    );
}

it('refuses a product that is not for sale', function (array $attributes) {
    $product = purchaseProduct('100', $attributes);

    expect(static fn () => Purchase::create(paymentUser('0')->id, $product->id, ''))
        ->toThrow(Refused::class, '商品不存在或库存不足')
        ->and((new Order())->where('product_id', $product->id)->exists())->toBeFalse();
})->with([
    'off the shelf' => [['status' => 0]],
    'sold out' => [['stock' => 0]],
]);

it('counts a sale and takes it from a limited stock only', function (int $stock, int $left) {
    $product = purchaseProduct('100', ['stock' => $stock]);

    Purchase::create(paymentUser('0')->id, $product->id, '');
    $product->refresh();

    expect($product->stock)->toBe($left)
        ->and($product->sale_count)->toBe(1);
})->with([[-1, -1], [1, 0]]);

it('counts a cancelled order as never placed', function (int $stock, Closure $cancel) {
    $product = purchaseProduct('100', ['stock' => $stock]);
    $coupon = purchaseCoupon('undone', 'fixed', '10');
    $user = paymentUser('100');

    $cancel(Purchase::create($user->id, $product->id, $coupon->code), $user);

    expect($product->fresh()->only(['stock', 'sale_count']))->toBe(['stock' => $stock, 'sale_count' => 0])
        ->and($coupon->fresh()->use_count)->toBe(0);
})->with([-1, 1, 5])->with([
    'by the user' => [static fn (Invoice $invoice, User $user) => Purchase::cancel($invoice->order_id, $user->id)],
    'by the admin after it was paid' => [static function (Invoice $invoice, User $user): void {
        purchaseRunningPlan($user);
        Purchase::payWithBalance($invoice);
        Purchase::cancel($invoice->order_id);
    }],
    'after a day' => [static function (Invoice $invoice): void {
        $invoice->update(['update_time' => time() - 86410]);
        runOrderJobs();
    }],
]);

it('leaves the stock as the admin has set it since the order', function (int $before, int $set) {
    $product = purchaseProduct('100', ['stock' => $before]);
    $invoice = Purchase::create(paymentUser('0')->id, $product->id, '');
    $product->fresh()->update(['stock' => $set, 'update_time' => time() + 1]);

    Purchase::cancel($invoice->order_id);

    expect($product->fresh()->only(['stock', 'sale_count']))->toBe(['stock' => $set, 'sale_count' => 0]);
})->with([[-1, 0], [5, 9], [5, -1]]);

it('leaves the product alone when an order for a traffic reset is cancelled', function () {
    $product = purchaseProduct('100', ['stock' => 5, 'sale_count' => 3]);
    $invoice = paymentInvoice(paymentUser('0'), '10');
    (new Order())->where('id', $invoice->order_id)->update(['product_id' => $product->id, 'product_type' => 'reset']);

    Purchase::cancel($invoice->order_id);

    expect($product->fresh()->only(['stock', 'sale_count']))->toBe(['stock' => 5, 'sale_count' => 3]);
});

it('takes a coupon in any spelling and records the one it is stored under', function () {
    $GLOBALS['user'] = paymentUser('0');
    $product = purchaseProduct();
    purchasePost([new CouponController(), 'add'], [
        'code' => ' Summer2026 ',
        'type' => 'percentage',
        'value' => '10',
        'product_id' => '',
        'use_time' => '1',
        'total_use_time' => '-1',
        'new_user' => '0',
        'generate_method' => 'char',
        'expire_time' => '',
    ]);
    $bought = ['coupon' => ' SUMMER2026', 'product_id' => (string) $product->id];

    $checked = json_decode((string) purchasePost([new UserCouponController(), 'check'], $bought)->getBody());
    $first = purchasePost([new OrderController(), 'product'], $bought);
    $second = purchasePost([new OrderController(), 'product'], ['coupon' => 'summer2026'] + $bought);
    $order = (new Order())->where('product_id', $product->id)->sole();

    expect((new UserCoupon())->where('code', 'summer2026')->sole()->code)->toBe('summer2026')
        ->and($checked->data->{'coupon-code'})->toBe('summer2026')
        ->and($first->hasHeader('HX-Redirect'))->toBeTrue()
        ->and($second->hasHeader('HX-Redirect'))->toBeFalse()
        ->and($order->coupon)->toBe('summer2026')
        ->and($order->price)->toBe('90.00');
});

it('lets a user use a coupon for new users again after cancelling the order', function () {
    $coupon = purchaseCoupon('welcome', 'fixed', '10', ['use_time' => '1', 'total_use_time' => '1', 'new_user' => '1']);
    $product = purchaseProduct('100', ['limit' => '{"class_required":"","node_group_required":"","new_user_required":1}']);
    $user = paymentUser('0');
    $first = Purchase::create($user->id, $product->id, $coupon->code);
    Purchase::cancel($first->order_id, $user->id);

    $second = Purchase::create($user->id, $product->id, $coupon->code);

    expect($second->price)->toBe('90.00')
        ->and($coupon->fresh()->use_count)->toBe(1)
        ->and(static fn () => Purchase::create($user->id, $product->id, $coupon->code))->toThrow(Refused::class);
});

it('takes a coupon for the periods and from the time that it is for', function (array $limit, ?int $days, ?string $refusal) {
    $coupon = purchaseCoupon('yearly', 'fixed', '10', $limit);
    $product = purchaseProduct('100', ['content' => json_encode(['time' => 30, 'class_time' => 30, 'bandwidth' => 1, 'class' => 1, 'periods' => [['days' => 365, 'price' => '1000.00']]])]);
    $buy = static fn () => Purchase::create(paymentUser('0')->id, $product->id, $coupon->code, false, $days)->price;

    $refusal === null ? expect($buy())->toBe($days === 365 ? '990.00' : '90.00') : expect($buy)->toThrow(Refused::class, $refusal);
})->with([
    'any period' => [['periods' => ''], null, null],
    'its period' => [['periods' => '365,730', 'start_time' => 1], 365, null],
    'another period' => [['periods' => '365,730'], null, '不适用于这个周期'],
    'too early' => [['start_time' => PHP_INT_MAX], null, '还没到开始时间'],
]);

it('refuses a second coupon that differs in case only', function () {
    $coupon = [
        'code' => 'WINTER',
        'type' => 'fixed',
        'value' => '1',
        'product_id' => '',
        'use_time' => '-1',
        'total_use_time' => '-1',
        'new_user' => '0',
        'generate_method' => 'char',
        'expire_time' => '',
    ];

    purchasePost([new CouponController(), 'add'], $coupon);
    $again = purchasePost([new CouponController(), 'add'], ['code' => 'winter'] + $coupon);

    expect(json_decode((string) $again->getBody())->msg)->toBe('优惠码已存在');
});

it('rounds a discounted price to the cent', function (
    string $price,
    string $type,
    string $value,
    string $due
) {
    $coupon = purchaseCoupon('round', $type, $value);
    $invoice = Purchase::create(paymentUser('0')->id, purchaseProduct($price)->id, $coupon->code);

    expect($invoice->fresh()->price)->toBe($due);
})->with([
    ['19.99', 'percentage', '15', '16.99'],
    ['10.01', 'percentage', '50', '5.01'],
    ['30', 'fixed', '9.9', '20.10'],
    ['30', 'fixed', '50', '0.00'],
]);

it('has nothing left to pay for a free product', function () {
    $invoice = Purchase::create(paymentUser('0')->id, purchaseProduct('0')->id, '');

    expect($invoice->status)->toBe('paid_gateway')
        ->and((new Order())->find($invoice->order_id)->status)->toBe('activated');
});

it('refuses to start a payment for an invoice that is settled or has changed', function () {
    $user = paymentUser('30');
    $paid = paymentInvoice($user, '100', 'paid_admin');
    $seen = paymentInvoice($user, '100');
    Purchase::payWithBalance($seen);

    expect(static fn () => purchaseAttempt($user, $paid))->toThrow(Refused::class)
        ->and(static fn () => purchaseAttempt($user, $seen))->toThrow(Refused::class)
        ->and(purchaseAttempt($user, $seen->fresh())->total)->toBe('70.00')
        ->and((new Paylist())->where('userid', $user->id)->count())->toBe(1);
});

it('keeps the money when an order was cancelled before the payment arrived', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');
    $attempt = purchaseAttempt($user, $invoice);
    Purchase::cancel($invoice->order_id);

    Purchase::gatewayPaid($attempt);

    expect($user->fresh()->money)->toBe(100.0)
        ->and($invoice->fresh()->status)->toBe('cancelled')
        ->and((new Order())->find($invoice->order_id)->status)->toBe('cancelled');
});

it('records a payment of a user who was deleted meanwhile', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');
    $attempt = purchaseAttempt($user, $invoice);
    Purchase::cancel($invoice->order_id);
    $user->delete();

    Purchase::gatewayPaid($attempt);

    expect($attempt->fresh()->status)->toBe(1);
});

it('rewards the inviter with traffic for the first payment only', function () {
    importTestSettings();
    Config::set('invite_pay_traffic_reward', '20');
    $inviter = paymentUser('0');
    $user = paymentUser('0');
    $user->update(['ref_by' => $inviter->id]);

    foreach ([1, 2] as $_) {
        Purchase::gatewayPaid(purchaseAttempt($user, paymentInvoice($user, '100')));
    }

    expect($inviter->fresh()->transfer_enable - $inviter->transfer_enable)->toBe(Tools::gbToB(20));
});

it('gives back the part from the balance when the rest was never paid', function (Closure $cancel) {
    $user = paymentUser('30');
    $invoice = paymentInvoice($user, '100');
    Purchase::payWithBalance($invoice);

    expect($user->fresh()->money)->toBe(0.0);

    $cancel($invoice->fresh(), $user);
    $lines = json_decode($invoice->fresh()->content, true);

    expect($user->fresh()->money)->toBe(30.0)
        ->and($invoice->fresh()->status)->toBe('refunded_balance')
        ->and([end($lines)['name'], end($lines)['price']])->toBe(['退款至账户余额', '-30.00'])
        ->and((new Order())->find($invoice->order_id)->status)->toBe('cancelled');
})->with([
    'by the admin' => [static fn (Invoice $invoice) => Purchase::cancel($invoice->order_id)],
    'by the user' => [static fn (Invoice $invoice, User $user) => Purchase::cancel($invoice->order_id, $user->id)],
    'after a day' => [static function (Invoice $invoice): void {
        $invoice->update(['update_time' => time() - 86410]);
        runOrderJobs();
    }],
]);

it('waits a day from the payment from the balance, not from the order', function () {
    $user = paymentUser('30');
    $invoice = paymentInvoice($user, '100');
    (new Order())->where('id', $invoice->order_id)->update(['create_time' => time() - 90000]);
    Purchase::payWithBalance($invoice);

    expect(Purchase::chase($invoice->order_id))->toBeNull()
        ->and($invoice->fresh()->status)->toBe('partially_paid');
});

it('lets a user cancel an order of his own that waits for payment, and no other', function () {
    $user = paymentUser('100');
    $paid = paymentInvoice($user, '10');
    Purchase::payWithBalance($paid);
    $other = paymentInvoice(paymentUser('0'), '10');

    expect(static fn () => Purchase::cancel($paid->order_id, $user->id))->toThrow(Refused::class, '只能取消还没付款的订单')
        ->and(static fn () => Purchase::cancel($other->order_id, $user->id))->toThrow(Refused::class, '订单不存在')
        ->and($user->fresh()->money)->toBe(90.0)
        ->and($other->fresh()->status)->toBe('unpaid');
});

it('refunds everything that was paid, the part from the balance included', function () {
    $user = paymentUser('30');
    purchaseRunningPlan($user);
    $invoice = paymentInvoice($user, '100');
    Purchase::payWithBalance($invoice);
    Purchase::gatewayPaid(purchaseAttempt($user, $invoice->fresh()));

    expect(Purchase::cancel($invoice->order_id)->status)->toBe('refunded_balance')
        ->and($user->fresh()->money)->toBe(100.0)
        ->and(static fn () => Purchase::cancel($invoice->order_id))->toThrow(Refused::class)
        ->and($user->fresh()->money)->toBe(100.0);
});

it('takes balance payments for open product invoices only', function () {
    $user = paymentUser('100');
    $topup = Purchase::createTopup($user->id, '10.00');

    expect(static fn () => Purchase::payWithBalance($topup))->toThrow(Refused::class)
        ->and(static fn () => Purchase::payWithBalance(paymentInvoice($user, '10', 'cancelled')))->toThrow(Refused::class)
        ->and(static fn () => Purchase::payWithBalance(paymentInvoice(paymentUser('0'), '10')))->toThrow(Refused::class, '余额不足')
        ->and($user->fresh()->money)->toBe(100.0);
});

it('marks an open invoice paid by the admin and no other', function () {
    $user = paymentUser('0');
    $open = paymentInvoice($user, '100');
    $cancelled = paymentInvoice($user, '100');
    Purchase::cancel($cancelled->order_id);

    Purchase::markPaid($open->id);

    expect($open->fresh()->status)->toBe('paid_admin')
        ->and((new Order())->find($open->order_id)->status)->toBe('activated')
        ->and(static fn () => Purchase::markPaid($open->id))->toThrow(Refused::class)
        ->and(static fn () => Purchase::markPaid($cancelled->id))->toThrow(Refused::class)
        ->and($cancelled->fresh()->status)->toBe('cancelled');
});

it('cancels an order nobody paid for a day', function (int $age, string $status) {
    $invoice = paymentInvoice(paymentUser('0'), '100');
    $invoice->update(['update_time' => time() - $age]);

    runOrderJobs();

    expect($invoice->fresh()->status)->toBe($status);
})->with([[86410, 'cancelled'], [86300, 'unpaid']]);

it('activates an order whose invoice was paid by an older version', function () {
    $user = paymentUser('0');
    $order = purchaseOrder($user, 'pending_payment');
    (new Invoice())->create(['user_id' => $user->id, 'order_id' => $order->id, 'status' => 'paid_balance']);

    runOrderJobs();

    expect($order->fresh()->status)->toBe('activated');
});

it('runs one plan at a time and starts the next one when it ends', function () {
    $user = paymentUser('0');
    $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 86400)]);
    $running = purchaseOrder($user, 'activated', ['update_time' => time() - 86400 * 29]);
    $next = purchaseOrder($user, 'pending_activation');
    $last = purchaseOrder($user, 'pending_activation');

    runOrderJobs();
    expect($next->fresh()->status)->toBe('pending_activation');

    $running->update(['update_time' => time() - 86400 * 30 - 10]);
    runOrderJobs();
    $user->refresh();

    expect($running->fresh()->status)->toBe('expired')
        ->and($next->fresh()->status)->toBe('activated')
        ->and($last->fresh()->status)->toBe('pending_activation')
        ->and($user->class)->toBe(1)
        ->and($user->transfer_enable)->toBe(Tools::gbToB(100))
        ->and($user->node_iplimit)->toBe(3);
});

it('adds a paid top-up to the balance once', function () {
    $user = paymentUser('5');
    $attempt = purchaseAttempt($user, Purchase::createTopup($user->id, '10.50'));

    Purchase::gatewayPaid($attempt);
    expect($user->fresh()->money)->toBe(15.5);

    Purchase::gatewayPaid($attempt);

    runOrderJobs();
    runOrderJobs();

    expect($user->fresh()->money)->toBe(15.5);
});

it('keeps a payment whose order cannot be activated', function () {
    $user = paymentUser('0');
    $invoice = Purchase::createTopup($user->id, '10.00');
    (new Order())->where('id', $invoice->order_id)->update(['product_content' => '{"amount":"x"}']);
    $attempt = purchaseAttempt($user, $invoice);

    Purchase::gatewayPaid($attempt);

    expect($attempt->fresh()->status)->toBe(1)
        ->and($invoice->fresh()->status)->toBe('paid_gateway')
        ->and((new Order())->find($invoice->order_id)->status)->toBe('pending_activation')
        ->and(runOrderJobs(...))->toThrow(RuntimeException::class, '订单 #' . $invoice->order_id . ' 处理失败');
});

it('starts the plan that was paid for first', function () {
    $user = paymentUser('100');
    $first = purchaseOrder($user, 'pending_activation');
    $later = Purchase::create($user->id, purchaseProduct()->id, '');

    Purchase::payWithBalance($later);

    expect($first->fresh()->status)->toBe('activated')
        ->and((new Order())->find($later->order_id)->status)->toBe('pending_activation')
        ->and($later->fresh()->status)->toBe('paid_balance');
});

it('keeps going when one order cannot be activated', function () {
    $user = paymentUser('0');
    $broken = purchaseOrder($user, 'pending_activation', ['product_type' => 'topup', 'product_content' => '{"amount":"x"}']);
    $good = purchaseOrder($user, 'pending_activation', ['product_type' => 'bandwidth']);

    expect(runOrderJobs(...))->toThrow(RuntimeException::class, '订单 #' . $broken->id . ' 处理失败')
        ->and($broken->fresh()->status)->toBe('pending_activation')
        ->and($good->fresh()->status)->toBe('activated');
});

it('deletes an order with its invoice', function () {
    $invoice = paymentInvoice(paymentUser('0'), '100');

    Purchase::delete($invoice->order_id);

    expect($invoice->fresh())->toBeNull()
        ->and((new Order())->find($invoice->order_id))->toBeNull();
});

it('cancels an order that is not paid in full before deleting it', function () {
    $product = purchaseProduct('100', ['stock' => 1]);
    $user = paymentUser('30');
    $invoice = Purchase::create($user->id, $product->id, '');
    Purchase::payWithBalance($invoice);

    Purchase::delete($invoice->order_id);

    expect($user->fresh()->money)->toBe(30.0)
        ->and($product->fresh()->stock)->toBe(1)
        ->and((new Order())->find($invoice->order_id))->toBeNull();
});

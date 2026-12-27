<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\UserCoupon;
use App\Services\DB;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refused;
use App\Services\View;
use App\Utils\Tools;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('activate_immediately', '1');
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->product = (new Product())->create([
        'type' => 'tabp', 'name' => 'Plan', 'price' => '9.99', 'status' => 1, 'stock' => -1,
        'content' => json_encode(['time' => 30, 'class_time' => 30, 'bandwidth' => 100, 'class' => 1, 'reset_price' => '3.33']),
        'limit' => '{"class_required":"","node_group_required":"","new_user_required":0}',
    ]);
    $this->user = function (string $money, int $discount = 15): App\Models\User {
        $user = paymentUser($money);
        $user->update(['discount' => $discount]);

        return $user->refresh();
    };
    $this->coupon = function (string $type, int $value): string {
        UserCoupon::query()->create(['code' => 'code', 'content' => json_encode(['type' => $type, 'value' => $value]), 'use_count' => 0, 'expire_time' => 0,
            'limit' => '{"product_id":"","use_time":-1,"total_use_time":-1,"new_user":0,"disabled":0}', 'create_time' => time()]);

        return 'code';
    };
    $this->due = fn (App\Models\User $user): Order => (new Order())->create([
        'user_id' => $user->id, 'product_id' => $this->product->id, 'product_type' => 'tabp', 'product_name' => 'Plan', 'price' => '9.99',
        'product_content' => $this->product->content()->lasting($this->product->periods()[0])->toJson('tabp'),
        'status' => 'activated', 'update_time' => time() - 30 * 86400 + 60, 'auto_renew' => 1,
    ]);
    $this->lines = static fn (Invoice $invoice): array => array_column(json_decode($invoice->content, true), 'price', 'name');
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('comes off the listed price, and so does a coupon', function (int $discount, ?array $coupon, string $price, array $lines) {
    $invoice = Purchase::create(($this->user)('0', $discount)->id, $this->product->id, $coupon === null ? '' : ($this->coupon)(...$coupon));

    expect($invoice->price)->toBe($price)
        ->and(Order::query()->find($invoice->order_id)->price)->toBe($price)
        ->and(($this->lines)($invoice))->toBe(['Plan' => '9.99'] + $lines)
        ->and(sprintf('%.2F', array_sum(($this->lines)($invoice))))->toBe($price);
})->with([
    'alone' => [15, null, '8.49', ['个人折扣 15%' => '-1.50']],
    'none' => [0, null, '9.99', []],
    'with one of a percentage' => [15, ['percentage', 20], '6.49', ['个人折扣 15%' => '-1.50', '优惠码 code' => '-2.00']],
    'with one that takes the rest' => [15, ['fixed', 9], '0.00', ['个人折扣 15%' => '-1.50', '优惠码 code' => '-8.49']],
    'all of it' => [100, null, '0.00', ['个人折扣 100%' => '-9.99']],
]);

it('counts when a plan renews by itself', function (string $money, bool $renews) {
    $user = ($this->user)($money);
    $old = ($this->due)($user);

    expect(PlanTime::renewals())->toContain($old->id);

    runOrderJobs();
    $new = Order::query()->where('user_id', $user->id)->latest('id')->first();

    expect($new->id !== $old->id)->toBe($renews)
        ->and(sprintf('%.2F', $user->refresh()->money))->toBe($renews ? '0.00' : $money)
        ->and($old->refresh()->renew_notified)->toBe($renews ? 0 : 1);

    if ($renews) {
        expect($new->price)->toBe('8.49')
            ->and(($this->lines)(Invoice::query()->where('order_id', $new->id)->sole()))->toBe(['Plan' => '9.99', '个人折扣 15%' => '-1.50']);

        return;
    }

    expect((string) EmailQueue::query()->where('to_email', $user->email)->sole()->array)->toContain('8.49')
        ->and(PlanTime::renewals())->not->toContain($old->id);

    $user->update(['money' => '8.49']);
    expect(PlanTime::renewals())->toContain($old->id);
})->with(['just enough' => ['8.49', true], 'a cent short' => ['8.48', false]]);

it('counts when the traffic starts over, not when the balance is topped up', function () {
    $user = ($this->user)('2.83');
    $user->update(['class' => 1, 'class_expire' => Tools::toDateTime(time() + 86400 * 10), 'u' => 5]);
    ($this->due)($user)->update(['update_time' => time() - 86400 * 20]);

    expect(PlanValue::resetPrice($user->refresh()))->toBe('2.83');

    $user->update(['money' => '2.82']);
    $invoice = Purchase::createReset($user->id);
    expect($invoice->price)->toBe('2.83')
        ->and(($this->lines)($invoice))->toBe(['重置流量（Plan）' => '3.33', '个人折扣 15%' => '-0.50'])
        ->and(fn () => Purchase::payWithBalance($invoice, false))->toThrow(Refused::class, '余额不足');

    $user->update(['money' => '2.83']);
    Purchase::payWithBalance($invoice, false);
    expect([$user->refresh()->money, $user->u])->toBe([0.0, 0])
        ->and(Purchase::createTopup($user->id, '10.00')->price)->toBe('10.00');

    $user->update(['discount' => 100, 'u' => 5]);
    Purchase::createReset($user->id);
    expect($user->refresh()->u)->toBe(0);
});

it('shows before the order is placed', function (string $theme) {
    View::$beginTime = microtime(true);
    $user = ($this->user)('0');
    $user->isLogin = true;
    $user->theme = $theme;
    $GLOBALS['user'] = $user;
    $html = (string) $this->get('/user/order/create?product_id=' . $this->product->id)->getBody();
    ($this->coupon)('percentage', 20);

    expect($html)->toContain('个人折扣 15%', '-1.50', 'id="product-buy-total">8.49')
        ->and(json_decode((string) $this->post('/user/coupon', ['coupon' => 'code', 'product_id' => $this->product->id])->getBody(), true)['data'])
        ->toBe(['coupon-code' => 'code', 'product-buy-discount' => '2.00', 'product-buy-total' => '6.49']);
})->with(['tabler', 'material']);

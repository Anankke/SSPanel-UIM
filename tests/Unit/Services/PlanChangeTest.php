<?php

declare(strict_types=1);

use App\Controllers\User\InvoiceController;
use App\Models\Config;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refused;
use App\Utils\Tools;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('activate_immediately', '1');
    Config::set('plan_change', 'credit');
    $this->user = paymentUser('0');
    $this->product = static fn (string $price = '30', array $content = []): Product => (new Product())->create([
        'type' => 'tabp', 'name' => 'Plan', 'price' => $price, 'status' => 1, 'stock' => -1,
        'content' => json_encode($content + ['time' => 30, 'class_time' => 30, 'bandwidth' => 100, 'class' => 1]),
        'limit' => '{"class_required":"","node_group_required":"","new_user_required":0}',
    ]);
    $this->bought = fn (Product $product, array $set = []): Order => (new Order())->create($set + [
        'user_id' => $this->user->id, 'product_id' => $product->id, 'product_type' => 'tabp', 'product_name' => 'Plan', 'price' => $product->price,
        'product_content' => $product->content()->lasting($product->periods()[0])->toJson('tabp'), 'status' => 'activated', 'update_time' => time(),
    ]);
    $this->has = function (int $days, int $used_gb, float $money = 0): User {
        $this->user->update([
            'class' => 1, 'class_expire' => Tools::toDateTime(time() + $days * 86400), 'u' => Tools::gbToB($used_gb), 'd' => 0,
            'transfer_enable' => Tools::gbToB(100), 'money' => $money,
        ]);

        return $this->user->refresh();
    };
    $this->order = fn (Product $product): Order => (new Order())->find(Purchase::create($this->user->id, $product->id, '')->order_id);
    $this->pay = function (Order $order, bool $in_part = false): Order {
        Purchase::payWithBalance(App\Models\Invoice::query()->where('order_id', $order->id)->sole(), $in_part);

        return $order->refresh();
    };
});

afterEach(function () {
    unset($GLOBALS['user']);
    DB::connection()->rollBack();
});

describe('what is left of a plan', function () {
    it('is the smaller part of its days and its traffic when that never starts over', function (int $days, int $used, string $value) {
        ($this->bought)(($this->product)());

        expect(PlanValue::of(($this->has)($days, $used)))->toBe($value);
    })->with([
        'more traffic than days' => [20, 20, '20.00'],
        'more days than traffic' => [20, 80, '6.00'],
        'days that somebody gave' => [90, 0, '30.00'],
        'traffic used up' => [20, 130, '0.00'],
        'ended' => [0, 0, '0.00'],
    ]);

    it('is the traffic alone for a plan without end', function () {
        ($this->bought)(($this->product)('50', ['time' => 3650, 'class_time' => 3650]));

        expect(PlanValue::of(($this->has)(26000, 25)))->toBe('37.50');
    });

    it('is its days when traffic starts over, less those whose traffic is used already', function (int $used, string $value) {
        ($this->bought)(($this->product)('365', ['time' => 365, 'class_time' => 365, 'reset_days' => 30]), ['next_reset_at' => time() + 15 * 86400]);

        expect(PlanValue::of(($this->has)(170, $used)))->toBe($value);
    })->with([[10, '170.00'], [50, '170.00'], [80, '161.00'], [100, '155.00']]);

    it('counts the days bought before at the lower price', function (string $before, string $last, string $value) {
        $product = ($this->product)('30', ['reset_days' => 30]);
        ($this->bought)(($this->product)('300', ['reset_days' => 30]));
        ($this->bought)($product, ['price' => $before, 'status' => 'expired']);
        ($this->bought)($product, ['price' => $last, 'next_reset_at' => time() + 30 * 86400]);

        expect(PlanValue::of(($this->has)(70, 0)))->toBe($value);
    })->with([['90', '30', '60.00'], ['30', '90', '120.00'], ['30', '0', '0.00'], ['10', '10', '20.00']]);

    it('does not go back beyond an order that ended another plan', function () {
        $product = ($this->product)('30', ['reset_days' => 30]);
        ($this->bought)($product, ['status' => 'expired']);
        ($this->bought)($product, ['plan_credit' => '0.00', 'next_reset_at' => time() + 86400]);

        expect(PlanValue::of(($this->has)(50, 0)))->toBe('30.00');
    });

    it('goes by the limit of the user where plans add to it', function () {
        Config::set('purchase_resets_traffic', '0');
        ($this->bought)(($this->product)());
        ($this->has)(30, 60);
        $this->user->transfer_enable = Tools::gbToB(150);

        expect(PlanValue::of($this->user))->toBe('27.00');
    });
});

it('pays nothing back of a period whose traffic was bought to start over', function (int $reset_days, int $bought_ago, string $value) {
    ($this->bought)(($this->product)('365', ['time' => 365, 'class_time' => 365, 'reset_days' => $reset_days]), [
        'next_reset_at' => $reset_days === 0 ? 0 : time() + 15 * 86400,
        'update_time' => time() - 195 * 86400,
    ]);
    ($this->bought)(($this->product)(), ['product_type' => 'reset', 'product_content' => '{}', 'update_time' => time() - $bought_ago * 86400]);

    expect(PlanValue::of(($this->has)(170, 0)))->toBe($value);
})->with([[30, 5, '155.00'], [30, 20, '170.00'], [0, 5, '0.00'], [0, 200, '170.00']]);

it('pays back what is left of the plan as another one starts, of the same class or not', function (int $class) {
    Config::set('purchase_resets_traffic', '0');
    $old = ($this->bought)(($this->product)(), ['auto_renew' => 1]);
    ($this->has)(20, 20, 50);
    $new = ($this->pay)(($this->order)(($this->product)('60', ['class' => $class, 'bandwidth' => 500])));
    $this->user->refresh();

    expect([$new->status, $new->plan_credit, $old->refresh()->status, $old->auto_renew])->toBe(['activated', '20.00', 'expired', 0])
        ->and([$this->user->money, $this->user->class, PlanValue::daysLeft($this->user)])->toBe([10.0, $class, 30])
        ->and([$this->user->u, $this->user->transfer_enable])->toBe([0, Tools::gbToB(500)])
        ->and(UserMoneyLog::query()->where('user_id', $this->user->id)->orderBy('id')->pluck('remark')->all())->toBe([
            '换成订单 #' . $new->id . '，退回订单 #' . $old->id . ' 没用完的部分',
            '支付账单 #' . App\Models\Invoice::query()->where('order_id', $new->id)->value('id'),
        ]);
})->with([1, 2]);

it('adds the days of the same product', function () {
    $product = ($this->product)();
    ($this->bought)($product);
    ($this->has)(20, 20, 30);
    $new = ($this->pay)(($this->order)($product));

    expect($new->plan_credit)->toBeNull()
        ->and($this->user->refresh()->money)->toBe(0.0)
        ->and(PlanValue::daysLeft($this->user))->toBe(50);
});

it('adds nothing but days to a plan that goes on where the site says so', function () {
    Config::set('purchase_resets_traffic', '2');
    $product = ($this->product)('30', ['reset_days' => 30]);
    $resets_at = time() + 12345;
    ($this->bought)($product, ['next_reset_at' => $resets_at]);
    ($this->has)(20, 90, 60);
    $this->user->update(['transfer_enable' => 123]);
    $new = ($this->pay)(($this->order)($product));

    expect($new->next_reset_at)->toBe($resets_at)
        ->and($this->user->refresh()->only(['u', 'transfer_enable']))->toBe(['u' => Tools::gbToB(90), 'transfer_enable' => 123])
        ->and(PlanValue::daysLeft($this->user))->toBe(50)
        ->and(PlanValue::of($this->user))->toBe('50.00');

    ($this->has)(0, 90, 60);
    $again = ($this->pay)(($this->order)($product));

    expect($again->next_reset_at)->toBe($again->update_time + 30 * 86400)
        ->and($this->user->refresh()->only(['u', 'transfer_enable']))->toBe(['u' => 0, 'transfer_enable' => Tools::gbToB(100)]);
});

it('ends the plan without a word about money where the site says so', function () {
    Config::set('plan_change', 'void');
    ($this->bought)(($this->product)());
    ($this->has)(20, 20, 60);
    $new = ($this->pay)(($this->order)(($this->product)('60')));

    expect([$new->plan_credit, $this->user->refresh()->money, PlanValue::daysLeft($this->user)])->toBe(['0.00', 0.0, 30]);
});

it('pays nothing back when plans of a class add up, or wait for each other', function (string $setting, string $value, string $status, int $days) {
    Config::set($setting, $value);
    ($this->bought)(($this->product)());
    ($this->has)(20, 20, 60);
    $new = ($this->pay)(($this->order)(($this->product)('60')));

    expect([$new->status, $new->plan_credit, $this->user->refresh()->money, PlanValue::daysLeft($this->user)])->toBe([$status, null, 0.0, $days]);
})->with([['plan_change', 'stack', 'activated', 50], ['activate_immediately', '0', 'pending_activation', 20]]);

it('has the traffic start over at the price of now, and leaves the plan as it is', function () {
    $product = ($this->product)('30', ['reset_price' => '5', 'reset_days' => 30]);
    $resets_at = time() + 86400;
    $plan = ($this->bought)($product, ['next_reset_at' => $resets_at]);
    ($this->has)(20, 90, 7);
    $order = (new Order())->find(Purchase::createReset($this->user->id)->order_id);

    expect([$order->price, $order->product_type, ($this->pay)($order)->status])->toBe(['5.00', 'reset', 'activated'])
        ->and($this->user->refresh()->only(['u', 'd', 'money', 'transfer_enable']))->toBe(['u' => 0, 'd' => 0, 'money' => 2.0, 'transfer_enable' => Tools::gbToB(100)])
        ->and([PlanValue::daysLeft($this->user), $plan->refresh()->next_reset_at, $plan->status])->toBe([20, $resets_at, 'activated']);
});

it('sells no reset without a price, or without a plan', function (array $content, int $days) {
    ($this->bought)(($this->product)('30', $content));
    ($this->has)($days, 90, 7);

    expect(fn () => Purchase::createReset($this->user->id))->toThrow(Refused::class, '现在的套餐不能单独重置流量');
})->with([[[], 20], [['reset_price' => ''], 20], [['reset_price' => '5'], 0]]);

it('gives the money for a reset back when the plan was over before it was paid', function () {
    ($this->bought)(($this->product)('30', ['reset_price' => '5']));
    ($this->has)(20, 90, 7);
    $order = (new Order())->find(Purchase::createReset($this->user->id)->order_id);
    ($this->has)(0, 90, 7);

    expect([($this->pay)($order)->status, $this->user->refresh()->money, $this->user->u])->toBe(['cancelled', 7.0, Tools::gbToB(90)])
        ->and(App\Models\Invoice::query()->where('order_id', $order->id)->value('status'))->toBe('refunded_balance');
});

it('counts what was used until it was paid', function () {
    ($this->bought)(($this->product)());
    ($this->has)(30, 0, 60);
    $order = ($this->order)(($this->product)('60'));
    ($this->has)(30, 100, 60);

    expect([($this->pay)($order)->plan_credit, $this->user->refresh()->money])->toBe(['0.00', 0.0]);
});

it('pays every plan back once, however many orders were open', function () {
    ($this->bought)(($this->product)());
    ($this->has)(20, 0, 200);
    [$first, $second] = [($this->order)(($this->product)('60')), ($this->order)(($this->product)('90'))];

    expect([($this->pay)($first)->plan_credit, ($this->pay)($second)->plan_credit, $this->user->refresh()->money])->toBe(['20.00', '60.00', 130.0]);
});

it('gives it to the balance when a gateway was paid', function () {
    ($this->bought)(($this->product)());
    ($this->has)(20, 0);
    $order = ($this->order)(($this->product)('60'));
    Purchase::gatewayPaid(Purchase::startPayment(App\Models\Invoice::query()->where('order_id', $order->id)->sole(), $this->user->id, 'Test', '60.00', 'CNY'));

    expect([$order->refresh()->status, $this->user->refresh()->money])->toBe(['activated', 20.0]);
});

it('says what is lacking and takes nothing when the old plan has become worth less than the page said', function () {
    ($this->bought)(($this->product)());
    ($this->has)(20, 0, 40.5);
    $order = ($this->order)(($this->product)('60'));
    $invoice = App\Models\Invoice::query()->where('order_id', $order->id)->sole();
    expect(PlanValue::lacking($this->user, $invoice->price, PlanValue::returnedFor($this->user, $order)))->toBeNull();

    $GLOBALS['user'] = ($this->has)(20, 50, 40.5);
    $factory = new HttpFactory();
    $answer = (new InvoiceController())->payBalance(
        (new DecoratedServerRequestFactory($factory))->createServerRequest('POST', '/')->withParsedBody(['invoice_id' => $invoice->id, 'whole' => '1']),
        (new DecoratedResponseFactory($factory, $factory))->createResponse(),
        []
    );

    expect(json_decode((string) $answer->getBody())->msg)->toBe('余额不足，还差 5.00 元')
        ->and([$invoice->refresh()->status, $this->user->refresh()->money])->toBe(['unpaid', 40.5])
        ->and(fn () => ($this->pay)($order))->toThrow(Refused::class);

    expect(($this->pay)($order, true)->status)->toBe('pending_payment')
        ->and([$invoice->refresh()->price, $this->user->refresh()->money])->toBe(['19.50', 0.0]);
});

it('still knows of a reset bought before the plan ran out while given days go on', function () {
    $plan = ($this->bought)(($this->product)(), ['update_time' => time() - 31 * 86400]);
    ($this->bought)(($this->product)(), ['product_type' => 'reset', 'product_content' => '{}', 'update_time' => time() - 5 * 86400]);
    $user = ($this->has)(20, 0);
    $before = PlanValue::of($user);

    Purchase::expire($plan->id);

    expect($plan->fresh()->status)->toBe('expired')
        ->and([$before, PlanValue::of($user)])->toBe(['0.00', '0.00']);
});

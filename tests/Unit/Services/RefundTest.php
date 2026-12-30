<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Refund;
use App\Services\Purchase\Refused;
use App\Utils\Tools;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->user = paymentUser('0');
    $this->has = function (int $class, float $days, float $used_gb, float $limit_gb, float $money = 0): User {
        $this->user->update([
            'class' => $class, 'class_expire' => Tools::toDateTime(time() + (int) ($days * 86400)), 'u' => Tools::gbToB($used_gb), 'd' => 0,
            'transfer_enable' => Tools::gbToB($limit_gb), 'money' => $money,
        ]);

        return $this->user->refresh();
    };
    $this->order = function (string $type, string $price, array $content, array $set = []): Order {
        $order = (new Order())->create($set + [
            'user_id' => $this->user->id, 'product_id' => 1, 'product_type' => $type, 'product_name' => 'Thing', 'price' => $price,
            'product_content' => json_encode($content), 'status' => 'activated', 'update_time' => time(),
        ]);
        (new Invoice())->create([
            'user_id' => $this->user->id, 'order_id' => $order->id, 'price' => $price, 'status' => 'paid_gateway', 'content' => '[]',
            'type' => $type === 'topup' ? 'topup' : 'product',
        ]);

        return $order;
    };
    $this->invoice = static fn (Order $order): Invoice => Invoice::query()->where('order_id', $order->id)->sole();
});

afterEach(function () {
    DB::connection()->rollBack();
});

const REFUND_PLAN = ['time' => 30, 'class_time' => 30, 'bandwidth' => 100, 'class' => 1];

it('pays a plan back and takes back what it gave', function (bool $unused_only, string $amount) {
    ($this->has)(1, 20, 20, 100, 5);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN, ['auto_renew' => 1, 'next_reset_at' => time() + 86400, 'coupon' => 'kept']);

    expect(Refund::give($order->id, $unused_only))->toBe($amount);
    $user = $this->user->refresh();
    $order->refresh();

    expect([$order->status, $order->auto_renew, $order->next_reset_at])->toBe(['refunded', 0, 0])
        ->and([$user->class, $user->transfer_enable, $user->u, PlanValue::daysLeft($user)])->toBe([0, 0, 0, 0])
        ->and($user->money)->toBe(5 + (float) $amount)
        ->and((float) UserMoneyLog::query()->where('user_id', $user->id)->sum('amount'))->toBe((float) $amount)
        ->and(($this->invoice)($order)->status)->toBe('refunded_balance')
        ->and(json_decode(($this->invoice)($order)->content)[0]->price)->toBe('-' . $amount)
        ->and($user->isNewUser())->toBeFalse()
        ->and(static fn () => Refund::give($order->id, $unused_only))->toThrow(Refused::class);
})->with([[false, '30.00'], [true, '20.00']]);

it('starts the plan that waits behind the one that is paid back', function () {
    ($this->has)(1, 20, 20, 100);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN);
    $next = ($this->order)('tabp', '60.00', ['bandwidth' => 300] + REFUND_PLAN, ['status' => 'pending_activation']);

    Refund::give($order->id, false);
    $user = $this->user->refresh();

    expect($next->refresh()->status)->toBe('activated')
        ->and([$user->class, $user->transfer_enable, PlanValue::daysLeft($user)])->toBe([1, Tools::gbToB(300), 30]);
});

it('goes back to the plan below, and only from the last one on', function (int $mode, int $limit_gb, int $left_gb, string $unused) {
    Config::set('purchase_resets_traffic', (string) $mode);
    ($this->has)(1, 50, 40, $limit_gb);
    $first = ($this->order)('tabp', '30.00', REFUND_PLAN, ['update_time' => time() - 10 * 86400]);
    $last = ($this->order)('tabp', '60.00', ['bandwidth' => 200] + REFUND_PLAN);

    expect(static fn () => Refund::give($first->id, false))->toThrow(Refused::class, '请先退那一张')
        ->and(Refund::preview($last)[0]->unused)->toBe($unused);

    Refund::give($last->id, false);
    $user = $this->user->refresh();

    expect([$user->class, PlanValue::daysLeft($user), $user->transfer_enable, $user->u])->toBe([1, 20, Tools::gbToB($left_gb), Tools::gbToB(40)])
        ->and(Refund::preview($first->refresh())[0]->full)->toBe('30.00');
})->with([
    'traffic started over' => [1, 200, 100, '48.00'],
    'traffic was added' => [0, 300, 100, '60.00'],
    'only days were added' => [2, 100, 100, '60.00'],
]);

it('counts traffic used ahead of time against the days until it starts over', function () {
    ($this->has)(1, 20, 90, 100);
    $order = ($this->order)('tabp', '30.00', ['reset_days' => 30] + REFUND_PLAN, ['next_reset_at' => time() + 20 * 86400]);

    expect(Refund::preview($order)[0]->unused)->toBe('3.00');
});

it('pays back the traffic of a pack that is left', function (int $class, float $used, float $limit, string $unused, float $limit_after) {
    ($this->has)($class, 20, $used, $limit);
    ($this->order)('tabp', '30.00', REFUND_PLAN, ['update_time' => time() - 86400]);
    $pack = ($this->order)('bandwidth', '10.00', ['bandwidth' => 50]);

    expect(Refund::give($pack->id, true))->toBe($unused);
    $user = $this->user->refresh();

    expect([$user->transfer_enable, $user->class, PlanValue::daysLeft($user)])->toBe([Tools::gbToB($limit_after), $class, 20]);
})->with([
    'none used' => [1, 80, 150, '10.00', 100],
    'some used' => [1, 120, 150, '6.00', 120],
    'all used' => [1, 160, 150, '0.00', 150],
    'gone since the plan started over' => [1, 0, 100, '0.00', 100],
    'without a plan' => [0, 0, 60, '10.00', 10],
]);

it('takes back the days of a time pack and leaves the traffic', function () {
    ($this->has)(1, 35, 40, 100);
    ($this->order)('tabp', '30.00', REFUND_PLAN, ['update_time' => time() - 5 * 86400]);
    $pack = ($this->order)('time', '9.00', ['time' => 10, 'class_time' => 10, 'class' => 1]);

    expect(Refund::give($pack->id, true))->toBe('9.00');
    $user = $this->user->refresh();

    expect([$user->class, PlanValue::daysLeft($user), $user->transfer_enable])->toBe([1, 25, Tools::gbToB(100)]);
});

it('takes a top-up out of the balance', function () {
    ($this->has)(0, 0, 0, 0, 12.5);
    $order = ($this->order)('topup', '10.00', ['amount' => '10.00']);

    expect(static fn () => Refund::give($order->id, true))->toThrow(Refused::class)
        ->and(Refund::give($order->id, false))->toBe('10.00')
        ->and($this->user->refresh()->money)->toBe(2.5)
        ->and($order->refresh()->status)->toBe('refunded')
        ->and(($this->invoice)($order)->status)->toBe('refunded_topup');
});

it('says what the balance lacks for a top-up', function () {
    ($this->has)(0, 0, 0, 0, 7.6);
    $order = ($this->order)('topup', '10.00', ['amount' => '10.00']);

    expect(static fn () => Refund::give($order->id, false))->toThrow(Refused::class, '还差 2.40 元')
        ->and([$order->refresh()->status, $this->user->refresh()->money])->toBe(['activated', 7.6]);
});

it('refuses what it cannot take back', function (string $type, string $status) {
    ($this->has)(1, 20, 0, 100);
    $order = ($this->order)($type, '10.00', [], ['status' => $status]);

    expect(static fn () => Refund::give($order->id, false))->toThrow(Refused::class)
        ->and($this->user->refresh()->money)->toBe(0.0);
})->with([['reset', 'activated'], ['tabp', 'pending_payment'], ['tabp', 'pending_activation'], ['tabp', 'expired'], ['tabp', 'cancelled'], ['tabp', 'refunded']]);

it('pays an old order that does not tell what it gave back as a whole only', function (string $type, array $content) {
    ($this->has)(2, 20, 0, 100);
    $order = ($this->order)($type, '10.00', $content);

    expect(Refund::preview($order)[0]->unused)->toBeNull()
        ->and(static fn () => Refund::give($order->id, true))->toThrow(Refused::class, '只能全退')
        ->and(Refund::give($order->id, false))->toBe('10.00');
    $user = $this->user->refresh();

    expect([$user->class, PlanValue::daysLeft($user), $user->transfer_enable])->toBe([2, 20, Tools::gbToB(100)]);
})->with([['tabp', []], ['tabp', ['time' => 30, 'class_time' => 30]], ['time', []], ['bandwidth', []]]);

it('counts traffic too when no plan is below, whatever a trial or an administrator gave', function (int $mode) {
    Config::set('purchase_resets_traffic', (string) $mode);
    ($this->has)(1, 35, 90, 100);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN);

    expect(Refund::give($order->id, true))->toBe('3.00');
    $user = $this->user->refresh();

    expect([$user->class, PlanValue::daysLeft($user), $user->transfer_enable])->toBe([1, 5, 0]);
})->with([1, 2]);

it('knows a pack that is gone since the traffic started over', function (int $recorded, int $bought, string $unused, int $limit_after) {
    ($this->has)(1, 20, 0, 150);
    $this->user->update(['traffic_started_at' => $recorded === 0 ? 0 : time() - $recorded * 86400]);
    ($this->order)('tabp', '90.00', ['class_time' => 90, 'time' => 90, 'reset_days' => 30] + REFUND_PLAN, [
        'update_time' => time() - 70 * 86400, 'next_reset_at' => time() + 20 * 86400,
    ]);
    $pack = ($this->order)('bandwidth', '10.00', ['bandwidth' => 50], ['update_time' => time() - $bought * 86400]);
    ($this->order)('bandwidth', '10.00', ['bandwidth' => 50]);

    expect(Refund::give($pack->id, true))->toBe($unused)
        ->and($this->user->refresh()->transfer_enable)->toBe(Tools::gbToB($limit_after));
})->with([
    'written down' => [5, 6, '0.00', 150],
    'written down, bought later' => [5, 4, '10.00', 100],
    'told by the period' => [0, 11, '0.00', 150],
    'told by the period, bought later' => [0, 9, '10.00', 100],
]);

it('has a pack paid back before what would take it along', function (string $type) {
    ($this->has)(1, 20, 20, 150);
    $plan = ($this->order)($type, '30.00', REFUND_PLAN);
    $pack = ($this->order)('bandwidth', '10.00', ['bandwidth' => 50]);

    expect(static fn () => Refund::give($plan->id, true))->toThrow(Refused::class, '请先退流量包的订单 #' . $pack->id);
    Refund::give($pack->id, true);

    expect(Refund::give($plan->id, true))->toBe('20.00');
})->with(['tabp', 'time']);

it('gives the group and the limits of the plan below back', function () {
    ($this->has)(1, 50, 0, 200);
    $this->user->update(['node_group' => 2, 'node_speedlimit' => 500, 'node_iplimit' => 10]);
    ($this->order)('tabp', '30.00', ['node_group' => 1, 'speed_limit' => 100, 'ip_limit' => 3] + REFUND_PLAN, ['update_time' => time() - 10 * 86400]);
    ($this->order)('time', '9.00', ['class_time' => 10, 'class' => 1, 'ip_limit' => 4], ['update_time' => time() - 5 * 86400]);
    $last = ($this->order)('tabp', '60.00', ['node_group' => 2, 'speed_limit' => 500, 'ip_limit' => 10] + REFUND_PLAN);

    Refund::give($last->id, false);
    $user = $this->user->refresh();

    expect([$user->node_group, $user->node_speedlimit, $user->node_iplimit])->toBe([1, 100, 4]);
});

it('pays back a plan whose own days are over while the user is on the days it added', function () {
    ($this->has)(1, 29, 0, 100);
    $bought = ['status' => 'expired', 'create_time' => time() - 31 * 86400, 'update_time' => time() - 31 * 86400];
    $first = ($this->order)('tabp', '30.00', REFUND_PLAN, $bought);
    $second = ($this->order)('tabp', '30.00', REFUND_PLAN, $bought);

    expect(static fn () => Refund::give($first->id, false))->toThrow(Refused::class, '只有已激活')
        ->and(Refund::give($second->id, true))->toBe('29.00')
        ->and($this->user->refresh()->class)->toBe(0)
        ->and(static fn () => Refund::give($first->id, false))->toThrow(Refused::class, '只有已激活');
});

it('takes no plan that was over long ago for the one below', function () {
    ($this->has)(1, 40, 0, 200);
    $old = ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'status' => 'expired', 'create_time' => time() - 60 * 86400, 'update_time' => time() - 60 * 86400,
    ]);
    ($this->order)('time', '9.00', ['class_time' => 10, 'class' => 1], ['update_time' => time() - 60]);
    $last = ($this->order)('tabp', '60.00', ['bandwidth' => 200] + REFUND_PLAN);

    Refund::give($last->id, false);

    expect($this->user->refresh()->transfer_enable)->toBe(0)
        ->and(static fn () => Refund::give($old->id, false))->toThrow(Refused::class);
});

it('does not pay back again what another plan has ended', function () {
    ($this->has)(1, 30, 0, 100);
    $old = ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'status' => 'expired', 'create_time' => time() - 86400, 'update_time' => time() - 86400,
    ]);
    $new = ($this->order)('tabp', '60.00', REFUND_PLAN, ['plan_credit' => '29.00']);
    Refund::give($new->id, false);
    ($this->has)(1, 20, 0, 100);

    expect(static fn () => Refund::give($old->id, false))->toThrow(Refused::class, '只有已激活');
});

it('counts the days of plans that waited from when they started', function () {
    ($this->has)(1, 10, 0, 100);
    $day = static fn (int $created, int $started, string $status): array => [
        'status' => $status, 'create_time' => time() - $created * 86400, 'update_time' => time() - $started * 86400,
    ];
    ($this->order)('tabp', '45.00', ['class' => 2] + REFUND_PLAN, $day(100, 100, 'expired'));
    ($this->order)('tabp', '30.00', REFUND_PLAN, $day(90, 60, 'expired'));
    ($this->order)('time', '9.00', ['class_time' => 10, 'class' => 1], $day(55, 55, 'activated'));
    $last = ($this->order)('tabp', '30.00', REFUND_PLAN, $day(54, 30, 'expired'));

    expect(Refund::give($last->id, true))->toBe('10.00')
        ->and($this->user->refresh()->class)->toBe(0);
});

it('pays back both of two plans that came from another panel, the first as expired', function () {
    ($this->has)(1, 49, 0, 100);
    $first = ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'status' => 'expired', 'create_time' => time() - 11 * 86400, 'update_time' => time() - 11 * 86400,
    ]);
    $second = ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'create_time' => time() - 10 * 86400, 'update_time' => time() + 19 * 86400,
    ]);

    expect([Refund::give($second->id, true), Refund::give($first->id, true)])->toBe(['30.00', '19.00'])
        ->and($this->user->refresh()->class)->toBe(0);
});

it('knows that a plan is over whose end was written where its start belongs', function () {
    ($this->has)(1, 20, 0, 100);
    $over = ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'status' => 'expired', 'create_time' => time() - 31 * 86400, 'update_time' => time() - 86400,
    ]);

    expect(static fn () => Refund::give($over->id, true))->toThrow(Refused::class, '只有已激活');
});

it('does not pay back a time pack whose days are over', function (int $class, float $days) {
    ($this->has)($class, $days, 0, 100);
    $over = ($this->order)('time', '9.00', ['class_time' => 10, 'class' => 1], ['update_time' => time() - 15 * 86400]);
    ($this->order)('time', '15.00', ['class_time' => 20, 'class' => 1], ['update_time' => time() - 14 * 86400]);

    expect(static fn () => Refund::give($over->id, false))->toThrow(Refused::class, '只有已激活');
})->with([[1, 15], [0, -1]]);

it('sees a plan that started as it ended the renewal of another', function () {
    ($this->has)(1, 30, 0, 100);
    ($this->order)('tabp', '45.00', ['class' => 2] + REFUND_PLAN, ['status' => 'expired', 'create_time' => time()]);
    $plan = ($this->order)('tabp', '30.00', REFUND_PLAN, ['plan_credit' => '0.00']);

    expect(Refund::give($plan->id, true))->toBe('30.00')
        ->and($this->user->refresh()->class)->toBe(0);
});

it('takes back what the plan gave where the traffic stays when a class ends', function (int $mode, int $used, int $limit, int $limit_after) {
    Config::set('class_expire_reset_traffic', '-1');
    Config::set('purchase_resets_traffic', (string) $mode);
    ($this->has)(1, 30, $used, $limit);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN);

    Refund::give($order->id, false);
    $user = $this->user->refresh();

    expect([$user->class, $user->transfer_enable, $user->u])->toBe([0, Tools::gbToB($limit_after), Tools::gbToB($used)]);
})->with([[1, 0, 100, 0], [1, 0, 108, 8], [1, 20, 108, 28], [1, 104, 108, 108], [0, 0, 107, 7]]);

it('goes by when a plan was bought where the time of its start came out too late', function (string $status, int $created, int $updated) {
    ($this->has)(1, 60, 0, 150);
    ($this->order)('tabp', '30.00', REFUND_PLAN, [
        'status' => $status, 'create_time' => time() - $created * 86400, 'update_time' => time() - $updated * 86400,
    ]);
    ($this->order)('tabp', '30.00', REFUND_PLAN, ['create_time' => time() - 31 * 86400, 'update_time' => time() - 31 * 86400]);
    $pack = ($this->order)('bandwidth', '10.00', ['bandwidth' => 50], ['update_time' => time() - 5 * 86400]);

    expect(Refund::give($pack->id, true))->toBe('10.00');
})->with(['written once more at its end' => ['expired', 31, 1], 'counted back from its end' => ['activated', 10, -49]]);

it('sees a time pack that started with the plan that ended another', function () {
    ($this->has)(1, 50, 0, 100);
    $started = ['update_time' => time()];
    $pack = ($this->order)('time', '15.00', ['class_time' => 20, 'class' => 1], $started);
    ($this->order)('tabp', '60.00', REFUND_PLAN, ['plan_credit' => '0.00'] + $started);

    expect(Refund::give($pack->id, true))->toBe('15.00')
        ->and(PlanValue::daysLeft($this->user->refresh()))->toBe(30);
});

it('leaves the traffic as a class that ends by itself does', function (string $setting, int $limit_gb, int $used_gb) {
    Config::set('class_expire_reset_traffic', $setting);
    ($this->has)(1, 5, 40, 100);
    $pack = ($this->order)('time', '9.00', ['class_time' => 10, 'class' => 1]);

    Refund::give($pack->id, false);
    $user = $this->user->refresh();

    expect([$user->class, $user->transfer_enable, $user->u])->toBe([0, Tools::gbToB($limit_gb), Tools::gbToB($used_gb)]);
})->with([['0', 0, 0], ['5', 5, 0], ['-1', 100, 40]]);

it('says what the user has when the plan that waits has started, and changes nothing', function () {
    ($this->has)(1, 20, 20, 100);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN);
    $next = ($this->order)('tabp', '60.00', ['bandwidth' => 300] + REFUND_PLAN, ['status' => 'pending_activation']);

    [, $after, $starts] = Refund::preview($order);

    expect([$after->class, $after->transfer_enable, PlanValue::daysLeft($after), $starts])->toBe([1, Tools::gbToB(300), 30, [$next->id]])
        ->and([$order->refresh()->status, $next->refresh()->status, $this->user->refresh()->money])->toBe(['activated', 'pending_activation', 0.0])
        ->and(UserMoneyLog::query()->where('user_id', $this->user->id)->exists())->toBeFalse();
});

it('takes back the reward of the inviter as far as he has it', function (
    bool $unused_only,
    string $commission,
    float $money,
    array $after,
    array $noted
) {
    ($this->has)(1, 15, 0, 100);
    $order = ($this->order)('tabp', '30.00', REFUND_PLAN);
    $inviter = paymentUser((string) $money);
    $inviter->update(['commission' => $commission]);
    (new Payback())->add(30, $this->user->id, $inviter->id, 6, ($this->invoice)($order)->id);

    Refund::give($order->id, $unused_only);
    $inviter->refresh();
    $reward = Payback::query()->where('ref_by', $inviter->id)->sole();

    expect([$inviter->commission, $inviter->money])->toBe($after)
        ->and([$reward->taken_back, $reward->not_taken_back])->toBe($noted);
})->with([
    'all from the commission' => [false, '10.00', 5, ['4.00', 5.0], ['6.00', '0.00']],
    'the rest from the balance' => [false, '4.00', 5, ['0.00', 3.0], ['6.00', '0.00']],
    'not all there' => [false, '1.00', 2, ['0.00', 0.0], ['3.00', '3.00']],
    'half of it' => [true, '10.00', 0, ['7.00', 0.0], ['3.00', '0.00']],
]);

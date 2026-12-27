<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\User;
use App\Services\DB;
use App\Services\Entitlement;
use App\Services\Purse;
use App\Services\Wallet;
use App\Utils\Tools;
use Illuminate\Database\Eloquent\Builder;
use function array_map;
use function array_values;
use function bcadd;
use function bccomp;
use function bcdiv;
use function bcmul;
use function bcsub;
use function max;
use function min;
use function sprintf;
use function time;

/**
 * Gives the money for an activated order back to the balance and takes back what the order gave. Of a top-up it takes the
 * money out of the balance, the administrator pays it back outside the panel. It locks in the order that Purchase does.
 */
final readonly class Refund
{
    private const NOT_ACTIVE = '只有已激活、或者用户还剩着它的天数的订单能退款';

    /**
     * @param numeric-string $full
     * @param numeric-string|null $unused null when there is no such part
     * @param User $after the user without the order, not saved
     * @param bool $had_cleared whether the order had the used traffic start over that now counts for the plan below
     */
    private function __construct(
        public string $full,
        public ?string $unused,
        public User $after,
        public bool $had_cleared = false
    ) {
    }

    /**
     * What a refund would do. It really does it and rolls it back, so that this is also true for the plan that starts next.
     *
     * @return array{Refund, User, list<int>} with the user after it and the ids of the orders that start
     *
     * @throws Refused
     */
    public static function preview(Order $order): array
    {
        $rows = self::rowsOf($order->id);
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $refund = self::take($order->id, $rows, false)[0];
            $waiting = Order::query()->where('user_id', $order->user_id)->where('status', 'pending_activation')->pluck('id')->all();
            Purchase::startPaid($order->user_id);
            $orders = Order::query();
            $orders->whereIn('id', $waiting)->where('status', 'activated');

            return [
                $refund,
                User::query()->findOrFail($order->user_id),
                array_values($orders->oldest('id')->pluck('id')->all()),
            ];
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * @param bool $unused_only whether what the user has used stays paid
     *
     * @return numeric-string what was paid back
     *
     * @throws Refused
     */
    public static function give(int $order_id, bool $unused_only): string
    {
        $rows = self::rowsOf($order_id);
        $paid_back = DB::connection()->transaction(static fn (): string => self::take($order_id, $rows, $unused_only)[1], 3);

        Purchase::startPaid($rows['user']);

        return $paid_back;
    }

    /**
     * What to lock, read before the transaction: its first plain read may only come once all is locked.
     *
     * The orders include those that starting the next plan locks, which otherwise come after the user.
     *
     * @return array{orders: list<int>, user: int, invoice: int, inviters: list<int>}
     */
    private static function rowsOf(int $order_id): array
    {
        $invoice_id = (int) Invoice::query()->where('order_id', $order_id)->value('id');
        $user_id = (int) Order::query()->where('id', $order_id)->value('user_id');
        $orders = Order::query()->where('user_id', $user_id)->where(static function (Builder $query): void {
            $query->where('status', 'pending_activation')
                ->orWhere('auto_renew', 1)
                ->orWhere(static function (Builder $query): void {
                    $query->where('status', 'activated')->where('product_type', 'tabp');
                });
        });

        return [
            'orders' => array_values([$order_id, ...$orders->pluck('id')->all()]),
            'user' => $user_id,
            'invoice' => $invoice_id,
            'inviters' => array_values(Payback::query()->where('invoice_id', $invoice_id)->pluck('ref_by')->all()),
        ];
    }

    /**
     * @param array{orders: list<int>, user: int, invoice: int, inviters: list<int>} $rows
     *
     * @return array{Refund, numeric-string} with what was paid back
     *
     * @throws Refused
     */
    private static function take(int $order_id, array $rows, bool $unused_only): array
    {
        $order = Order::findAllLocked($rows['orders'])->firstWhere('id', $order_id) ?? throw new Refused('订单不存在');
        $invoice = Invoice::findLocked($rows['invoice']) ?? throw new Refused('关联账单不存在');
        $refund = self::of($order, User::findAllLocked([$rows['user'], ...$rows['inviters']])->firstWhere('id', $rows['user']));
        $amount = $unused_only
            ? $refund->unused ?? throw new Refused('这张订单只能全退')
            : $refund->full;

        $changed = Order::query()->where('id', $order->id)->where('status', $order->status)
            ->update(['status' => 'refunded', 'auto_renew' => 0, 'next_reset_at' => 0]);

        if ($changed !== 1) {
            throw new Refused('这张订单已经退过了');
        }

        $refund->after->save();

        if ($order->product_type === 'topup') {
            Wallet::debit($order->user_id, $amount, '充值订单 #' . $order->id . ' 退款扣回');
            $invoice->status = 'refunded_topup';
        } else {
            if (bccomp($amount, '0', 2) > 0) {
                Wallet::credit($order->user_id, $amount, '订单 #' . $order->id . ' 退款');
            }

            $invoice->addLine('退款至账户余额', '-' . $amount);
            $invoice->status = 'refunded_balance';
        }

        $invoice->update_time = time();
        $invoice->save();
        self::takeBackRewards($invoice, $unused_only ? $amount : $order->price, $order->price);

        return [$refund, $amount];
    }

    /**
     * @throws Refused
     */
    private static function of(Order $order, ?User $user): self
    {
        if ($order->status !== 'activated' && ($order->status !== 'expired' || $order->product_type !== 'tabp')) {
            throw new Refused(self::NOT_ACTIVE);
        }

        if ($user === null) {
            throw new Refused('用户不存在');
        }

        return match ($order->product_type) {
            'reset' => throw new Refused('重置流量的订单不能退：清掉的已用流量没有留下记录，收不回来。要补偿用户，请到用户页调整余额'),
            'topup' => self::ofTopup($order, $user),
            'bandwidth' => self::ofPack($order, $user),
            default => self::ofDays($order, $user),
        };
    }

    /**
     * @throws Refused
     */
    private static function ofTopup(Order $order, User $user): self
    {
        $amount = sprintf('%.2F', $order->content()->amount ?? $order->price);
        $lacking = bcsub($amount, sprintf('%.2F', $user->money), 2);

        if (bccomp($lacking, '0', 2) > 0) {
            throw new Refused('用户的余额不够扣回这笔充值，还差 ' . $lacking . ' 元');
        }

        return new self($amount, null, clone $user);
    }

    private static function ofPack(Order $order, User $user): self
    {
        $after = clone $user;
        Entitlement::takeTraffic($after, PlanValue::unusedTraffic($user, $order));

        return new self($order->price, PlanValue::ofOrder($user, $order), $after);
    }

    /**
     * A plan or a time pack. The days of the last one lie behind those of the others, so it goes first.
     *
     * @throws Refused
     */
    private static function ofDays(Order $order, User $user): self
    {
        $content = $order->content();
        $stack = $user->class === $content->class && PlanValue::daysLeft($user) > 0 ? Stack::of($user) : null;
        $after = clone $user;

        if ($stack?->has($order) !== true) {
            // A time pack never expires. Refunding one whose days are over would make those behind it look over as well.
            $is_over = $order->status === 'expired' || ($order->product_type === 'time' && $content->class_time > 0
                && ($stack !== null || Stack::startOf($order) + $content->class_time * 86400 <= time()));

            return $is_over
                ? throw new Refused(self::NOT_ACTIVE)
                : new self($order->price, PlanValue::ofOrder($user, $order), $after);
        }

        $last = $stack->last();

        if ($last !== null && $last->id !== $order->id) {
            throw new Refused('这张订单后面还叠着订单 #' . $last->id . '，请先退那一张');
        }

        $days = min(PlanValue::daysLeft($user), $content->class_time);
        $goes_on = Entitlement::takeDays($after, $content->class_time);
        $below = $stack->below($order);
        $plan_below = self::firstPlan($below);
        $keeps_traffic = $goes_on && $plan_below !== null && PlanValue::addsDaysOnly();

        if (! $goes_on) {
            self::checkPacks($user);
        }

        $traffic = Entitlement::trafficWithoutClass();

        if (! $goes_on && $user->class > 0) {
            Entitlement::endClass($after, $traffic);
        }

        if (! $goes_on && $user->class > 0 && $traffic === null && $order->product_type === 'tabp') {
            Entitlement::takeTraffic($after, self::unusedOfPlan($user, $order));
        } elseif (($goes_on || $user->class <= 0) && $order->product_type === 'tabp' && ! $keeps_traffic) {
            self::takePlanTraffic($after, $user, $order, $plan_below);
        }

        if ($goes_on) {
            Entitlement::giveLimitsBack($after, array_map(static fn (Order $other): Content => $other->content(), $below));
        }

        return new self(
            $order->price,
            PlanValue::ofOrder($user, $order, $days, $keeps_traffic),
            $after,
            $goes_on && $order->product_type === 'tabp' && $plan_below !== null && Config::obtain('purchase_resets_traffic') === 1
        );
    }

    /**
     * @param list<Order> $orders
     */
    private static function firstPlan(array $orders): ?Order
    {
        foreach ($orders as $order) {
            if ($order->product_type === 'tabp') {
                return $order;
            }
        }

        return null;
    }

    /**
     * When the class ends, traffic starts over and takes the packs along, or it can no longer be told apart from theirs.
     *
     * @throws Refused
     */
    private static function checkPacks(User $user): void
    {
        $packs = Order::query();
        $packs->where('product_type', 'bandwidth')->where('status', 'activated');

        foreach ($packs->where('user_id', $user->id)->latest('id')->get() as $pack) {
            if (PlanValue::unusedTraffic($user, $pack) > 0) {
                throw new Refused('用户还有没用完的流量包，请先退流量包的订单 #' . $pack->id . '，再退这张');
            }
        }
    }

    /**
     * What the user has used stays used: it counts for the plan that goes on.
     */
    private static function takePlanTraffic(User $after, User $user, Order $order, ?Order $below): void
    {
        if (Config::obtain('purchase_resets_traffic') === 0) {
            Entitlement::takeTraffic($after, self::unusedOfPlan($user, $order));

            return;
        }

        $bytes = Tools::gbToB($order->content()->bandwidth);
        Entitlement::takeTraffic($after, $bytes, Tools::gbToB($below?->content()->bandwidth ?? 0));
    }

    /**
     * Bytes that the user has left of those of a plan. Where plans start the traffic over, theirs is used first.
     */
    private static function unusedOfPlan(User $user, Order $order): int
    {
        $bytes = Tools::gbToB($order->content()->bandwidth);
        $used = $user->u + $user->d;
        $left = Config::obtain('purchase_resets_traffic') === 0 ? $user->transfer_enable - $used : $bytes - $used;

        return max(0, min($bytes, $left));
    }

    /**
     * From the commission first, then from the balance. What both lack is only written down.
     *
     * @param numeric-string $part
     * @param numeric-string $of
     */
    private static function takeBackRewards(Invoice $invoice, string $part, string $of): void
    {
        foreach (Payback::query()->where('invoice_id', $invoice->id)->oldest('id')->get() as $reward) {
            $wanted = bccomp($part, $of, 2) === 0
                ? $reward->ref_get
                : bcadd(bcdiv(bcmul($reward->ref_get, $part, 6), $of, 6), '0', 2);
            $left = $wanted;

            foreach ([Purse::Commission, Purse::Money] as $purse) {
                $has = sprintf('%.2F', User::query()->where('id', $reward->ref_by)->value($purse->value) ?? 0);
                $taken = bccomp($has, $left, 2) < 0 ? $has : $left;

                if (bccomp($taken, '0', 2) > 0) {
                    Wallet::debit($reward->ref_by, $taken, '账单 #' . $invoice->id . ' 退款，收回返利', $purse);
                    $left = bcsub($left, $taken, 2);
                }
            }

            $reward->taken_back = bcsub($wanted, $left, 2);
            $reward->not_taken_back = $left;
            $reward->save();
        }
    }
}

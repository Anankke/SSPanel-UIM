<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use function strtotime;
use function time;

final class PlanTime
{
    // Longer than two cron runs, so that the plan never ends before it is renewed.
    public const RENEW_AHEAD = 600;

    public static function endOf(Order $order): int
    {
        return $order->update_time + $order->content()->time * 86400;
    }

    public static function hasEnded(User $user): bool
    {
        if ($user->class !== 0) {
            return strtotime($user->class_expire) <= time();
        }

        $orders = Order::query();
        $orders->whereIn('product_type', ['tabp', 'time'])->whereIn('status', ['activated', 'expired']);
        $latest = $orders->where('user_id', $user->id)->latest('id')->first();

        return $latest !== null && ($latest->status === 'expired' || $latest->content()->class > 0);
    }

    // The day of slack covers daylight saving time.
    public static function endedEarly(Order $order, User $user): bool
    {
        $end = strtotime($user->class_expire);
        $class_time = $order->content()->class_time;

        return $class_time > 0 && $end <= time() && $end + 86400 < $order->update_time + $class_time * 86400;
    }

    public static function periodOf(User $user): ?Order
    {
        $orders = Order::query();
        $orders->whereIn('status', ['activated', 'expired']);
        $order = $orders->where('user_id', $user->id)
            ->where('product_type', 'tabp')
            ->where('next_reset_at', '>', 0)
            ->latest('id')
            ->first();
        $has_class = strtotime($user->class_expire) > time();

        return $order === null || $order->content()->reset_days <= 0 || ! $has_class || self::periodsEnded($order, true)
            ? null
            : $order;
    }

    public static function nextReset(User $user): ?int
    {
        $at = self::periodOf($user)?->next_reset_at;

        return $at === null || $at >= strtotime($user->class_expire) ? null : $at;
    }

    // 连买两份时天数叠在一起，订单自己到期以后等级还在：没有更新的单，就接着按它重置
    public static function periodsEnded(Order $order, bool $has_class): bool
    {
        return self::endOf($order) <= time() && (! $has_class || Order::query()
            ->where('user_id', $order->user_id)
            ->where('product_type', 'tabp')
            ->whereIn('status', ['activated', 'expired'])
            ->where('id', '>', $order->id)
            ->exists());
    }

    // An order from before there were periods only tells what was paid, which a coupon may have lowered.
    public static function renewalPeriod(Order $order, Product $product): Period
    {
        $bought = $order->content();

        return $product->period($bought->time) ?? $bought->periods[0] ?? $product->periods()[0];
    }

    public static function isDue(Order $order): bool
    {
        return $order->status === 'expired'
            || ($order->status === 'activated' && self::endOf($order) - self::RENEW_AHEAD <= time());
    }

    /** @return array<int> */
    public static function overdue(): array
    {
        return Order::query()->where('status', 'activated')
            ->where('product_type', 'tabp')
            ->oldest('id')
            ->get(['id', 'update_time', 'product_content'])
            ->filter(static fn (Order $order): bool => self::endOf($order) < time())
            ->pluck('id')
            ->all();
    }

    /** @return array<int> */
    public static function renewals(): array
    {
        $orders = Order::query();
        $orders->leftJoin('user', 'user.id', '=', 'order.user_id')
            ->whereIn('order.status', ['activated', 'expired']);
        $due = $orders->where('order.auto_renew', 1)
            ->oldest('order.id')
            ->get(['order.*', 'user.money', 'user.discount'])
            ->filter(static fn (Order $order): bool => self::isDue($order));
        $products = Product::query()->findMany($due->pluck('product_id')->unique()->all());

        return $due->filter(static function (Order $order) use ($products): bool {
            $product = $products->find($order->product_id);

            return $order->renew_notified === 0
                || $product?->canAutoRenew() !== true
                || (float) $order->getAttribute('money') >= (float) Quote::withoutCoupon(
                    (int) $order->getAttribute('discount'),
                    self::renewalPeriod($order, $product)->price
                )->price;
        })->pluck('id')->all();
    }

    /** @return array<int> */
    public static function resets(): array
    {
        return Order::query()->whereIn('status', ['activated', 'expired'])
            ->whereBetween('next_reset_at', [1, time()])
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Config;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Utils\Tools;
use Illuminate\Database\Eloquent\Collection;
use function bcadd;
use function bccomp;
use function bcdiv;
use function bcmul;
use function bcround;
use function bcsub;
use function ceil;
use function max;
use function min;
use function sprintf;
use function strtotime;
use function time;

final class PlanValue
{
    private const DAY = 86400;
    private const DAYS_ONLY = 2;

    public static function current(User $user): ?Order
    {
        return self::plans($user)->first(static fn (Order $order): bool => $order->content()->class === $user->class);
    }

    public static function resettable(User $user): ?Product
    {
        $product = $user->class > 0 && self::daysLeft($user) > 0 ? Product::query()->find(self::current($user)?->product_id) : null;

        return $product?->content()->reset_price === null ? null : $product;
    }

    public static function resetPrice(User $user): ?string
    {
        $listed = self::resettable($user)?->content()->reset_price;

        return $listed === null ? null : Quote::withoutCoupon($user->discount, $listed)->price;
    }

    public static function isEndedBy(User $user, Order $next): bool
    {
        if ($next->product_type !== 'tabp' || $next->activate_mode !== 'now' || $user->class <= 0 || self::daysLeft($user) === 0) {
            return false;
        }

        if ($user->class !== $next->content()->class) {
            return true;
        }

        $current = Config::obtain('plan_change') === 'stack' ? null : self::current($user);

        return $current !== null && $current->product_id !== $next->product_id;
    }

    public static function addsDaysOnly(): bool
    {
        return Config::obtain('purchase_resets_traffic') === self::DAYS_ONLY;
    }

    public static function onlyExtends(User $user, Order $next): bool
    {
        return self::addsDaysOnly() && $next->product_type === 'tabp' && $next->activate_mode === 'now'
            && $user->class > 0 && $user->class === $next->content()->class && self::daysLeft($user) > 0 && ! self::isEndedBy($user, $next)
            // A class that no order gave has no traffic of a plan to go on with.
            && self::current($user) !== null;
    }

    /** @return numeric-string|null */
    public static function returnedFor(User $user, Order $next): ?string
    {
        return Config::obtain('plan_change') === 'credit' && self::isEndedBy($user, $next) ? self::of($user) : null;
    }

    /**
     * @param numeric-string $price
     * @param numeric-string|null $returned
     *
     * @return numeric-string|null
     */
    public static function lacking(User $user, string $price, ?string $returned): ?string
    {
        $lacking = bcsub($price, bcadd(sprintf('%.2F', $user->money), $returned ?? '0', 2), 2);

        return match (true) {
            bccomp($lacking, '0', 2) <= 0 => null,
            $returned === null => $lacking,
            default => sprintf('%.2F', ceil((float) $lacking)),
        };
    }

    public static function daysLeft(User $user): int
    {
        return max(0, (int) ceil((strtotime($user->class_expire) - time()) / self::DAY));
    }

    /** @return numeric-string */
    public static function of(User $user): string
    {
        $current = self::current($user);
        $days = self::daysLeft($user);

        if ($current === null || $days === 0) {
            return '0.00';
        }

        $days = self::unusedDays($user, $current, $days);

        return self::floor($current->content()->reset_days === 0
            ? self::share($current, $days)
            : self::lastDays($user, $current, $days));
    }

    /** @return numeric-string|null */
    public static function ofOrder(User $user, Order $order, int $days = 0, bool $days_only = false): ?string
    {
        $content = $order->content();

        if ($order->product_type === 'bandwidth') {
            $whole = Tools::gbToB($content->bandwidth);

            return $whole > 0 ? self::floor(self::part($order->price, self::unusedTraffic($user, $order), $whole)) : null;
        }

        if ($content->class_time <= 0 || ($order->product_type === 'tabp' && $content->bandwidth <= 0)) {
            return null;
        }

        return self::floor(self::share($order, $order->product_type !== 'tabp' || $days_only || $days === 0
            ? $days
            : self::unusedDays($user, $order, $days)));
    }

    public static function unusedTraffic(User $user, Order $pack): int
    {
        if ($pack->update_time < self::trafficStart($user)) {
            return 0;
        }

        $plan = $user->class > 0 && Config::obtain('purchase_resets_traffic') !== 0 ? self::current($user)?->content()->bandwidth : null;
        $without_packs = $plan ?? ($user->class <= 0 && $user->auto_reset_day > 0 ? (float) $user->auto_reset_bandwidth : 0);

        return (int) max(0, min(
            Tools::gbToB($pack->content()->bandwidth),
            $user->transfer_enable - $user->u - $user->d,
            $user->transfer_enable - Tools::gbToB($without_packs)
        ));
    }

    // Before 26.5.0 nobody wrote that down, then the orders have to tell.
    private static function trafficStart(User $user): int
    {
        if ($user->traffic_started_at > 0) {
            return $user->traffic_started_at;
        }

        $current = self::current($user);
        $reset_days = $current?->content()->reset_days ?? 0;
        $period = $current !== null && $reset_days > 0 && $current->next_reset_at > 0
            ? $current->next_reset_at - $reset_days * self::DAY
            : 0;

        if (Config::obtain('purchase_resets_traffic') !== 1) {
            return $period;
        }

        $orders = Order::query()->where('user_id', $user->id)->where('product_type', 'tabp');
        $orders->whereIn('status', ['activated', 'expired', 'refunded']);

        return max([$period, ...$orders->get()->map(Stack::earliestStart(...))->values()->all()]);
    }

    // An earlier order counts for no more than the current one, or a cheap one would bring back what a dear one has used.
    /** @return numeric-string */
    private static function lastDays(User $user, Order $current, float $days): string
    {
        $value = '0';

        foreach (self::plans($user)->where('id', '<=', $current->id) as $order) {
            if ($days <= 0 || $order->product_id !== $current->product_id) {
                break;
            }

            $of_order = min($days, $order->content()->class_time);
            $shares = [self::share($order, $of_order), self::share($current, $of_order)];
            $value = bcadd($value, bccomp($shares[0], $shares[1], 8) < 0 ? $shares[0] : $shares[1], 8);
            $days -= $of_order;

            // It ended what came before it, which was settled then.
            if ($order->plan_credit !== null) {
                break;
            }
        }

        return $value;
    }

    /** @return Collection<int, Order> */
    private static function plans(User $user): Collection
    {
        $orders = Order::query()->where('user_id', $user->id)->where('product_type', 'tabp')->latest('id');
        $orders->whereIn('status', ['activated', 'expired']);

        return $orders->get();
    }

    // Nothing of a period with a bought reset is paid back, or a cheap reset would bring back what the used traffic has cost.
    private static function wasReset(User $user, Order $current, Content $content): bool
    {
        return Order::query()->where('user_id', $user->id)
            ->where('product_type', 'reset')
            ->where('status', 'activated')
            ->where('update_time', '>=', $content->reset_days === 0
                ? $current->update_time
                : $current->next_reset_at - $content->reset_days * self::DAY)
            ->exists();
    }

    private static function unusedDays(User $user, Order $current, int $days): float
    {
        $content = $current->content();
        $unused = self::wasReset($user, $current, $content) ? 0 : self::unusedPart($user, $content);

        if ($content->reset_days === 0) {
            return min($days, $content->class_time * $unused);
        }

        $until_reset = min($days, max(0, ceil(($current->next_reset_at - time()) / self::DAY)));

        return $days - max(0, $until_reset - $content->reset_days * $unused);
    }

    private static function unusedPart(User $user, Content $content): float
    {
        $whole = Tools::gbToB($content->bandwidth);
        $used = $user->u + $user->d;
        $left = Config::obtain('purchase_resets_traffic') === 0 ? $user->transfer_enable - $used : $whole - $used;

        return $whole > 0 ? min(1, max(0, $left / $whole)) : 0;
    }

    /** @return numeric-string */
    private static function share(Order $order, float $days): string
    {
        $all = $order->content()->class_time;

        return $all > 0 ? self::part($order->price, min($days, $all), $all) : '0';
    }

    /**
     * @param numeric-string $price
     *
     * @return numeric-string
     */
    private static function part(string $price, int|float $of, int $all): string
    {
        return bcdiv(bcmul($price, sprintf('%.8F', $of), 10), (string) $all, 8);
    }

    /**
     * @param numeric-string $value
     *
     * @return numeric-string
     */
    private static function floor(string $value): string
    {
        // Thirds do not add up to a whole.
        return bcadd(bcround($value, 6), '0', 2);
    }
}

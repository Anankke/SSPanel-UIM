<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Order;
use App\Models\User;
use function array_reverse;
use function count;
use function max;
use function min;
use function time;

/**
 * The orders whose days a user is on, one after the other without a gap.
 */
final readonly class Stack
{
    /**
     * @param list<array{Order, int}> $orders oldest first, with the time at which the days of each are over
     */
    private function __construct(private array $orders)
    {
    }

    public static function of(User $user): self
    {
        $query = Order::query();
        $query->whereIn('product_type', ['tabp', 'time'])->whereIn('status', ['activated', 'expired', 'refunded']);
        // Of what starts in the same second, first what is over since, then what ended it, then what could start only after that.
        $place = static fn (Order $order): array => [
            self::earliestStart($order),
            match (true) {
                $order->content()->class !== $user->class => 0,
                $order->plan_credit !== null => 1,
                default => 2,
            },
            $order->id,
        ];
        $orders = $query->where('user_id', $user->id)->get()->sortBy([
            static fn (Order $one, Order $other): int => $place($one) <=> $place($other),
        ]);
        $stack = [];
        $end = 0;

        foreach ($orders as $order) {
            $content = $order->content();

            // It ended what came before it, also when it is refunded itself.
            if ($content->class !== $user->class || $order->plan_credit !== null) {
                $stack = [];
                $end = 0;
            }

            if ($content->class !== $user->class || $order->status === 'refunded') {
                continue;
            }

            if (self::startOf($order) > $end) {
                $stack = [];
            }

            $end = max($end, self::startOf($order)) + $content->class_time * 86400;
            $stack[] = [$order, $end];
        }

        return new self($stack);
    }

    /**
     * The one whose days come last, null when those of all are over.
     */
    public function last(): ?Order
    {
        $last = $this->orders[count($this->orders) - 1] ?? null;

        return $last !== null && $last[1] > time() ? $last[0] : null;
    }

    public function has(Order $order): bool
    {
        foreach ($this->orders as [$other, $end]) {
            if ($other->id === $order->id) {
                return $end > time();
            }
        }

        return false;
    }

    /**
     * @return list<Order> newest first
     */
    public function below(Order $order): array
    {
        $below = [];

        foreach ($this->orders as [$other]) {
            if ($other->id === $order->id) {
                break;
            }

            $below[] = $other;
        }

        return array_reverse($below);
    }

    /**
     * Up to 26.4.0 update_time was written once more when an order ended, so for one that did it may be too late.
     */
    public static function earliestStart(Order $order): int
    {
        return $order->status === 'activated' ? self::startOf($order) : min($order->create_time, $order->update_time);
    }

    /**
     * An order from another panel has its days counted back from their end, which may put its start ahead. One that is
     * over although its days would go on has its end in update_time.
     */
    public static function startOf(Order $order): int
    {
        $length = $order->content()->time * 86400;

        // One from another panel comes in as expired soon after it was bought when another lies behind it.
        if ($order->status === 'expired' && PlanTime::endOf($order) > time() + PlanTime::RENEW_AHEAD
            && $order->update_time - $order->create_time >= $length) {
            return $order->update_time - $length;
        }

        return $order->update_time > time() ? min($order->create_time, $order->update_time) : $order->update_time;
    }
}

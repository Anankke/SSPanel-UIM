<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Config;
use App\Models\Order;
use App\Models\User;
use App\Services\DB;
use App\Services\Entitlement;
use function max;
use function round;
use function strtotime;
use function time;

final readonly class DayTrade
{
    private const float DAYS_KEPT = 0.83;
    private const int LEAST_DAYS_USED = 2;
    private const float TRAFFIC_GIVEN = 0.7;

    private function __construct(public int $days, public float $gb)
    {
    }

    /** @throws Refused */
    public static function offer(User $user): ?self
    {
        $order = Config::obtain('enable_day_trade') ? PlanTime::periodOf($user) : null;

        return $order === null ? null : self::within($order, $user);
    }

    /** @throws Refused */
    public static function accept(int $user_id, int $days): void
    {
        DB::connection()->transaction(static function () use ($user_id, $days): void {
            $user = User::findLocked($user_id);
            $trade = $user === null ? null : self::offer($user);

            if ($user === null || $trade === null) {
                throw new Refused('你没有按周期重置流量的套餐');
            }

            if ($trade->days !== $days) {
                throw new Refused('可换的流量已经变了，请刷新页面再试');
            }

            Entitlement::tradeDays($user, $trade);
        }, 3);
    }

    private static function within(Order $order, User $user): self
    {
        $content = $order->content();
        $period = $content->reset_days;
        $left = (int) round(($order->next_reset_at - time()) / 86400);
        $used = max(self::LEAST_DAYS_USED, $period - $left);
        $days = $period - (int) round($used * self::DAYS_KEPT);
        $gb = round($left / $period * $content->bandwidth * self::TRAFFIC_GIVEN, 2);

        if (strtotime($user->class_expire) - time() < $days * 86400) {
            throw new Refused('等级剩余的天数不够');
        }

        if ($days < 0 || $gb < 1) {
            throw new Refused('流量马上就要重置了，请等重置以后再换');
        }

        return new self($days, $gb);
    }
}

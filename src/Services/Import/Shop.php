<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Product;
use App\Models\UserCoupon;
use App\Services\Purchase\Content;
use App\Services\Purchase\Period;
use App\Services\Purchase\Refused;
use function array_key_first;
use function array_map;
use function array_slice;
use function implode;
use function json_encode;
use function max;
use const JSON_THROW_ON_ERROR;

/**
 * Plans become products of the same number. What a plan costs without end is a product of its own when it is also sold
 * by period.
 */
final class Shop
{
    public const LASTING_DAYS = 3650;
    private const NO_LIMIT = -1;

    /**
     * @var array<int, Product> plan id => the product sold by period, or the only one
     */
    private array $products = [];

    /**
     * @var array<int, Product> plan id => the product without end
     */
    private array $lasting = [];

    /**
     * @var array<int, bool> by plan id
     */
    private array $renewable = [];

    private int $place = 0;

    /**
     * @param list<OldPlan> $plans in the order the old site lists them
     *
     * @throws ImportRefused
     */
    public function __construct(array $plans, private readonly Access $access)
    {
        $next_id = max([0, ...array_map(static fn (OldPlan $plan): int => $plan->id, $plans)]) + 1;

        foreach ($plans as $plan) {
            $this->renewable[$plan->id] = $plan->is_renewable;

            // A plan that is not sold at all is one that the administrator gives.
            if ($plan->periods !== [] || $plan->lasting_price === null) {
                $this->products[$plan->id] = $this->sell($plan, $plan->id, $plan->name, $plan->periods, $plan->reset_days);
            }

            if ($plan->lasting_price !== null) {
                $is_second = isset($this->products[$plan->id]);
                $this->lasting[$plan->id] = $this->sell(
                    $plan,
                    $is_second ? $next_id : $plan->id,
                    $plan->name . ($is_second ? '（一次性）' : ''),
                    [new Period(self::LASTING_DAYS, $plan->lasting_price)],
                    0
                );
                $next_id += (int) $is_second;
            }
        }
    }

    public function isRenewable(int $plan_id): bool
    {
        return $this->renewable[$plan_id] ?? false;
    }

    /**
     * Null for a plan that the old site no longer has.
     *
     * @param int|null $days LASTING for the plan without end, else it does not matter
     */
    public function product(int $plan_id, ?int $days): ?Product
    {
        return $days === OldOrder::LASTING
            ? $this->lasting[$plan_id] ?? $this->products[$plan_id] ?? null
            : $this->products[$plan_id] ?? $this->lasting[$plan_id] ?? null;
    }

    /**
     * @param list<OldCoupon> $coupons
     *
     * @return array<int, string> id of the coupon => its code here
     */
    public function addCoupons(array $coupons): array
    {
        $codes = [];

        foreach ($coupons as $coupon) {
            $code = UserCoupon::canonical($coupon->code);
            $codes[$coupon->id] = $code;

            if (UserCoupon::query()->where('code', $code)->exists()) {
                continue;
            }

            UserCoupon::query()->create([
                'code' => $code,
                'content' => json_encode([
                    'type' => $coupon->is_percentage ? 'percentage' : 'fixed',
                    'value' => $coupon->value,
                ], JSON_THROW_ON_ERROR),
                'limit' => json_encode([
                    'product_id' => implode(',', $this->productIds($coupon->plan_ids)),
                    'use_time' => (string) ($coupon->uses_per_user ?? self::NO_LIMIT),
                    'total_use_time' => (string) ($coupon->uses_left ?? self::NO_LIMIT),
                    'new_user' => 0,
                    'disabled' => (int) (! $coupon->is_enabled || $coupon->unfit !== '' || $coupon->uses_left === 0),
                ], JSON_THROW_ON_ERROR),
                'use_count' => 0,
                'create_time' => $coupon->created_at,
                'expire_time' => $coupon->expires_at,
            ]);
        }

        return $codes;
    }

    /**
     * @param list<int> $plan_ids
     *
     * @return list<int>
     */
    private function productIds(array $plan_ids): array
    {
        $ids = [];

        foreach ($plan_ids as $plan_id) {
            foreach ([$this->products[$plan_id] ?? null, $this->lasting[$plan_id] ?? null] as $product) {
                if ($product !== null) {
                    $ids[] = $product->id;
                }
            }
        }

        // Only for plans that are gone: for no product, not for all.
        return $plan_ids !== [] && $ids === [] ? [0] : $ids;
    }

    /**
     * @param list<Period> $periods
     *
     * @throws ImportRefused
     */
    private function sell(OldPlan $plan, int $id, string $name, array $periods, int $reset_days): Product
    {
        $access = $this->access->ofGroup($plan->group_id);
        $first = array_key_first($periods) === null ? new Period(30, '0.00') : $periods[0];

        try {
            $content = Content::of('tabp', [
                'time' => $first->days,
                'class' => $access['class'],
                'class_time' => $first->days,
                'bandwidth' => $plan->traffic_gb,
                'node_group' => $access['group'] === 0 ? null : $access['group'],
                'speed_limit' => $plan->speed_limit,
                'ip_limit' => $plan->device_limit,
                'reset_days' => $reset_days,
                'reset_price' => $plan->reset_price,
                'periods' => implode("\n", array_map(
                    static fn (Period $period): string => $period->days . ' ' . $period->price,
                    array_slice($periods, 1)
                )),
                'auto_renew' => (int) $plan->is_renewable,
                'description' => $plan->description,
            ])->toJson('tabp');
        } catch (Refused) {
            throw new ImportRefused('套餐「' . $plan->name . '」（' . $plan->id . '）没有流量，新站卖不了，请先在旧站改好');
        }

        $this->place += 1;

        return Product::query()->create([
            'id' => $id,
            'type' => 'tabp',
            'name' => $name,
            'price' => $first->price,
            'content' => $content,
            'limit' => json_encode(
                ['class_required' => '', 'node_group_required' => '', 'new_user_required' => 0],
                JSON_THROW_ON_ERROR
            ),
            'status' => (int) ($plan->is_sold && $periods !== []),
            'create_time' => $plan->created_at,
            'update_time' => $plan->created_at,
            'sale_count' => 0,
            'stock' => $plan->stock,
            'display_order' => $this->place,
        ]);
    }
}

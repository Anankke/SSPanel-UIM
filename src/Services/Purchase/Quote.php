<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use function bccomp;
use function bcdiv;
use function bcmul;
use function bcround;
use function bcsub;
use function explode;
use function in_array;
use function json_decode;
use function min;
use function sprintf;
use function time;

/**
 * What a user pays. His own discount and that of a coupon both go by the listed price.
 */
final readonly class Quote
{
    /**
     * @param numeric-string $price
     * @param numeric-string $discount what the coupon takes off
     * @param numeric-string $own_discount what the discount of the user takes off
     */
    private function __construct(
        public string $price,
        public string $discount,
        public string $own_discount,
        public ?UserCoupon $coupon
    ) {
    }

    /**
     * @param int|null $percent the discount of the user
     * @param numeric-string $listed
     */
    public static function withoutCoupon(?int $percent, string $listed): self
    {
        return self::reduced($percent, $listed, '0', null);
    }

    /**
     * @throws Refused
     */
    public static function of(User $user, Product $product, Period $period, string $code): self
    {
        if ($code === '') {
            return self::withoutCoupon($user->discount, $period->price);
        }

        $coupons = UserCoupon::query()->where('code', $code);
        $coupons->lockForUpdate();
        $coupon = $coupons->first();

        if ($coupon === null) {
            throw new Refused('优惠码不存在或已过期');
        }

        self::checkCoupon($user, $product, $period, $coupon);
        $content = json_decode($coupon->content);
        $discount = sprintf('%.8F', $content->value);

        if ($content->type === 'percentage') {
            $discount = bcdiv(bcmul($period->price, $discount, 8), '100', 8);
        }

        return self::reduced($user->discount, $period->price, $discount, $coupon);
    }

    /**
     * @param Period|null $period null when nobody has chosen one yet
     *
     * @throws Refused
     */
    public static function checkCoupon(User $user, Product $product, ?Period $period, UserCoupon $coupon): void
    {
        if ($coupon->expire_time !== 0 && $coupon->expire_time < time()) {
            throw new Refused('优惠码不存在或已过期');
        }

        if ($coupon->startsAt() > time()) {
            throw new Refused('优惠码还没到开始时间');
        }

        $limit = json_decode($coupon->limit);

        if ($limit->disabled) {
            throw new Refused('优惠码已被禁用');
        }

        if ($limit->product_id !== '' && ! in_array((string) $product->id, explode(',', $limit->product_id))) {
            throw new Refused('优惠码不适用于此商品');
        }

        if ($period !== null && $coupon->periods() !== [] && ! in_array($period->days, $coupon->periods(), true)) {
            throw new Refused('优惠码不适用于这个周期');
        }

        $used = $limit->use_time > 0
            ? Order::query()->where('user_id', $user->id)
                ->where('coupon', $coupon->code)
                ->where('status', '!=', 'cancelled')
                ->count()
            : 0;
        $total_use_time = $limit->total_use_time ?? -1;

        if (($limit->use_time > 0 && $used >= $limit->use_time)
            || ($total_use_time > 0 && $coupon->use_count >= $total_use_time)) {
            throw new Refused('优惠码使用次数已达上限');
        }

        if (! $coupon->allowsUser($user)) {
            throw new Refused('此优惠码仅限新用户使用');
        }
    }

    /**
     * @param numeric-string $listed
     * @param numeric-string $by_coupon
     */
    private static function reduced(?int $percent, string $listed, string $by_coupon, ?UserCoupon $coupon): self
    {
        $own = bcround(bcdiv(bcmul($listed, (string) min(100, $percent ?? 0), 4), '100', 8), 2);
        $rest = bcsub($listed, $own, 2);
        $price = bcround(bcsub($rest, $by_coupon, 8), 2);

        if (bccomp($price, '0', 2) < 0) {
            $price = '0.00';
        }

        return new self($price, bcsub($rest, $price, 2), $own, $coupon);
    }
}

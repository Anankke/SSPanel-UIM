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
use function sprintf;
use function time;

final readonly class Quote
{
    /**
     * @param numeric-string $price
     * @param numeric-string $discount
     */
    private function __construct(
        public string $price,
        public string $discount,
        public ?UserCoupon $coupon
    ) {
    }

    /**
     * @throws Refused
     */
    public static function of(User $user, Product $product, Period $period, string $code): self
    {
        $price = $period->price;

        if ($code === '') {
            return new self($price, '0.00', null);
        }

        $coupons = UserCoupon::query()->where('code', $code);
        $coupons->lockForUpdate();
        $coupon = $coupons->first();

        if ($coupon === null) {
            throw new Refused('优惠码不存在或已过期');
        }

        self::checkCoupon($user, $product, $coupon);
        $content = json_decode($coupon->content);
        $discount = sprintf('%.8F', $content->value);

        if ($content->type === 'percentage') {
            $discount = bcdiv(bcmul($price, $discount, 8), '100', 8);
        }

        $discounted = bcround(bcsub($price, $discount, 8), 2);

        if (bccomp($discounted, '0', 2) < 0) {
            $discounted = '0.00';
        }

        return new self($discounted, bcsub($price, $discounted, 2), $coupon);
    }

    private static function checkCoupon(User $user, Product $product, UserCoupon $coupon): void
    {
        if ($coupon->expire_time !== 0 && $coupon->expire_time < time()) {
            throw new Refused('优惠码不存在或已过期');
        }

        $limit = json_decode($coupon->limit);

        if ($limit->disabled) {
            throw new Refused('优惠码已被禁用');
        }

        if ($limit->product_id !== '' && ! in_array((string) $product->id, explode(',', $limit->product_id))) {
            throw new Refused('优惠码不适用于此商品');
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
}

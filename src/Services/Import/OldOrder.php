<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldOrder
{
    public const LASTING = 0;

    /**
     * @param numeric-string $price
     * @param numeric-string $by_gateway
     * @param numeric-string $by_old_plan
     */
    public function __construct(
        public int $id,
        // plan, reset or topup
        public string $kind,
        public int $user_id,
        public int $plan_id,
        public int $days,
        public string $trade_no,
        public string $price,
        public string $by_gateway,
        public string $gateway,
        public ?int $coupon_id,
        public int $created_at,
        public int $paid_at,
        public string $by_old_plan = '0.00',
        public ?OldOpening $opening = null,
    ) {
    }
}

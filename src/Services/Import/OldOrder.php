<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * A paid order.
 */
final readonly class OldOrder
{
    public const LASTING = 0;

    /**
     * @param string $kind plan, reset or topup
     * @param int $days of the plan, LASTING for one without end
     * @param numeric-string $price all that it cost
     * @param numeric-string $by_gateway the part of it that came through a gateway
     * @param numeric-string $by_old_plan the part of it that was left of the plan before
     * @param OldOpening|null $opening null when the user has got what he paid for
     */
    public function __construct(
        public int $id,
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

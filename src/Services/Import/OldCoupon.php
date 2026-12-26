<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldCoupon
{
    /**
     * @param numeric-string $value percent or yuan
     * @param list<int> $plan_ids empty for all
     * @param int|null $uses_left null for no limit
     * @param int|null $uses_per_user null for no limit
     * @param string $unfit what the new site cannot hold it to, '' when it can: such a coupon is brought switched off
     */
    public function __construct(
        public int $id,
        public string $code,
        public bool $is_percentage,
        public string $value,
        public array $plan_ids,
        public ?int $uses_left,
        public ?int $uses_per_user,
        public bool $is_enabled,
        public string $unfit,
        public int $created_at,
        public int $expires_at,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldCoupon
{
    /**
     * @param numeric-string $value
     * @param list<int> $plan_ids empty for all
     * @param list<int> $periods empty for all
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
        public int $starts_at = 0,
        public array $periods = [],
    ) {
    }
}

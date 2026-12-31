<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Purchase\Period;

final readonly class OldPlan
{
    /**
     * @param list<Period> $periods shortest first
     * @param numeric-string|null $lasting_price
     * @param numeric-string|null $reset_price
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public int $group_id,
        public int $traffic_gb,
        public int $speed_limit,
        public int $device_limit,
        // 0 for never.
        public int $reset_days,
        public array $periods,
        public ?string $lasting_price,
        public bool $is_sold,
        public bool $is_renewable,
        // -1 for no limit.
        public int $stock,
        public int $created_at,
        public ?string $reset_price = null,
    ) {
    }
}

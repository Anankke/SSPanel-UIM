<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Purchase\Period;

final readonly class OldPlan
{
    /**
     * @param list<Period> $periods shortest first
     * @param numeric-string|null $lasting_price of the plan without end, null when it is not sold so
     * @param int $reset_days 0 when the traffic does not start over
     * @param int $stock -1 for no limit
     * @param numeric-string|null $reset_price to have the traffic start over at once, null when that is not sold
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public int $group_id,
        public int $traffic_gb,
        public int $speed_limit,
        public int $device_limit,
        public int $reset_days,
        public array $periods,
        public ?string $lasting_price,
        public bool $is_sold,
        public bool $is_renewable,
        public int $stock,
        public int $created_at,
        public ?string $reset_price = null,
    ) {
    }
}

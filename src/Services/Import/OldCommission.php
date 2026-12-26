<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldCommission
{
    /**
     * @param numeric-string $total
     * @param numeric-string $reward
     */
    public function __construct(
        public int $user_id,
        public int $inviter_id,
        public string $trade_no,
        public string $total,
        public string $reward,
        public int $at,
    ) {
    }
}

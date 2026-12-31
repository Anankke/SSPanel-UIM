<?php

declare(strict_types=1);

namespace App\Services\Node;

// 单位字节，未乘倍率；$user_id 为 0 的不扣用户额度
final readonly class TrafficDelta
{
    public function __construct(
        public int $user_id,
        public int|float $up,
        public int|float $down,
    ) {
    }
}

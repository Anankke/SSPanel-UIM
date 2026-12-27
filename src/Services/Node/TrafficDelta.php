<?php

declare(strict_types=1);

namespace App\Services\Node;

/**
 * 节点上报的一条流量，单位字节，未乘倍率；$user_id 为 0 的只计入节点
 */
final readonly class TrafficDelta
{
    public function __construct(
        public int $user_id,
        public int|float $up,
        public int|float $down,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldNode
{
    /**
     * @param array<string, mixed> $custom_config
     * @param list<int> $group_ids
     * @param list<string> $also_asked_as protocol:number, or :number
     * @param array{deployment: string, verifier: string}|null $own_key
     * @param list<array{start: string, end: string, rate: float}> $rate_ranges
     */
    public function __construct(
        public string $protocol,
        public int $id,
        public ?int $parent_id,
        public string $name,
        public string $server,
        public int $sort,
        public array $custom_config,
        public string $rate,
        public array $group_ids,
        public bool $is_shown,
        public int $order,
        public string $port = '',
        public array $also_asked_as = [],
        // In bytes, 0 for none.
        public int $traffic_limit = 0,
        public int $traffic_used = 0,
        public ?array $own_key = null,
        public array $rate_ranges = [],
        public bool $is_off = false,
    ) {
    }

    public function key(): string
    {
        return $this->protocol . ':' . $this->id;
    }
}

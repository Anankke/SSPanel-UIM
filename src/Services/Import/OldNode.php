<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * An entry that users connect to.
 */
final readonly class OldNode
{
    /**
     * @param string $protocol the name the back ends of the old site use, with $id it tells the node
     * @param int|null $parent_id the node of the same protocol that this one leads to
     * @param int $sort the type of node here
     * @param array<string, mixed> $custom_config
     * @param list<int> $group_ids whose users may use it
     * @param string $port what clients are told, a range when each gets another one of it
     * @param list<string> $also_asked_as protocol:number like key(), without the protocol where the back end need not say it
     * @param int $traffic_limit in bytes, 0 for none: once it is used up, users are not given the node
     * @param array{deployment: string, verifier: string}|null $own_key as in node_credential, when its back end does not show the key of the site
     * @param bool $is_off nobody could use it, whether it was shown or not
     * @param list<array{start: string, end: string, rate: float}> $rate_ranges as in RateRanges, for the parts of a day with another rate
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

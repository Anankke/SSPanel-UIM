<?php

declare(strict_types=1);

namespace App\Services\Node;

final class PushedNode
{
    public function __construct(
        public UserTable $table,
        public string $settings,
        public readonly int $since,
        public bool $repeated = false
    ) {
    }
}

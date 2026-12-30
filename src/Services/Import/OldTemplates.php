<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldTemplates
{
    /**
     * @param array<string, mixed>|null $sing_box
     * @param list<string> $others
     */
    public function __construct(
        public ?string $clash = null,
        public ?string $surge = null,
        public ?string $surfboard = null,
        public ?string $stash = null,
        public ?array $sing_box = null,
        public array $others = [],
    ) {
    }
}

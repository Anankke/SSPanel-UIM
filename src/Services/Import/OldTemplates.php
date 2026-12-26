<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * The subscription templates that the administrator of the old site wrote, null for each that is as it was shipped.
 */
final readonly class OldTemplates
{
    /**
     * @param string|null $clash as YAML
     * @param list<string> $others the clients with a template that has no equal here
     */
    public function __construct(
        public ?string $clash = null,
        public ?string $surge = null,
        public ?string $surfboard = null,
        public array $others = [],
    ) {
    }
}

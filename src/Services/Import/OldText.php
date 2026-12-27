<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * A notice or an article of the knowledge base.
 */
final readonly class OldText
{
    public function __construct(
        public int $id,
        public string $title,
        public string $html,
        public int $sort,
        public bool $is_shown,
        public int $at,
    ) {
    }
}

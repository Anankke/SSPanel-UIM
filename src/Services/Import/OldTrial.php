<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldTrial
{
    public function __construct(public int $plan_id, public float $hours)
    {
    }
}

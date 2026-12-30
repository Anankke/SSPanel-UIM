<?php

declare(strict_types=1);

namespace App\Services\Import;

final readonly class OldOpening
{
    /**
     * @param numeric-string|null $plan_credit
     * @param numeric-string $bonus
     */
    public function __construct(public ?string $plan_credit = null, public string $bonus = '0.00')
    {
    }
}

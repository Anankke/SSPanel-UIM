<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * What the old site still had to do for an order that is paid.
 */
final readonly class OldOpening
{
    /**
     * @param numeric-string|null $plan_credit what comes back to the balance of the plan that the order ends, which was settled
     *     when it was placed. Null when it goes on with that plan
     * @param numeric-string $bonus what a topup gives beyond its price
     */
    public function __construct(public ?string $plan_credit = null, public string $bonus = '0.00')
    {
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * A gift card that adds to the balance of one user.
 */
final readonly class OldGiftCard
{
    public function __construct(public string $code, public int $balance, public int $created_at)
    {
    }
}

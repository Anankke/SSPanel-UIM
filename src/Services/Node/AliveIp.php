<?php

declare(strict_types=1);

namespace App\Services\Node;

final readonly class AliveIp
{
    public function __construct(public int $user_id, public string $ip)
    {
    }
}

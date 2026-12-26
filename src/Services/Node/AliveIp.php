<?php

declare(strict_types=1);

namespace App\Services\Node;

/**
 * 用户的一个在线来源 IP
 */
final readonly class AliveIp
{
    public function __construct(public int $user_id, public string $ip)
    {
    }
}

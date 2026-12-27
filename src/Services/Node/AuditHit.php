<?php

declare(strict_types=1);

namespace App\Services\Node;

/**
 * 用户触发一次审计规则
 */
final readonly class AuditHit
{
    public function __construct(public int $user_id, public int $rule_id)
    {
    }
}

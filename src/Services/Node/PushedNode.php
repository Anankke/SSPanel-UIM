<?php

declare(strict_types=1);

namespace App\Services\Node;

/**
 * 一条连接上的一个节点已经知道的
 */
final class PushedNode
{
    /**
     * @param string $settings 节点配置和审计规则
     * @param bool $repeated 整份用户表是不是已经发过第二次
     */
    public function __construct(
        public UserTable $table,
        public string $settings,
        public readonly int $since,
        public bool $repeated = false
    ) {
    }
}

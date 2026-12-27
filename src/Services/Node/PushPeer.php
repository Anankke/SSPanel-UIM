<?php

declare(strict_types=1);

namespace App\Services\Node;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use function time;

/**
 * 连着推送进程的一个节点，或者一台管着几个节点的机器
 */
final class PushPeer
{
    /** @var list<int> */
    public array $node_ids = [];

    /** @var array<int, PushedNode> 键是节点号 */
    public array $told = [];

    /** @var list<array{id: int, type: string, name: string}>|null 机器知道自己有哪些节点，不是机器的为 null */
    public ?array $nodes = null;

    public int $heard_at;
    public int $beaten_at = 0;

    /**
     * @param Closure(string): bool $send 返回 false 是没发出去，丢了
     * @param Closure(?string): void $close 参数是关之前再说的一句
     */
    public function __construct(
        public readonly ServerRequestInterface $request,
        public readonly Closure $send,
        public readonly Closure $close
    ) {
        $this->heard_at = time();
    }
}

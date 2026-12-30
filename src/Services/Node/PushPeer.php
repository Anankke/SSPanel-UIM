<?php

declare(strict_types=1);

namespace App\Services\Node;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use function time;

final class PushPeer
{
    /** @var list<int> */
    public array $node_ids = [];

    /** @var array<int, PushedNode> */
    public array $told = [];

    /** @var list<array{id: int, type: string, name: string}>|null */
    public ?array $nodes = null;

    public int $heard_at;
    public int $beaten_at = 0;

    /**
     * @param Closure(string): bool $send
     * @param Closure(?string): void $close
     */
    public function __construct(
        public readonly ServerRequestInterface $request,
        public readonly Closure $send,
        public readonly Closure $close
    ) {
        $this->heard_at = time();
    }
}

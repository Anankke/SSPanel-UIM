<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Node;
use App\Models\User;
use App\Services\Node\NodeSpec;
use App\Services\Subscribe;
use Illuminate\Support\Collection;
use function array_unique;
use function array_values;
use function preg_grep;
use function preg_match;

abstract class Base
{
    /**
     * @param Collection<int, Node>|null $nodes of the user, where they were read already
     */
    final public function __construct(private ?Collection $nodes = null)
    {
    }

    abstract public function getContent($user): string;

    /**
     * @return Collection<int, Node>
     */
    protected function nodes(User $user): Collection
    {
        return $this->nodes ??= Subscribe::getUserNodes($user);
    }

    /** Isolate invalid VLESS nodes without logging credentials or private keys. */
    protected function vlessClient(object $node, mixed $config): ?array
    {
        if (! is_array($config)) {
            return null;
        }

        try {
            return Vless::client($config, (string) $node->server);
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            error_log('Skipped invalid VLESS subscription node id=' . (int) $node->id);

            return null;
        }
    }

    /**
     * 只会 Shadowsocks 的客户端怎么连这个节点，它们连不了的为 null。不给 Shadowsocks 2022，老客户端不认
     *
     * @return array{port: mixed, method: string, password: string}|null
     */
    protected function shadowsocks(Node $node, User $user): ?array
    {
        $spec = NodeSpec::of($node);

        return match (true) {
            (int) $node->sort === 0 => ['port' => $user->port, 'method' => $user->method, 'password' => $user->passwd],
            (int) $node->sort === 1 && $spec->isAead() => [
                'port' => $spec->clientPort(),
                'method' => $spec->ssMethod(),
                'password' => $user->uuid,
            ],
            default => null,
        };
    }

    /**
     * @param array<string> $members of a group, with {nodes} for all nodes or {nodes:/regex/} for those with such a name
     * @param array<string> $names
     *
     * @return list<string>|null null if it says neither
     */
    protected static function placeNodes(array $members, array $names): ?array
    {
        $placed = [];
        $is_placed = false;

        foreach ($members as $member) {
            $pattern = preg_match('/^\{nodes(?::(.+))?\}$/su', $member, $match) === 1 ? $match[1] ?? '' : null;
            $is_placed = $is_placed || $pattern !== null;
            $found = match ($pattern) {
                null => [$member],
                '' => $names,
                default => preg_grep($pattern, $names) ?: [],
            };
            $placed = [...$placed, ...$found];
        }

        return $is_placed ? array_values(array_unique($placed)) : null;
    }

    protected function anyTlsClient(Node $node, User $user): ?array
    {
        try {
            return AnyTls::client($node, $user);
        } catch (\InvalidArgumentException | \RuntimeException) {
            error_log('Skipped invalid AnyTLS subscription node id=' . (int) $node->id);

            return null;
        }
    }
}

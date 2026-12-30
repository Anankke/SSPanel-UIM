<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Node;
use App\Models\User;
use App\Services\DynamicRate;
use App\Services\Node\NodeSpec;
use App\Services\Subscribe;
use Illuminate\Support\Collection;
use function array_diff;
use function array_filter;
use function array_unique;
use function array_values;
use function preg_grep;
use function preg_match;
use const ARRAY_FILTER_USE_KEY;

abstract class Base
{
    /** @var array<int, float>|null */
    private ?array $rates = null;

    /**
     * @param Collection<int, Node>|null $nodes of the user, where they were read already
     */
    final public function __construct(private ?Collection $nodes = null, private ?Only $only = null)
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

    // The formats of sites extend this class: a method with a common name here can be one that they have.
    protected function askedByLink(): Only
    {
        return $this->only ?? Only::of(null);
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
     * @param array<string> $members
     * @param array<int, string> $names
     *
     * @return list<string>|null
     */
    protected function placeNodes(User $user, array $members, array $names): ?array
    {
        $placed = [];
        $is_placed = false;

        foreach ($members as $member) {
            $pattern = preg_match('/^\{nodes(?::(.+))?\}\s*$/su', $member, $match) === 1 ? $match[1] ?? '' : null;
            $is_placed = $is_placed || $pattern !== null;
            $rate = self::rateLimit($member);
            $found = match (true) {
                $pattern === null => [$member],
                $pattern === '' => $names,
                $rate !== null => $this->upTo($rate, $user, $names),
                default => preg_grep($pattern, $names) ?: [],
            };
            $placed = [...$placed, ...$found];
        }

        return $is_placed ? array_values(array_unique($placed)) : null;
    }

    protected static function rateLimit(string $member): ?float
    {
        return preg_match('/^\{nodes:\s*(?:(?:<=|≤)\s*(\d*\.?\d+)|[<≤]).*\}\s*$/su', $member, $match) === 1 ? (float) ($match[1] ?? -1) : null;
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

    /**
     * @param array<int, string> $names
     *
     * @return array<int, string>
     */
    private function upTo(float $limit, User $user, array $names): array
    {
        $rates = $this->rates ??= DynamicRate::highestOf($this->nodes($user));

        return array_diff($names, array_filter($names, static fn (int $index): bool => $rates[$index] > $limit, ARRAY_FILTER_USE_KEY));
    }
}

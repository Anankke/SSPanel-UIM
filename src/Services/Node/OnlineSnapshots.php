<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Node;
use App\Models\User;
use App\Services\Cache;
use Redis;
use RedisException;
use function array_column;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function is_string;
use function json_decode;
use function json_encode;
use function sort;
use const JSON_THROW_ON_ERROR;

// 不能从 online_log 取：一个人的一个地址只有一行，几台节点都报他时只记得最后一台
final class OnlineSnapshots
{
    private const KEY = 'node_online:';
    // 要长过推送进程重启、节点重连的那一阵
    private const KEPT = 600;

    /** @var array<int, list<string>> */
    private array $known = [];

    /** @param list<AliveIp> $ips */
    public function replace(Node $node, array $ips): bool
    {
        $known = $this->of([$node->id])[$node->id];
        $now = self::listed($ips);

        if ($now === $known) {
            return false;
        }

        $this->put($node, $now);
        NodeService::recordAliveIps($node, $ips, $known);

        return User::query()->whereIn('id', array_column($ips, 'user_id'))->where('node_iplimit', '>', 0)->exists();
    }

    /** @param list<AliveIp> $ips */
    public function keep(Node $node, array $ips): void
    {
        $this->put($node, self::listed($ips));
    }

    /** @param array<int, Node> $nodes */
    public function renew(array $nodes): void
    {
        foreach ($this->of(array_column($nodes, 'id')) as $node_id => $known) {
            self::redis(static function (Redis $redis) use ($node_id, $known): void {
                // 不能照手里的再写一遍：节点可能刚经 HTTP 报了新的
                if (! $redis->expire(self::KEY . $node_id, self::KEPT)) {
                    $redis->set(self::KEY . $node_id, json_encode($known, JSON_THROW_ON_ERROR), ['nx', 'ex' => self::KEPT]);
                }
            });

            if ($known !== []) {
                NodeService::recordAliveIps($nodes[$node_id], array_map(static function (string $alive): AliveIp {
                    [$user_id, $ip] = explode(' ', $alive);

                    return new AliveIp((int) $user_id, $ip);
                }, $known));
            }
        }
    }

    /** @param list<string> $now */
    private function put(Node $node, array $now): void
    {
        $this->known[$node->id] = $now;
        self::redis(static fn (Redis $redis) => $redis->setex(self::KEY . $node->id, self::KEPT, json_encode($now, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param list<AliveIp> $ips
     *
     * @return list<string>
     */
    private static function listed(array $ips): array
    {
        $listed = array_values(array_unique(array_map(
            static fn (AliveIp $alive): string => $alive->user_id . ' ' . NodeService::normalizeIp($alive->ip),
            array_filter($ips, static fn (AliveIp $alive): bool => NodeService::normalizeIp($alive->ip) !== null)
        )));
        sort($listed);

        return $listed;
    }

    /**
     * @param list<int> $node_ids
     *
     * @return array<int, list<string>>
     */
    private function of(array $node_ids): array
    {
        $kept = $node_ids === [] ? [] : self::redis(static fn (Redis $redis): array => array_values($redis->mGet(
            array_map(static fn (int $id): string => self::KEY . $id, $node_ids)
        ))) ?? [];
        $known = [];

        foreach ($node_ids as $index => $id) {
            $json = $kept[$index] ?? null;
            $known[$id] = is_string($json) ? json_decode($json, true) : $this->known[$id] ?? [];
        }

        $this->known = $known + $this->known;

        return $known;
    }

    /**
     * @template T
     *
     * @param callable(Redis): T $do
     *
     * @return T|null
     */
    private static function redis(callable $do): mixed
    {
        try {
            return $do((new Cache())->initRedis());
        } catch (RedisException) {
            return null;
        }
    }
}

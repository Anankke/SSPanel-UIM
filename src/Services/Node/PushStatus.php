<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Cache;
use RedisException;
use function is_string;
use function json_decode;
use function json_encode;
use function time;

/**
 * 推送进程留在 Redis 里的话。它自己停下的，过一会儿就没有了；还在却过了 ALIVE_FOR 秒没更新，就是意外断了
 *
 * @phpstan-type Status array{time: int, nodes: int}
 */
final class PushStatus
{
    private const KEY = 'node_push';
    private const ALIVE_FOR = 30;
    private const KEPT = 86400 * 7;
    // 停下多半是重启：这时回节点「没有推送」，Peach 要过五分钟才再问。比 ALIVE_FOR 短，不然会当成意外断了
    private const KEPT_AFTER_STOP = 20;

    /**
     * @param int $nodes 连着几个节点
     */
    public static function alive(int $nodes): void
    {
        (new Cache())->initRedis()->setex(self::KEY, self::KEPT, json_encode(['time' => time(), 'nodes' => $nodes]));
    }

    public static function stopped(): void
    {
        (new Cache())->initRedis()->expire(self::KEY, self::KEPT_AFTER_STOP);
    }

    public static function isAlive(): bool
    {
        return self::isFresh(self::last());
    }

    /**
     * @param Status|null $status
     */
    public static function isFresh(?array $status): bool
    {
        return $status !== null && time() - $status['time'] < self::ALIVE_FOR;
    }

    /**
     * @return Status|null 没装过、自己停下了，或者 Redis 连不上
     */
    public static function last(): ?array
    {
        try {
            $status = (new Cache())->initRedis()->get(self::KEY);
        } catch (RedisException) {
            return null;
        }

        return is_string($status) ? json_decode($status, true) : null;
    }
}

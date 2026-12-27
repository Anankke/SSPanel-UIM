<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Cache;
use Closure;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Timer;
use Workerman\Worker;
use function array_map;
use function array_values;
use function count;
use function implode;
use function str_contains;
use function str_starts_with;
use function strlen;
use function trim;

/**
 * 在 Workerman 里听 PushNotice 说的话。phpredis 一听就占住整个进程，所以自己说 Redis 的协议
 */
final class PushSubscription
{
    private const RETRY_AFTER = 3;

    /**
     * @param Closure(): void $heard 有变，或者刚接上，之前说的可能没听到
     */
    public function __construct(private readonly Closure $heard)
    {
        $this->connect();
    }

    private function connect(): void
    {
        $config = Cache::getRedisConfig();
        $connection = new AsyncTcpConnection(self::address($config['host'], (int) $config['port']));
        $connection->onConnect = static function (AsyncTcpConnection $connection) use ($config): void {
            if (isset($config['auth'])) {
                $connection->send(self::command('AUTH', ...array_values($config['auth'])));
            }

            $connection->send(self::command('SUBSCRIBE', PushNotice::CHANNEL));
        };
        $connection->onMessage = function (AsyncTcpConnection $connection, string $data): void {
            if (str_starts_with($data, '-')) {
                Worker::log('Redis: ' . trim($data));
                $connection->close();
            } elseif (str_contains($data, "subscribe\r\n") || str_contains($data, "message\r\n")) {
                ($this->heard)();
            }
        };
        $connection->onError = static fn (AsyncTcpConnection $connection, int $code, string $reason) => Worker::log('Redis: ' . $reason);
        $connection->onClose = fn () => Timer::delay(self::RETRY_AFTER, $this->connect(...));
        $connection->connect();
    }

    private static function address(string $host, int $port): string
    {
        return match (true) {
            str_starts_with($host, '/') => 'unix://' . $host,
            str_contains($host, '://') => $host . ':' . $port,
            default => 'tcp://' . $host . ':' . $port,
        };
    }

    private static function command(string ...$words): string
    {
        return '*' . count($words) . "\r\n" . implode('', array_map(
            static fn (string $word): string => '$' . strlen($word) . "\r\n" . $word . "\r\n",
            $words
        ));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Cache;
use RedisException;
use function register_shutdown_function;

final class PushNotice
{
    public const CHANNEL = 'node_push';

    private static bool $due = false;
    private static bool $sends_at_end = false;

    // 只标记，过后才发，所以事务里也能叫；回滚了也会发
    public static function due(): void
    {
        self::$due = true;

        if (! self::$sends_at_end) {
            self::$sends_at_end = true;
            register_shutdown_function(self::send(...));
        }
    }

    public static function send(): bool
    {
        if (! self::$due) {
            return false;
        }

        self::$due = false;

        try {
            (new Cache())->initRedis()->publish(self::CHANNEL, '');
        } catch (RedisException) {
            // 推送进程每分钟自己也比一遍
            return true;
        }

        return true;
    }
}

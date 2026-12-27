<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Cache;
use RedisException;
use function register_shutdown_function;

/**
 * 改了节点看得见的东西，告诉推送进程来比一遍。不说是什么变了，多说几次、漏说一次都不会推错，漏了的一分钟内比得出来
 */
final class PushNotice
{
    public const CHANNEL = 'node_push';

    private static bool $due = false;
    private static bool $sends_at_end = false;

    /**
     * 事务里也能叫：等请求结束、数据库提交了才说
     */
    public static function due(): void
    {
        self::$due = true;

        if (! self::$sends_at_end) {
            self::$sends_at_end = true;
            register_shutdown_function(self::send(...));
        }
    }

    /**
     * @return bool 有没有要说的
     */
    public static function send(): bool
    {
        if (! self::$due) {
            return false;
        }

        self::$due = false;

        try {
            (new Cache())->initRedis()->publish(self::CHANNEL, '');
        } catch (RedisException) {
            // 不碍事，推送进程每分钟自己比一遍
            return true;
        }

        return true;
    }
}

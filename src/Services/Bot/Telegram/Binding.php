<?php

declare(strict_types=1);

namespace App\Services\Bot\Telegram;

use App\Models\User;
use App\Services\Cache;
use App\Services\IM\ImType;
use RedisException;
use Throwable;
use function explode;
use function json_encode;
use function mb_substr;

/**
 * 用账户页给的码绑定。发来码的 Telegram 已经绑着别的账号时先问一句，问的时候码换成只有它自己能用的
 */
final class Binding
{
    private const string EXPIRED = '绑定码无效或已过期，请回到网站的账户页，再点一次绑定按钮。';

    /**
     * @return array<string, string> 要发的消息
     *
     * @throws RedisException
     */
    public static function open(string $code, string $telegram_id): array
    {
        [$user, $ttl] = self::take('telegram_bind:' . $code);

        if ($user === null) {
            return ['text' => self::EXPIRED];
        }

        $bound = User::query()->where('im_type', ImType::Telegram->value)
            ->where('im_value', $telegram_id)
            ->where('id', '!=', $user->id)
            ->first();

        if ($bound === null) {
            self::bind($user, $telegram_id, 'telegram_bind:' . $code, $ttl);

            return ['text' => '绑定成功，网站账号：' . $user->email];
        }

        (new Cache())->initRedis()->setex(self::question($code, $telegram_id), $ttl, $user->id);

        return [
            'text' => '这个 Telegram 现在绑定的是 ' . self::mask($bound->email) . '，要换到 ' . self::mask($user->email) . ' 吗？',
            'reply_markup' => (string) json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => '换绑', 'callback_data' => 'bind.yes.' . $code],
                        ['text' => '不换', 'callback_data' => 'bind.no.' . $code],
                    ],
                ],
            ]),
        ];
    }

    /**
     * @param string $data 按钮上的 bind.yes.码 或 bind.no.码
     *
     * @throws RedisException
     */
    public static function answer(string $data, string $telegram_id): string
    {
        [, $choice, $code] = explode('.', $data, 3) + ['', '', ''];
        $key = self::question($code, $telegram_id);
        [$user, $ttl] = self::take($key);

        if ($choice !== 'yes') {
            return '没有换，绑定的还是原来的账号。';
        }

        if ($user === null) {
            return self::EXPIRED;
        }

        self::bind($user, $telegram_id, $key, $ttl);

        return '已换绑到 ' . self::mask($user->email) . '，原来的账号已解绑。';
    }

    /**
     * @return array{User|null, int} 码是谁的，还有几秒过期；一个码只取得到一次
     *
     * @throws RedisException
     */
    private static function take(string $key): array
    {
        [$user_id, $ttl] = (new Cache())->initRedis()->multi()->get($key)->ttl($key)->del($key)->exec();

        return [$user_id === false ? null : User::query()->where('id', $user_id)->first(), max(1, (int) $ttl)];
    }

    private static function bind(User $user, string $telegram_id, string $key, int $ttl): void
    {
        try {
            $user->takeIM(ImType::Telegram, $telegram_id);
        } catch (Throwable $e) {
            (new Cache())->initRedis()->setex($key, $ttl, $user->id);

            throw $e;
        }
    }

    private static function question(string $code, string $telegram_id): string
    {
        return 'telegram_move:' . $telegram_id . ':' . $code;
    }

    private static function mask(string $email): string
    {
        return mb_substr($email, 0, 1) . '***' . strrchr($email, '@');
    }
}

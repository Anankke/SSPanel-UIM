<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Models\Config;
use App\Services\Bot\Telegram\HttpClient;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function array_filter;
use function array_keys;
use function array_map;
use function intdiv;
use function json_encode;
use function mb_convert_encoding;
use function strlen;

final class Telegram extends Base
{
    private Api $bot;

    /**
     * @throws TelegramSDKException
     */
    public function __construct()
    {
        $this->bot = new Api(Config::obtain('telegram_token'), false, new HttpClient());
    }

    /**
     * @throws TelegramSDKException
     */
    public function banGroupMember(int $user_id): void
    {
        $this->bot->banChatMember(
            [
                'chat_id' => Config::obtain('telegram_chatid'),
                'user_id' => $user_id,
            ]
        );
    }

    /**
     * @throws TelegramSDKException
     */
    public function unbanGroupMember(int $user_id): void
    {
        $this->bot->unbanChatMember(
            [
                'chat_id' => Config::obtain('telegram_chatid'),
                'user_id' => $user_id,
                'only_if_banned' => true,
            ]
        );
    }

    protected function deliver(string $to, array $spans): void
    {
        $text = '';
        $entities = [];
        $offset = 0;

        foreach ($spans as $span) {
            $length = intdiv(strlen(mb_convert_encoding($span->text, 'UTF-16LE', 'UTF-8')), 2);

            foreach (self::formats($span) as $format) {
                $entities[] = $format + ['offset' => $offset, 'length' => $length];
            }

            $text .= $span->text;
            $offset += $length;
        }

        $this->bot->sendMessage([
            'chat_id' => $to,
            'text' => $text,
            'entities' => json_encode($entities),
            'disable_web_page_preview' => false,
            'reply_to_message_id' => null,
            'reply_markup' => null,
        ]);
    }

    private static function formats(Span $span): array
    {
        if ($span->code && $span->url === null) {
            return [['type' => 'code']];
        }

        $formats = array_map(static fn (string $type): array => ['type' => $type], array_keys(array_filter([
            'bold' => $span->bold,
            'italic' => $span->italic,
            'underline' => $span->underline,
            'strikethrough' => $span->strike,
        ])));

        return $span->url === null ? $formats : [...$formats, ['type' => 'text_link', 'url' => $span->url]];
    }
}

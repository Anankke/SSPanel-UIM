<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Models\Config;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use function array_column;
use function array_map;
use function implode;
use function json_decode;
use function max;
use function preg_match;
use function preg_match_all;
use function preg_replace_callback;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrev;
use const VERSION;

final class Discord extends Base
{
    private const int MAX_LENGTH = 2000;

    private string $token;
    private Client $client;

    public function __construct(?Client $client = null)
    {
        $this->token = Config::obtain('discord_bot_token');
        $this->client = $client ?? new Client();
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    protected function deliver(string $to, array $spans): void
    {
        $headers = [
            'Authorization' => "Bot {$this->token}",
            'User-Agent' => 'DiscordBot (' . Config::obtain('appName') . ', ' . VERSION . ')',
            'Content-Type' => 'application/json',
        ];

        $channel_check_url = 'https://discord.com/api/v10/channels/' . $to;

        $channel_check_response = $this->client->get($channel_check_url, [
            'headers' => $headers,
            'http_errors' => false,
        ] + self::TIMEOUTS);

        if ($channel_check_response->getStatusCode() !== 200) {
            $dm_url = 'https://discord.com/api/v10/users/@me/channels';

            $dm_body = [
                'recipient_id' => $to,
            ];

            $dm_response = $this->client->post($dm_url, [
                'headers' => $headers,
                'json' => $dm_body,
            ] + self::TIMEOUTS);

            $to = json_decode($dm_response->getBody()->getContents())->id;
        }

        $channel_url = 'https://discord.com/api/v10/channels/' . $to . '/messages';

        $msg_body = [
            'content' => self::markdown($spans),
        ];

        $msg_response = $this->client->post($channel_url, [
            'headers' => $headers,
            'json' => $msg_body,
        ] + self::TIMEOUTS);

        if ($msg_response->getStatusCode() !== 200) {
            throw new Exception($msg_response->getBody()->getContents());
        }
    }

    protected function fits(array $spans): bool
    {
        return self::utf16Length(implode('', array_column($spans, 'text'))) <= self::MAX_LENGTH
            && self::utf16Length(self::markdown($spans)) <= self::MAX_LENGTH;
    }

    /**
     * @param list<Span> $spans
     */
    private static function markdown(array $spans): string
    {
        $content = '';
        $marked = false;

        foreach ($spans as $span) {
            preg_match($span->code ? '/^(\s*\n|)(.*?)(\s*)$/su' : '/^(\s*)(.*?)(\s*)$/su', $span->text, $part);
            [, $before, $text, $after] = $part;
            $marks = ($span->bold ? '**' : '') . ($span->italic ? '*' : '') . ($span->underline ? '__' : '') . ($span->strike ? '~~' : '');

            $content .= $before . ($marked && $before === '' && ($marks !== '' || $span->code) ? "\u{200B}" : '') . ($text === '' ? '' : self::mark($span->with($text), $marks)) . $after;
            $marked = $text !== '' && $after === '' && ($marks !== '' || $span->code);
        }

        return $content;
    }

    private static function mark(Span $span, string $marks): string
    {
        $text = $marks . ($span->code ? self::code($span->text) : self::escape($span->text)) . strrev($marks);

        return match (true) {
            $span->url === null => $text,
            $span->text === $span->url => '<' . $span->url . '>',
            preg_match('#://|[\[\]]#', $span->text) === 1 => $text . ' (' . $span->url . ' )',
            default => '[' . $text . '](' . str_replace(['(', ')'], ['%28', '%29'], $span->url) . ')',
        };
    }

    private static function code(string $text): string
    {
        if (str_contains($text, "\n")) {
            return "```\n" . str_replace('```', "``\u{200B}`", $text) . "\n```";
        }

        preg_match_all('/`+/', $text, $ticks);
        $fence = str_repeat('`', 1 + max([0, ...array_map(strlen(...), $ticks[0])]));
        $edge = str_contains($text, '`') ? ' ' : '';

        return $fence . $edge . $text . $edge . $fence;
    }

    private static function escape(string $text): string
    {
        return (string) preg_replace_callback(
            '#https?://[!-~]+|[\\\\*_~`|<>\[\]\#]|^-#m',
            static fn (array $match): string => str_starts_with($match[0], 'http') ? $match[0] : '\\' . $match[0],
            $text
        );
    }
}

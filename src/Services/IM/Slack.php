<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Models\Config;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use function array_column;
use function array_filter;
use function array_map;
use function htmlspecialchars;
use function implode;
use function json_decode;
use function mb_strlen;
use const ENT_NOQUOTES;

final class Slack extends Base
{
    private const int MAX_LENGTH = 40000;
    // Slack refuses blocks with more than about 13200 characters.
    private const int BLOCKS_LENGTH = 12000;

    private string $token;
    private Client $client;

    public function __construct(?Client $client = null)
    {
        $this->token = Config::obtain('slack_token');
        $this->client = $client ?? new Client();
    }

    /**
     * @throws GuzzleException
     */
    protected function deliver(string $to, array $spans): void
    {
        $url = 'https://slack.com/api/chat.postMessage';

        $headers = [
            'Authorization' => 'Bearer '.$this->token,
            'Content-Type' => 'application/json',
        ];

        $section = ['type' => 'rich_text_section', 'elements' => array_map(self::element(...), $spans)];
        $body = [
            'channel' => $to,
            'text' => self::escape(implode('', array_column($spans, 'text'))),
            'blocks' => [['type' => 'rich_text', 'elements' => [$section]]],
        ];

        if (self::isLong($spans)) {
            $body = ['channel' => $to, 'text' => implode('', array_map(self::markup(...), $spans))];
        }

        $response = $this->client->post($url, [
            'headers' => $headers,
            'json' => $body,
        ] + self::TIMEOUTS);

        $result = $response->getBody()->getContents();

        // Slack answers 200 to a refused message as well.
        if ($response->getStatusCode() !== 200 || ! (json_decode($result)->ok ?? false)) {
            throw new TransferException($result);
        }
    }

    protected function fits(array $spans): bool
    {
        return ! self::isLong($spans) || self::utf16Length(implode('', array_map(self::markup(...), $spans))) <= self::MAX_LENGTH;
    }

    /**
     * @param list<Span> $spans
     */
    private static function isLong(array $spans): bool
    {
        return mb_strlen(implode('', [...array_column($spans, 'text'), ...array_column($spans, 'url')])) > self::BLOCKS_LENGTH;
    }

    private static function markup(Span $span): string
    {
        $text = self::escape($span->text);

        return $span->url === null ? $text : '<' . self::escape($span->url) . '|' . $text . '>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES);
    }

    private static function element(Span $span): array
    {
        $style = array_filter([
            'bold' => $span->bold,
            'italic' => $span->italic,
            'underline' => $span->underline && $span->url === null,
            'strike' => $span->strike,
            'code' => $span->code,
        ]);

        return ['type' => $span->url === null ? 'text' : 'link', 'text' => $span->text]
            + ($span->url === null ? [] : ['url' => $span->url])
            + ($style === [] ? [] : ['style' => $style]);
    }
}

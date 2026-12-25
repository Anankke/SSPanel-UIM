<?php

declare(strict_types=1);

namespace App\Services\Bot\Telegram;

use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use function preg_replace;

/**
 * 建 Api 时都要传这个客户端
 */
final class HttpClient extends GuzzleHttpClient
{
    /**
     * @throws TelegramSDKException
     */
    public function send(
        string $url,
        string $method,
        array $headers = [],
        array $options = [],
        bool $isAsyncRequest = false
    ): ResponseInterface|PromiseInterface|null {
        try {
            return parent::send($url, $method, $headers, $options, $isAsyncRequest);
        } catch (TelegramSDKException $e) {
            throw new TelegramSDKException(preg_replace('~/bot[^/\s]+~', '/bot***', $e->getMessage()), $e->getCode());
        }
    }
}

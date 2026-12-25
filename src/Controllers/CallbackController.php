<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Config;
use App\Services\Bot\Telegram\Telegram;
use GuzzleHttp\Exception\GuzzleException;
use MaxMind\Db\Reader\InvalidDatabaseException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception as SmartyException;
use Telegram\Bot\Exceptions\TelegramSDKException;

final class CallbackController extends BaseController
{
    /**
     * @throws InvalidDatabaseException
     * @throws SmartyException
     * @throws TelegramSDKException|GuzzleException
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return match ($args['type']) {
            'telegram' => $this->telegram($request, $response, $args),
            default => $response->withStatus(404)->write($this->view()->fetch('404.tpl')),
        };
    }

    /**
     * @throws TelegramSDKException
     * @throws InvalidDatabaseException|GuzzleException
     */
    public function telegram(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        // Webhooks set by earlier versions have no such header until they are set again.
        $token = $request->hasHeader('X-Telegram-Bot-Api-Secret-Token') ?
            $request->getHeaderLine('X-Telegram-Bot-Api-Secret-Token') :
            $request->getQueryParam('token');
        $bot_token = Config::obtain('telegram_token');
        $webhook_token = Config::obtain('telegram_webhook_token');

        if (
            is_string($bot_token) && $bot_token !== '' &&
            is_string($webhook_token) && $webhook_token !== '' &&
            is_string($token) && $token !== '' &&
            hash_equals($webhook_token, $token)
        ) {
            Telegram::process($request);

            return $response->withStatus(204);
        }

        return $response->withStatus(400);
    }
}

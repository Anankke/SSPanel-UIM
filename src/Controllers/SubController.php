<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Config;
use App\Services\Subscribe;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use Telegram\Bot\Exceptions\TelegramSDKException;

final class SubController extends BaseController
{
    /**
     * @throws ClientExceptionInterface
     * @throws GuzzleException
     * @throws RedisException
     * @throws TelegramSDKException
     */
    public function index($request, $response, $args): ResponseInterface
    {
        if (! Config::obtain('Subscribe') || 'https://' . $request->getHeaderLine('Host') !== $_ENV['subUrl']) {
            return Subscribe::refuse($response);
        }

        return Subscribe::respond($request, $response, $args['token'], $args['subtype'] ?? Subscribe::formatFor($request));
    }
}

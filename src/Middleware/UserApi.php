<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\Config;
use App\Services\Refused;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use function json_encode;

/**
 * The V2Board user API: open to pages of any origin, as it never looks at cookies.
 */
final class UserApi implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (! Config::obtain('enable_v2board_api')) {
            throw new HttpNotFoundException($request);
        }

        try {
            $response = $request->getMethod() === 'OPTIONS'
                ? AppFactory::determineResponseFactory()->createResponse(204)
                : $handler->handle($request);
        } catch (Refused $e) {
            $response = self::refuse($e->getMessage(), $e->getCode() ?: 400);
        }

        return $response->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', $request->getHeaderLine('Access-Control-Request-Headers'))
            ->withHeader('Access-Control-Max-Age', '86400');
    }

    public static function refuse(string $message, int $status): ResponseInterface
    {
        $response = AppFactory::determineResponseFactory()->createResponse($status)
            ->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['status' => 'fail', 'message' => $message, 'data' => null]));

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Node\NodeAuth;
use App\Services\Node\NodeRefused;
use App\Services\Node\NodeSpec;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use function json_encode;

final class SogaToken implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $auth = NodeAuth::authenticate($request, $request->getHeaderLine('API-KEY'), $request->getHeaderLine('NODE-ID'));
        } catch (NodeRefused $e) {
            return self::error(401, $e->getMessage());
        }

        // 不能回 404：soga 会当成面板没有这个接口
        if ($auth->node === null || NodeSpec::of($auth->node)->protocol() === null) {
            return self::error(400, 'Node not found.');
        }

        return $handler->handle($request->withAttribute('nodeAuth', $auth));
    }

    private static function error(int $code, string $message): ResponseInterface
    {
        $response = AppFactory::determineResponseFactory()->createResponse($code)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['code' => $code, 'message' => $message]));

        return $response;
    }
}

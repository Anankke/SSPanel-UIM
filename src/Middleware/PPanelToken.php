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
use Slim\Routing\RouteContext;
use function json_encode;

final class PPanelToken implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        $route = RouteContext::fromRequest($request)->getRoute();

        try {
            $auth = NodeAuth::authenticate(
                $request,
                $query['secret_key'] ?? null,
                $route?->getArgument('id') ?? $query['server_id'] ?? null
            );
        } catch (NodeRefused $e) {
            return self::error(401, $e->getMessage());
        }

        if ($auth->node === null || NodeSpec::of($auth->node)->protocol() === null) {
            return self::error(404, 'Node not found.');
        }

        return $handler->handle($request->withAttribute('nodeAuth', $auth));
    }

    private static function error(int $code, string $msg): ResponseInterface
    {
        $response = AppFactory::determineResponseFactory()->createResponse($code)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['code' => $code, 'msg' => $msg]));

        return $response;
    }
}

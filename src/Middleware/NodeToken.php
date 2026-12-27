<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Node\NodeAuth;
use App\Services\Node\NodeRefused;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteContext;

final class NodeToken implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $query = $request->getQueryParams();
        $route = RouteContext::fromRequest($request)->getRoute();

        try {
            $auth = NodeAuth::authenticate(
                $request,
                $query['key'] ?? null,
                $route->getArgument('id') ?? $query['node_id'] ?? null,
                $route->getPattern() === '/mod_mu/users'
            );
        } catch (NodeRefused $e) {
            return ResponseHelper::error(AppFactory::determineResponseFactory()->createResponse(), $e->getMessage(), 401);
        }

        return $handler->handle($request->withAttribute('nodeAuth', $auth));
    }
}

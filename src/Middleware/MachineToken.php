<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\Node\NodeAuth;
use App\Services\Node\NodeRefused;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use function json_encode;

/**
 * 按机器连的 Xboard-Node 不带节点号的两个接口，放行后 machineNodes 是这台机器的节点
 */
final class MachineToken implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Xboard-Node 写在正文里，Peach 写在 query 里
        $params = (array) $request->getParsedBody() + $request->getQueryParams();

        try {
            $nodes = NodeAuth::machineNodes($request, $params['token'] ?? null);
        } catch (NodeRefused $e) {
            $response = AppFactory::determineResponseFactory()->createResponse(401)->withHeader('Content-Type', 'application/json');
            $response->getBody()->write((string) json_encode(['message' => $e->getMessage()]));

            return $response;
        }

        return $handler->handle($request->withAttribute('machineNodes', $nodes));
    }
}

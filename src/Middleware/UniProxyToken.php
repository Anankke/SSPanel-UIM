<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Models\Config;
use App\Services\Node\NodeAuth;
use App\Services\Node\NodeRefused;
use App\Services\Node\NodeSpec;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteContext;
use function in_array;
use function is_scalar;
use function json_encode;

/**
 * V2Board 一系的鉴权，放行后 nodeAuth 的 $node 一定存在，并且是请求说的那种协议；只有不带节点号的握手可以没有
 */
final class UniProxyToken implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Xboard-Node 的 POST 把这几个参数和数据放在同一个 JSON 对象里，其余都在 query
        $params = (array) $request->getParsedBody() + $request->getQueryParams();
        $type = $params['node_type'] ?? null;
        $node_id = $params['node_id'] ?? null;
        $pattern = RouteContext::fromRequest($request)->getRoute()?->getPattern();

        // XrayR 说 v2ray；Xboard 的后端两代 Hysteria 都说 hysteria，这里只有第二代
        $type = match ($type) {
            'v2ray' => 'vmess',
            'hysteria' => 'hysteria2',
            default => $type,
        };

        // Of a site that came from V2Board or Xboard, by the protocol and the number there, or by the number alone.
        // A machine asks for the numbers that it was told here
        if (! isset($params['machine_id']) && ($type === null || is_scalar($type)) && is_scalar($node_id)) {
            $node_id = ((array) Config::obtain('uniproxy_node_ids'))[$type . ':' . $node_id] ?? $node_id;
        }

        try {
            $auth = NodeAuth::authenticate(
                $request,
                $params['token'] ?? null,
                $node_id,
                $pattern === '/api/v1/server/UniProxy/user'
            );
        } catch (NodeRefused $e) {
            return self::refuse(401, $e->getMessage());
        }

        if ($auth->node === null && $node_id === null && $pattern === '/api/v2/server/handshake') {
            return $handler->handle($request);
        }

        $protocol = $auth->node === null ? null : NodeSpec::of($auth->node)->protocol();

        if ($protocol === null || ! in_array($type ?? 'v2node', ['v2node', $protocol], true)) {
            return self::refuse(404, 'Node not found.');
        }

        return $handler->handle($request->withAttribute('nodeAuth', $auth));
    }

    private static function refuse(int $status, string $message): ResponseInterface
    {
        $response = AppFactory::determineResponseFactory()->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write((string) json_encode(['message' => $message]));

        return $response;
    }
}

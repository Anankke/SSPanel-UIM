<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\DynamicRate;
use App\Services\Node\NodeService;
use App\Services\Node\NodeSpec;
use App\Services\Subscribe;
use App\Services\Subscribe\Vless;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final class ServerController extends Base
{
    private const ONLINE = 1;

    public function fetch(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        /** @var Builder<Node> $nodes */
        $nodes = NodeService::nodesOf($user);
        $nodes->orderBy('display_order')->orderBy('node_class')->orderBy('name');
        $servers = [];

        foreach ($nodes->get() as $index => $node) {
            $servers[] = self::server($node, $user, $index);
        }

        return self::answer($response, $servers);
    }

    /**
     * @param array<string, string> $args
     */
    public function subscribe(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if (! Config::obtain('Subscribe')) {
            throw new RequestRefused('本站未提供订阅');
        }

        return Subscribe::respond(
            $request,
            $response,
            $args['token'] ?? self::input($request, 'token'),
            Subscribe::formatFor($request)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function server(Node $node, User $user, int $index): array
    {
        $online = (int) ($node->getNodeOnlineStatus() === self::ONLINE);
        $spec = NodeSpec::of($node);

        return [
            'id' => (int) $node->id,
            'name' => $node->name,
            'type' => match ((int) $node->sort) {
                0, 1 => 'shadowsocks',
                2 => 'tuic',
                11 => Vless::enabled($spec->config) ? 'vless' : 'vmess',
                14 => 'trojan',
                15 => 'hysteria',
                16 => 'anytls',
                17 => 'mieru',
                default => 'unknown',
            },
            'host' => $node->server,
            'port' => (int) ($node->sort === 0 ? $user->port : $spec->clientPort()),
            'rate' => DynamicRate::now($node),
            'tags' => [],
            'is_online' => $online,
            'last_check_at' => $node->node_heartbeat ?: null,
            'show' => 1,
            'sort' => $index,
            'group_id' => [(int) $node->node_group],
            'parent_id' => $node->parent_id ?: null,
            'cache_key' => $node->id . '-' . $node->node_heartbeat . '-' . $online,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers\NodeApi;

use App\Controllers\BaseController;
use App\Services\Node\NodeCredential;
use App\Services\Node\NodeService;
use App\Services\Node\NodeSpec;
use App\Services\Node\OnlineSnapshots;
use App\Services\Node\PushStatus;
use App\Services\Node\TrafficDelta;
use App\Services\Node\UniProxyFormat;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function is_int;
use function strlen;
use function substr;

/**
 * V2Board 一系的节点接口：V2bX 用 v1，v2node 用 v2 的 config 和 v1 的其余，Xboard-Node 用 handshake、v1 的 config 与 user、report，
 * 按机器连的 Xboard-Node 用 machine/nodes、v2 的 config 与 user，都带 machine_id
 */
final class UniProxy extends BaseController
{
    /**
     * POST /api/v2/server/handshake
     */
    public function handshake(ServerRequest $request, Response $response): ResponseInterface
    {
        return $response->withJson([
            'websocket' => PushStatus::isAlive()
                // replaces_pull：config 和 user 变了都会推，到期和流量用完也算，连着时不用再定时拉
                ? ['enabled' => true, 'ws_url' => self::pushUrl($request), 'replaces_pull' => true]
                : ['enabled' => false],
            'settings' => UniProxyFormat::INTERVALS,
        ]);
    }

    /**
     * POST /api/v2/server/machine/nodes
     */
    public function machineNodes(ServerRequest $request, Response $response): ResponseInterface
    {
        return $response->withJson([
            'nodes' => UniProxyFormat::nodes($request->getAttribute('machineNodes')),
            'base_config' => UniProxyFormat::INTERVALS,
        ]);
    }

    /**
     * GET /api/v1/server/UniProxy/config
     */
    public function config(ServerRequest $request, Response $response): ResponseInterface
    {
        return ResponseHelper::jsonWithEtag(
            $request,
            $response,
            UniProxyFormat::config($request->getAttribute('nodeAuth')->node, UniProxyFormat::routes())
        );
    }

    /**
     * GET /api/v2/server/config
     */
    public function v2nodeConfig(ServerRequest $request, Response $response): ResponseInterface
    {
        if ($request->getQueryParam('machine_id') !== null) {
            return $this->config($request, $response);
        }

        $node = $request->getAttribute('nodeAuth')->node;
        $spec = NodeSpec::of($node);
        $config = UniProxyFormat::listener($node, $spec, UniProxyFormat::routes());
        $reality = $spec->reality();
        $certificate = $spec->certificate();

        return ResponseHelper::jsonWithEtag($request, $response, [
            ...$config,
            'network_settings' => (object) $spec->networkSettings(),
            'tls_settings' => match ($spec->security()) {
                'reality' => [
                    'server_names' => $reality['server_names'],
                    'dest' => $reality['dest_host'],
                    'server_port' => $reality['dest_port'],
                    'private_key' => $reality['private_key'],
                    'short_ids' => $reality['short_ids'],
                    'xver' => (string) $reality['xver'],
                ],
                'tls' => [
                    'server_name' => $config['server_name'],
                    'cert_mode' => $certificate['mode'],
                    'cert_file' => $certificate['file'],
                    'key_file' => $certificate['key'],
                    'provider' => $certificate['dns_provider'],
                    'dns_env' => $certificate['dns_env'],
                ],
                default => null,
            },
        ]);
    }

    /**
     * GET /api/v1/server/UniProxy/user、/api/v2/server/user
     */
    public function user(ServerRequest $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('nodeAuth');
        $node = $auth->node;

        if ($auth->purpose === NodeCredential::PURPOSE_TEST_HEARTBEAT) {
            NodeService::beat($node);

            return ResponseHelper::jsonWithEtag($request, $response, ['users' => []]);
        }

        return ResponseHelper::jsonWithEtag($request, $response, ['users' => UniProxyFormat::users($node, NodeService::servedUsers($node))]);
    }

    /**
     * GET /api/v1/server/UniProxy/alivelist
     */
    public function aliveList(ServerRequest $request, Response $response): ResponseInterface
    {
        return $response->withJson(['alive' => (object) NodeService::aliveCounts()]);
    }

    /**
     * POST /api/v1/server/UniProxy/push
     */
    public function push(ServerRequest $request, Response $response): ResponseInterface
    {
        $deltas = self::deltas($request->getParsedBody());

        if ($deltas === null) {
            return self::invalid($response);
        }

        NodeService::recordTraffic($request->getAttribute('nodeAuth')->node, $deltas);

        return $response->withJson(['data' => true]);
    }

    /**
     * POST /api/v1/server/UniProxy/alive
     */
    public function alive(ServerRequest $request, Response $response): ResponseInterface
    {
        $ips = UniProxyFormat::aliveIps($request->getParsedBody());

        if ($ips === null) {
            return self::invalid($response);
        }

        NodeService::recordAliveIps($request->getAttribute('nodeAuth')->node, $ips);

        return $response->withJson(['data' => true]);
    }

    /**
     * POST /api/v1/server/UniProxy/status、/api/v2/server/machine/status
     */
    public function status(ServerRequest $request, Response $response): ResponseInterface
    {
        return $response->withJson(['data' => true]);
    }

    /**
     * POST /api/v2/server/report
     *
     * 回错误时 Xboard-Node 会整份重发，所以流量最后记
     */
    public function report(ServerRequest $request, Response $response): ResponseInterface
    {
        $data = (array) $request->getParsedBody();
        $deltas = self::deltas($data['traffic'] ?? []);
        $ips = UniProxyFormat::aliveIps($data['alive'] ?? []);

        if ($deltas === null || $ips === null) {
            return self::invalid($response);
        }

        $node = $request->getAttribute('nodeAuth')->node;
        $snapshots = new OnlineSnapshots();

        // Xboard-Node 的在线地址没变就不带 alive，只带 online；都走了两样都没有
        if ($ips === [] && ($data['online'] ?? []) !== []) {
            $snapshots->renew([$node->id => $node]);
        } else {
            $snapshots->keep($node, $ips);
            NodeService::recordAliveIps($node, $ips);
        }

        NodeService::recordTraffic($node, $deltas);

        return $response->withJson(['data' => true]);
    }

    /**
     * 节点号照 uniproxy_node_ids 换过的写明是哪一个：它连上来时只报自己配置里的号，不报协议
     */
    private static function pushUrl(ServerRequest $request): string
    {
        $url = 'wss' . substr($_ENV['webAPIUrl'], strlen('https')) . '/ws/node';
        $node = $request->getAttribute('nodeAuth')?->node;
        $asked = ((array) $request->getParsedBody() + $request->getQueryParams())['node_id'] ?? null;

        return $node === null || $asked === null || (string) $asked === (string) $node->id ? $url : $url . '?node=' . $node->id;
    }

    private static function invalid(Response $response): ResponseInterface
    {
        return $response->withStatus(400)->withJson(['message' => 'Invalid data.']);
    }

    /**
     * @return list<TrafficDelta>|null 格式不对时为 null
     */
    private static function deltas(mixed $data): ?array
    {
        $data = UniProxyFormat::byUser($data);

        if ($data === null) {
            return null;
        }

        $deltas = [];

        foreach ($data as $user_id => $traffic) {
            $up = $traffic[0] ?? null;
            $down = $traffic[1] ?? null;

            if (! is_int($up) || ! is_int($down) || $up < 0 || $down < 0) {
                return null;
            }

            $deltas[] = new TrafficDelta($user_id, $up, $down);
        }

        return $deltas;
    }
}

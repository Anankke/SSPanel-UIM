<?php

declare(strict_types=1);

namespace App\Controllers\NodeApi;

use App\Controllers\BaseController;
use App\Models\Node;
use App\Services\Node\AliveIp;
use App\Services\Node\AuditHit;
use App\Services\Node\NodeService;
use App\Services\Node\NodeSpec;
use App\Services\Node\TrafficDelta;
use App\Services\Subscribe\Hysteria2;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use stdClass;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;

/**
 * soga 的 soga-v1 接口：https://www.yougotme.cc/soga/doc/sogav1-webapi-kai-fa-wen-dang 。八个入口都要有，少一个它就不工作
 */
final class SogaV1 extends BaseController
{
    /**
     * GET /api/v1/node
     */
    public function config(ServerRequest $request, Response $response): ResponseInterface
    {
        $node = $request->getAttribute('nodeAuth')->node;
        $spec = NodeSpec::of($node);

        if (! self::serves($request, $spec)) {
            return self::error($response, 'Node not found.');
        }

        if ($spec->protocol() === 'mieru' && $spec->mieruTransport() !== 'TCP') {
            return self::error($response, 'soga only supports Mieru over TCP.');
        }

        return ResponseHelper::jsonWithEtag($request, $response, [
            // 不给 speed_limit：它限的是整个节点，面板的节点限速是对每个用户的，已经算进用户的 speed_limit
            'basic' => ['pull_interval' => 60, 'push_interval' => 60],
            'config' => ['port' => $spec->listenPort(), ...self::listener($node, $spec)],
        ]);
    }

    /**
     * GET /api/v1/users
     */
    public function users(ServerRequest $request, Response $response): ResponseInterface
    {
        $node = $request->getAttribute('nodeAuth')->node;
        $spec = NodeSpec::of($node);

        if (! self::serves($request, $spec)) {
            return self::error($response, 'Node not found.');
        }

        $users = [];

        foreach (NodeService::servedUsers($node) as $user) {
            $users[] = [
                'id' => $user->id,
                ...self::credential($spec, $user),
                'speed_limit' => NodeService::speedLimit($node, $user),
                'device_limit' => $user->node_iplimit,
                'tcp_limit' => 0,
            ];
        }

        return ResponseHelper::jsonWithEtag($request, $response, $users);
    }

    /**
     * GET /api/v1/audit_rules
     */
    public function auditRules(ServerRequest $request, Response $response): ResponseInterface
    {
        $rules = [];

        foreach (NodeService::textAuditRules() as $rule) {
            $rules[] = ['id' => $rule->id, 'rule' => 'regexp:' . $rule->regex];
        }

        return ResponseHelper::jsonWithEtag($request, $response, $rules);
    }

    /**
     * GET /api/v1/white_list
     */
    public function whiteList(ServerRequest $request, Response $response): ResponseInterface
    {
        return $response->withJson([]);
    }

    /**
     * POST /api/v1/traffic
     */
    public function traffic(ServerRequest $request, Response $response): ResponseInterface
    {
        $deltas = [];

        foreach (self::rows($request) as $row) {
            $id = $row['id'] ?? null;
            $up = $row['u'] ?? null;
            $down = $row['d'] ?? null;

            if (! is_int($id) || ! is_int($up) || ! is_int($down) || $up < 0 || $down < 0) {
                return self::error($response, 'Invalid data.');
            }

            $deltas[] = new TrafficDelta($id, $up, $down);
        }

        NodeService::recordTraffic($request->getAttribute('nodeAuth')->node, $deltas);

        return self::success($response);
    }

    /**
     * POST /api/v1/alive_ip
     */
    public function aliveIp(ServerRequest $request, Response $response): ResponseInterface
    {
        $ips = [];

        foreach (self::rows($request) as $row) {
            if (! is_int($row['id'] ?? null) || ! is_array($row['ips'] ?? null)) {
                return self::error($response, 'Invalid data.');
            }

            foreach ($row['ips'] as $ip) {
                $ips[] = new AliveIp($row['id'], is_string($ip) ? $ip : '');
            }
        }

        NodeService::recordAliveIps($request->getAttribute('nodeAuth')->node, $ips);

        return self::success($response);
    }

    /**
     * POST /api/v1/audit_log
     */
    public function auditLog(ServerRequest $request, Response $response): ResponseInterface
    {
        $hits = [];

        foreach (self::rows($request) as $row) {
            if (! is_int($row['user_id'] ?? null) || ! is_int($row['audit_id'] ?? null)) {
                return self::error($response, 'Invalid data.');
            }

            $hits[] = new AuditHit($row['user_id'], $row['audit_id']);
        }

        NodeService::recordAuditHits($request->getAttribute('nodeAuth')->node, $hits);

        return self::success($response);
    }

    /**
     * POST /api/v1/status
     */
    public function status(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::success($response);
    }

    private static function serves(ServerRequest $request, NodeSpec $spec): bool
    {
        $type = $spec->protocol() === 'hysteria2' ? 'hysteria' : $spec->protocol();

        return $type !== 'tuic' && $type === $request->getHeaderLine('NODE-TYPE');
    }

    /**
     * @return array<string, mixed>
     */
    private static function listener(Node $node, NodeSpec $spec): array
    {
        return match ($spec->protocol()) {
            'shadowsocks' => ['cipher' => $spec->ssMethod(), 'password' => $spec->ssServerKey(), 'obfs' => 'plain'],
            'hysteria2' => self::hysteria2($node),
            'vless' => [...self::stream($spec), ...self::security($spec), 'decryption' => $spec->vlessDecryption()['value'] ?? ''],
            'anytls' => [...self::security($spec), 'padding_scheme' => $spec->paddingScheme()],
            'mieru' => ['transport' => $spec->mieruTransport()],
            default => [...self::stream($spec), 'tls_type' => $spec->security()],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function hysteria2(Node $node): array
    {
        $config = Hysteria2::config($node);
        $bandwidth = Hysteria2::nodeBandwidth($node);

        return [
            'obfs' => ($config['obfs'] ?? 'none') === 'none' ? 'plain' : $config['obfs'],
            'obfs_password' => $config['obfs_password'] ?? '',
            'up_mbps' => $bandwidth['up'],
            'down_mbps' => $bandwidth['down'],
        ];
    }

    /**
     * soga 不认识的传输方式也照给：它会在日志里说出来，不会起一个客户端连不上的监听
     *
     * @return array<string, mixed>
     */
    private static function stream(NodeSpec $spec): array
    {
        $network = $spec->network();
        $settings = $spec->networkSettings();

        return match ($network) {
            'grpc' => ['stream_type' => 'grpc', 'service_name' => $settings['serviceName']],
            'tcp' => isset($settings['header']) ? ['stream_type' => 'http', 'path' => $spec->path()] : ['stream_type' => 'tcp'],
            'xhttp' => ['stream_type' => 'xhttp', 'xhttp_settings' => ['path' => $spec->path(), 'mode' => 'auto']],
            default => ['stream_type' => $network, 'path' => $spec->path()],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function security(NodeSpec $spec): array
    {
        $security = ['tls_type' => $spec->security(), 'flow' => $spec->config['flow'] ?? ''];

        if ($security['tls_type'] !== 'reality') {
            return $security;
        }

        $reality = $spec->reality();

        return [
            ...$security,
            'server_names' => $reality['server_names'],
            'private_key' => $reality['private_key'],
            'short_ids' => $reality['short_ids'],
            'dest' => $reality['dest_host'] . ':' . $reality['dest_port'],
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private static function credential(NodeSpec $spec, stdClass $user): array
    {
        return match ($spec->protocol()) {
            'vmess', 'vless' => ['uuid' => $user->uuid],
            'shadowsocks' => ['password' => $spec->ssUserKey($user)],
            'mieru' => ['username' => $user->uuid, 'password' => $user->uuid],
            default => ['password' => $spec->credential($user)],
        };
    }

    /**
     * @return array<int, mixed> 请求体不是数组时是一个空行，由逐行的检查拒掉
     */
    private static function rows(ServerRequest $request): array
    {
        $rows = json_decode((string) $request->getBody(), true);

        return is_array($rows) ? $rows : [null];
    }

    private static function success(Response $response): ResponseInterface
    {
        return $response->withJson(['code' => 0, 'message' => '']);
    }

    /**
     * 不能回 404：soga 会当成面板没有这个接口
     */
    private static function error(Response $response, string $message): ResponseInterface
    {
        return $response->withStatus(400)->withJson(['code' => 400, 'message' => $message]);
    }
}

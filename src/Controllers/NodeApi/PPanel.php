<?php

declare(strict_types=1);

namespace App\Controllers\NodeApi;

use App\Controllers\BaseController;
use App\Models\Node;
use App\Services\Node\AliveIp;
use App\Services\Node\NodeService;
use App\Services\Node\NodeSpec;
use App\Services\Node\TrafficDelta;
use App\Services\Subscribe\Hysteria2;
use App\Utils\ResponseHelper;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Throwable;
use function base64_decode;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function syslog;
use const LOG_WARNING;

/**
 * PPanel 的节点接口，给 ppanel-node 用。它先要 protobuf，配置接口回了 JSON 它就全程用 JSON
 */
final class PPanel extends BaseController
{
    /**
     * GET /v2/server/{id}
     */
    public function config(ServerRequest $request, Response $response): ResponseInterface
    {
        $node = $request->getAttribute('nodeAuth')->node;
        $spec = NodeSpec::of($node);
        $unsupported = self::unsupported($spec);

        if ($unsupported !== null) {
            return self::error($response, 422, $unsupported);
        }

        return ResponseHelper::jsonWithEtag($request, $response, [
            'code' => 200,
            'msg' => 'success',
            'data' => [
                'push_interval' => 60,
                'pull_interval' => 60,
                'block' => self::block(),
                'protocols' => [self::listener($node, $spec)],
                'total' => 1,
            ],
        ]);
    }

    /**
     * GET /v1/server/user
     */
    public function users(ServerRequest $request, Response $response): ResponseInterface
    {
        $node = $request->getAttribute('nodeAuth')->node;
        $spec = NodeSpec::of($node);

        if ($spec->protocol() !== $request->getQueryParam('protocol')) {
            return self::error($response, 404, 'Node not found.');
        }

        $users = [];

        foreach (NodeService::servedUsers($node) as $user) {
            $users[] = [
                'id' => $user->id,
                'uuid' => $spec->credential($user),
                'speed_limit' => NodeService::speedLimit($node, $user),
                'device_limit' => $user->node_iplimit,
            ];
        }

        return ResponseHelper::jsonWithEtag($request, $response, ['users' => $users]);
    }

    /**
     * GET /v1/server/alivelist
     */
    public function alive(ServerRequest $request, Response $response): ResponseInterface
    {
        $alive = NodeService::aliveCounts();
        // 别的后端报过不带用户的 IP；表里有一个 0，ppanel-node 就整张不收
        unset($alive[0]);

        return $response->withJson(['alive' => (object) $alive]);
    }

    /**
     * POST /v1/server/push
     *
     * 不比对 protocol：节点换了协议后，原来那个协议剩下的流量还会带着旧名字报上来
     */
    public function traffic(ServerRequest $request, Response $response): ResponseInterface
    {
        $deltas = [];

        foreach (self::rows($request, 'traffic') as $row) {
            $uid = $row['uid'] ?? null;
            $up = $row['upload'] ?? null;
            $down = $row['download'] ?? null;

            if (! is_int($uid) || ! is_int($up) || ! is_int($down) || $up < 0 || $down < 0) {
                return self::error($response, 400, 'Invalid data.');
            }

            $deltas[] = new TrafficDelta($uid, $up, $down);
        }

        // 没收到确认的一批会用同一个编号重发
        $report_id = $request->getHeaderLine('Idempotency-Key');
        NodeService::recordTraffic(
            $request->getAttribute('nodeAuth')->node,
            $deltas,
            preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $report_id) === 1 ? $report_id : null
        );

        return self::success($response);
    }

    /**
     * POST /v1/server/online
     */
    public function online(ServerRequest $request, Response $response): ResponseInterface
    {
        $ips = [];

        foreach (self::rows($request, 'users') as $row) {
            $uid = $row['uid'] ?? null;
            $ip = $row['ip'] ?? null;

            if (! is_int($uid) || ! is_string($ip)) {
                return self::error($response, 400, 'Invalid data.');
            }

            $ips[] = new AliveIp($uid, $ip);
        }

        NodeService::recordAliveIps($request->getAttribute('nodeAuth')->node, $ips);

        return self::success($response);
    }

    /**
     * POST /v1/server/device
     *
     * 回错误会让节点有一阵子不放任何新 IP 进来，所以出了错也只拒这一个。ttl_seconds 内节点不再问，不能超过在线窗口
     */
    public function device(ServerRequest $request, Response $response): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        $uid = $body['uid'] ?? null;
        $ip = $body['ip'] ?? null;

        try {
            $allowed = is_int($uid) && is_string($ip) &&
                NodeService::claimDevice($request->getAttribute('nodeAuth')->node, $uid, $ip);
        } catch (Throwable $e) {
            syslog(LOG_WARNING, 'node_device_claim_failed ' . $e::class);
            $allowed = false;
        }

        return $response->withJson(['allowed' => $allowed, 'ttl_seconds' => NodeService::ALIVE_WINDOW]);
    }

    /**
     * POST /v1/server/status
     */
    public function status(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::success($response);
    }

    /**
     * 照着配置会起一个客户端连不上的监听、而 ppanel-node 自己不报错的情况；这句话会原样出现在它的日志里
     */
    private static function unsupported(NodeSpec $spec): ?string
    {
        if ($spec->protocol() === 'mieru') {
            return 'ppanel-node does not support Mieru.';
        }

        if ($spec->protocol() === 'tuic') {
            return 'TUIC is not served on this interface.';
        }

        if ($spec->protocol() === 'shadowsocks' && self::serverKey($spec) === null) {
            return 'ppanel-node can only use a server_key that is the Base64 of plain text.';
        }

        if (isset($spec->networkSettings()['header'])) {
            return 'ppanel-node does not support the HTTP header of the tcp network.';
        }

        return null;
    }

    /**
     * ppanel-node 会把收到的密钥当文本再编一次 Base64，而 JSON 带不了不是 UTF-8 的字节
     */
    private static function serverKey(NodeSpec $spec): ?string
    {
        $key = base64_decode($spec->ssServerKey(), true);

        return $key !== false && preg_match('//u', $key) === 1 ? $key : null;
    }

    /**
     * 十六进制规则匹配的是数据包，ppanel-node 只能按域名拦
     *
     * @return list<string>
     */
    private static function block(): array
    {
        $rules = [];

        foreach (NodeService::textAuditRules() as $rule) {
            $rules[] = 'regex:' . $rule->regex;
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private static function listener(Node $node, NodeSpec $spec): array
    {
        $listener = ['type' => $spec->protocol(), 'port' => $spec->listenPort(), 'enable' => true];

        if ($listener['type'] === 'shadowsocks') {
            return [...$listener, 'cipher' => $spec->ssMethod(), 'server_key' => self::serverKey($spec)];
        }

        $listener = [...$listener, 'security' => $spec->security(), ...self::security($node, $spec)];

        if ($listener['type'] === 'hysteria2') {
            $config = Hysteria2::config($node);
            $bandwidth = Hysteria2::nodeBandwidth($node);

            return [
                ...$listener,
                'up_mbps' => $bandwidth['up'],
                'down_mbps' => $bandwidth['down'],
                'obfs' => $config['obfs'] ?? 'none',
                'obfs_password' => $config['obfs_password'] ?? '',
            ];
        }

        if ($listener['type'] === 'anytls') {
            return [...$listener, 'padding_scheme' => implode("\n", $spec->paddingScheme())];
        }

        $settings = $spec->networkSettings();

        return [
            ...$listener,
            'transport' => $spec->network(),
            'path' => $settings['path'] ?? '',
            'service_name' => $settings['serviceName'] ?? '',
            'flow' => $spec->config['flow'] ?? '',
            ...self::vlessEncryption($spec),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function vlessEncryption(NodeSpec $spec): array
    {
        $decryption = $spec->protocol() === 'vless' ? $spec->vlessDecryption() : null;

        return $decryption === null ? [] : [
            'encryption' => $decryption['method'],
            'encryption_mode' => $decryption['mode'],
            'encryption_ticket' => $decryption['ticket'],
            'encryption_server_padding' => $decryption['padding'],
            'encryption_private_key' => $decryption['private_key'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function security(Node $node, NodeSpec $spec): array
    {
        if ($spec->security() === 'reality') {
            $reality = $spec->reality();

            return [
                'sni' => $reality['server_name'],
                'reality_server_addr' => $reality['dest_host'],
                'reality_server_port' => (int) $reality['dest_port'],
                'reality_private_key' => $reality['private_key'],
                'reality_short_id' => $reality['short_id'],
            ];
        }

        if ($spec->security() === 'none') {
            return [];
        }

        $certificate = $spec->certificate();

        return [
            // 证书是站长自己放的文件时，给了 sni 它会先核对，对不上就不启动
            'sni' => $certificate['mode'] === 'file' ? '' : $spec->certificateName($node),
            'cert_mode' => $certificate['mode'],
            'cert_dns_provider' => $certificate['dns_provider'],
            'cert_dns_env' => $certificate['dns_env'],
        ];
    }

    /**
     * @return array<int, mixed> 请求体里没有这个数组时是一个空行，由逐行的检查拒掉
     */
    private static function rows(ServerRequest $request, string $key): array
    {
        $rows = json_decode((string) $request->getBody(), true)[$key] ?? null;

        return is_array($rows) ? $rows : [null];
    }

    private static function success(Response $response): ResponseInterface
    {
        return $response->withJson(['code' => 200, 'msg' => 'success']);
    }

    private static function error(Response $response, int $code, string $msg): ResponseInterface
    {
        return $response->withStatus($code)->withJson(['code' => $code, 'msg' => $msg]);
    }
}

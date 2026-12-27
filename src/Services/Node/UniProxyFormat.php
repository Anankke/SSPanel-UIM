<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\DetectRule;
use App\Models\Node;
use App\Services\Subscribe\Hysteria2;
use Ramsey\Uuid\Uuid;
use stdClass;
use function array_column;
use function array_filter;
use function array_intersect_key;
use function array_is_list;
use function array_map;
use function array_merge;
use function array_values;
use function explode;
use function hash_hmac;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function strtr;
use const ARRAY_FILTER_USE_KEY;

/**
 * V2Board 一系后端认的写法：节点配置、用户表、机器名下的节点。REST 接口和推送给的是同一份
 */
final class UniProxyFormat
{
    public const INTERVALS = ['push_interval' => 60, 'pull_interval' => 60];
    private const SECURITY = ['none' => 0, 'tls' => 1, 'reality' => 2];
    // custom_config 里照 Xboard-Node 的写法填、原样给它的
    private const PASSED_ON = ['multiplex' => 0, 'custom_outbounds' => 0, 'custom_routes' => 0, 'cert_config' => 0];

    /**
     * V2bX 用 tlsSettings，Xboard-Node 用 tls_settings：REALITY 的 dest 前者只要主机名，后者要带端口。
     * V2bX 两个都解码，short_id 只能是字符串
     *
     * @param list<array<string, mixed>> $routes 见 routes()
     *
     * @return array<string, mixed>
     */
    public static function config(Node $node, array $routes): array
    {
        $spec = NodeSpec::of($node);
        $config = self::listener($node, $spec, $routes);
        $reality = $spec->reality();

        if ($spec->security() === 'reality') {
            $config['tlsSettings'] = [
                'server_name' => $reality['server_name'],
                'dest' => $reality['dest_host'],
                'server_port' => $reality['dest_port'],
                'private_key' => $reality['private_key'],
                'short_id' => $reality['short_id'],
                'xver' => (string) $reality['xver'],
            ];
            $config['tls_settings'] = [
                'server_name' => $reality['server_name'],
                'dest' => $reality['dest_host'] . ':' . $reality['dest_port'],
                'private_key' => $reality['private_key'],
                'short_id' => $reality['short_id'],
            ];
        }

        if ($config['protocol'] === 'hysteria2') {
            $config = [...$config, 'protocol' => 'hysteria', 'version' => 2, 'obfs-password' => $config['obfs_password']];
            unset($config['obfs_password']);
        }

        // Xboard-Node 的 routes 没有正则，自定义规则的 domains 在 xray 内核上有
        if ($config['routes'] !== []) {
            $config['custom_route_rules'] = [
                [
                    'match' => ['domains' => array_merge(...array_column($config['routes'], 'match'))],
                    'action' => ['type' => 'block'],
                ],
            ];
        }

        return [
            ...$config,
            'networkSettings' => (object) $spec->networkSettings(),
            'cert_config' => self::certConfig($spec, $config['server_name']),
            ...array_intersect_key($spec->config, self::PASSED_ON),
        ];
    }

    /**
     * 三家都认的部分。同一个字段的两种写法不能一起给，把它们当别名解码的后端会报重复的键，整份拒收
     *
     * @param list<array<string, mixed>> $routes 见 routes()
     *
     * @return array<string, mixed>
     */
    public static function listener(Node $node, NodeSpec $spec, array $routes): array
    {
        $protocol = $spec->protocol();

        return [
            'protocol' => $protocol,
            'listen_ip' => $spec->listenIp(),
            'server_port' => $spec->listenPort(),
            'server_name' => $spec->certificateName($node),
            'network' => $spec->network(),
            'tls' => self::SECURITY[$spec->security()],
            ...match ($protocol) {
                'shadowsocks' => ['cipher' => $spec->ssMethod(), 'server_key' => $spec->ssServerKey()],
                'vless' => ['flow' => $spec->config['flow'] ?? '', ...self::vlessEncryption($spec)],
                'hysteria2' => self::hysteria2($node),
                'tuic' => ['congestion_control' => $spec->tuicCongestionControl(), 'zero_rtt_handshake' => $spec->tuicZeroRtt()],
                'anytls' => $spec->paddingScheme() === [] ? [] : ['padding_scheme' => $spec->paddingScheme()],
                'mieru' => ['transport' => $spec->mieruTransport(), 'traffic_pattern' => $spec->config['traffic_pattern'] ?? ''],
                default => [],
            },
            'base_config' => self::INTERVALS,
            'routes' => $routes,
        ];
    }

    /**
     * Xboard-Node 把带 / 的都当网段，内核会因此起不来，所以写成 \x2f
     *
     * @return list<array<string, mixed>>
     */
    public static function routes(): array
    {
        return array_values(NodeService::textAuditRules()->map(static fn (DetectRule $rule): array => [
            'id' => $rule->id,
            'match' => ['regexp:' . strtr($rule->regex, ['\\\\' => '\\\\', '\/' => '\x2f', '/' => '\x2f'])],
            'action' => 'block',
        ])->all());
    }

    /**
     * @param list<stdClass> $served 见 NodeService::currentUsers()
     *
     * @return non-empty-list<array{id: int, uuid: string, speed_limit: int, device_limit: int}>
     */
    public static function users(Node $node, array $served): array
    {
        $spec = NodeSpec::of($node);

        return $served === [] ? [self::nobody($node, $spec)] : array_map(static fn (stdClass $user): array => [
            'id' => $user->id,
            'uuid' => $spec->credential($user),
            'speed_limit' => NodeService::speedLimit($node, $user),
            'device_limit' => $user->node_iplimit,
        ], $served);
    }

    /**
     * 这个值一样的节点，服务的用户相同时 users() 给的也相同；users() 多看节点的一样东西，这里也要加上
     */
    public static function usersKey(Node $node): string
    {
        return implode(':', [NodeService::audience($node), $node->node_speedlimit, (int) NodeSpec::of($node)->hashesPassword()]);
    }

    /**
     * 说不了的协议不列：Xboard-Node 起不来的节点不会再试，列了以后改对配置也不起
     *
     * @param array<Node> $nodes
     *
     * @return list<array{id: int, type: string, name: string}>
     */
    public static function nodes(array $nodes): array
    {
        $list = [];

        foreach ($nodes as $node) {
            $protocol = NodeSpec::of($node)->protocol();

            if ($protocol !== null) {
                $list[] = ['id' => $node->id, 'type' => $protocol, 'name' => $node->name];
            }
        }

        return $list;
    }

    /**
     * @return list<AliveIp>|null 格式不对时为 null
     */
    public static function aliveIps(mixed $data): ?array
    {
        $data = self::byUser($data);

        if ($data === null) {
            return null;
        }

        $ips = [];

        foreach ($data as $user_id => $user_ips) {
            if (! is_array($user_ips)) {
                return null;
            }

            foreach ($user_ips as $ip) {
                if (! is_string($ip)) {
                    return null;
                }

                $ips[] = new AliveIp($user_id, $ip);
            }
        }

        return $ips;
    }

    /**
     * 键是用户 ID；和数据放在一起的鉴权参数去掉
     *
     * @return array<int, mixed>|null
     */
    public static function byUser(mixed $data): ?array
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            return null;
        }

        return array_filter($data, is_int(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * v2node 和 V2bX 把空表当作没有变化，启动时拿到空表会退出：用一个外人算不出凭据的用户顶替，旧用户才会断开
     *
     * @return array{id: int, uuid: string, speed_limit: int, device_limit: int}
     */
    private static function nobody(Node $node, NodeSpec $spec): array
    {
        $secret = hash_hmac('sha256', 'nobody ' . $node->id, $_ENV['muKey'] !== '' ? $_ENV['muKey'] : $node->password);

        return [
            'id' => 0,
            'uuid' => $spec->credential((object) [
                'passwd' => $secret,
                'uuid' => Uuid::uuid5(Uuid::NAMESPACE_OID, $secret)->toString(),
            ]),
            'speed_limit' => 0,
            'device_limit' => 0,
        ];
    }

    /**
     * Xboard-Node 要原来那串，v2node 要拆开的
     *
     * @return array<string, mixed>
     */
    private static function vlessEncryption(NodeSpec $spec): array
    {
        $decryption = $spec->vlessDecryption();

        return $decryption === null ? [] : [
            'decryption' => $decryption['value'],
            'encryption' => $decryption['method'],
            'encryption_settings' => [
                'mode' => $decryption['mode'],
                'ticket' => $decryption['ticket'],
                'server_padding' => $decryption['padding'],
                'private_key' => $decryption['private_key'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function hysteria2(Node $node): array
    {
        $config = Hysteria2::config($node);
        $bandwidth = Hysteria2::nodeBandwidth($node);
        $obfs = $config['obfs'] ?? 'none';

        return [
            'up_mbps' => $bandwidth['up'],
            'down_mbps' => $bandwidth['down'],
            'ignore_client_bandwidth' => $bandwidth['up'] === 0 && $bandwidth['down'] === 0,
            'obfs' => $obfs === 'none' ? '' : $obfs,
            'obfs_password' => $config['obfs_password'] ?? '',
        ];
    }

    /**
     * Xboard-Node 收到就不再用节点上的证书配置，所以站长在面板上配了才给
     *
     * @return array<string, mixed>|null
     */
    private static function certConfig(NodeSpec $spec, string $domain): ?array
    {
        $certificate = $spec->certificate();

        if ($spec->security() !== 'tls' || ($certificate['mode'] === 'file' && $certificate['file'] === '')) {
            return null;
        }

        $dns_env = [];

        foreach (array_filter(explode(',', $certificate['dns_env'])) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            $dns_env[$name] = $value;
        }

        return [
            'cert_mode' => $certificate['mode'],
            'domain' => $domain,
            'cert_file' => $certificate['file'],
            'key_file' => $certificate['key'],
            'dns_provider' => $certificate['dns_provider'],
            'dns_env' => (object) $dns_env,
        ];
    }
}

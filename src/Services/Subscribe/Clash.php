<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\User;
use App\Services\AppProfile;
use App\Services\Node\NodeSpec;
use function array_column;
use function array_filter;
use function array_merge;
use function array_unique;
use function array_values;
use function hash_hmac;
use function in_array;
use function is_array;
use function preg_grep;
use function preg_match;
use function substr;
use function yaml_emit;
use const YAML_UTF8_ENCODING;

final class Clash extends Base
{
    public function getContent($user): string
    {
        $clash_config = AppProfile::get('Clash_Config');
        $clash_group_indexes = AppProfile::get('Clash_Group_Indexes');
        $clash_group_config = AppProfile::get('Clash_Group_Config');
        $nodes = $this->proxies($user);

        if (isset($clash_config['external-controller']) && ($clash_config['secret'] ?? '') === '') {
            $clash_config['secret'] = substr(hash_hmac('sha256', 'clash-controller', $user->uuid), 0, 32);
        }

        $names = array_column($nodes, 'name');

        foreach ($clash_group_config['proxy-groups'] ?? [] as $index => $group) {
            $proxies = $group['proxies'] ?? [];
            $placed = self::placeNodes($proxies, $names);

            if ($placed === null && in_array($index, $clash_group_indexes, true)) {
                $placed = [...$proxies, ...$names];
            }

            if ($placed !== null) {
                $clash_group_config['proxy-groups'][$index]['proxies'] = $placed;
            }
        }

        $clash_nodes = [
            'proxies' => [...$clash_config['proxies'] ?? [], ...$nodes],
        ];

        return yaml_emit(
            array_merge($clash_config, $clash_nodes, $clash_group_config),
            YAML_UTF8_ENCODING
        );
    }

    /**
     * The nodes as the proxies of a Clash profile, which other formats are made from.
     *
     * @return list<array<string, mixed>>
     */
    public function proxies(User $user): array
    {
        $nodes = [];

        foreach ($this->nodes($user) as $node_raw) {
            $spec = NodeSpec::of($node_raw);
            $node_custom_config = $spec->config;

            switch ((int) $node_raw->sort) {
                case 0:
                    $plugin = $node_custom_config['plugin'] ?? '';
                    $plugin_option = $node_custom_config['plugin_option'] ?? null;
                    // Clash 特定配置
                    $udp = $node_custom_config['udp'] ?? true;

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'ss',
                        'server' => $node_raw->server,
                        'port' => (int) $user->port,
                        'password' => $user->passwd,
                        'cipher' => $user->method,
                        'udp' => (bool) $udp,
                        'plugin' => $plugin,
                        'plugin-opts' => $plugin_option,
                    ];

                    break;
                case 1:
                    $ss_2022_port = $spec->clientPort();
                    $method = $spec->ssMethod();
                    $password = $spec->ssClientPassword($user);

                    if ($password === null) {
                        $node = [];
                        break;
                    }

                    // Clash 特定配置
                    $udp = $node_custom_config['udp'] ?? true;
                    $uot = $node_custom_config['uot'] ?? false;

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'ss',
                        'server' => $node_raw->server,
                        'port' => (int) $ss_2022_port,
                        'password' => $password,
                        'cipher' => $method,
                        'udp' => (bool) $udp,
                        'udp_over_tcp' => (bool) $uot,
                    ];

                    break;
                case 2:
                    $tuic_port = $spec->clientPort();
                    $host = $node_custom_config['host'] ?? '';
                    $congestion_control = $node_custom_config['congestion_control'] ?? 'bbr';
                    // Only Clash.Meta core has TUIC support
                    // Tuic V5 Only
                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'tuic',
                        'server' => $node_raw->server,
                        'port' => (int) $tuic_port,
                        'password' => $user->passwd,
                        'uuid' => $user->uuid,
                        'sni' => $host,
                        'congestion-controller' => $congestion_control,
                        'reduce-rtt' => true,
                    ];

                    break;
                case 11:
                    if (Vless::enabled($node_custom_config)) {
                        $client = $this->vlessClient($node_raw, $node_custom_config);
                        if ($client === null) {
                            continue 2;
                        }
                        $node = [
                            'name' => $node_raw->name,
                            'type' => 'vless',
                            'server' => $node_raw->server,
                            'port' => $client['port'],
                            'uuid' => $user->uuid,
                            'network' => $client['network'],
                            'tls' => $client['security'] !== 'none',
                            'udp' => (bool) ($node_custom_config['udp'] ?? true),
                        ];
                        if ($client['flow'] !== '') {
                            $node['flow'] = $client['flow'];
                        }
                        if ($client['encryption'] !== 'none') {
                            $node['encryption'] = $client['encryption'];
                        }
                        if ($client['security'] === 'reality') {
                            $node['servername'] = $client['server_name'];
                            $node['client-fingerprint'] = $client['fingerprint'];
                            $node['reality-opts'] = [
                                'public-key' => $client['public_key'],
                                'short-id' => $client['short_id'],
                            ];
                            // Xray-core 26.9+ REALITY servers require the hybrid key share; older servers reject it.
                            if ($client['x25519mlkem768']) {
                                $node['reality-opts']['support-x25519mlkem768'] = true;
                            }
                        } elseif ($client['security'] === 'tls') {
                            $node['servername'] = $client['server_name'];
                            $node['skip-cert-verify'] = $client['allow_insecure'];

                            if (isset($node_custom_config['fingerprint'])) {
                                $node['client-fingerprint'] = $client['fingerprint'];
                            }
                        }
                        if (in_array($client['network'], ['ws', 'httpupgrade'], true)) {
                            $node['network'] = 'ws';
                            $node['ws-opts'] = self::wsOptions($spec, $client['network'], $node_custom_config['host'] ?? '');
                        } elseif ($client['network'] === 'grpc') {
                            $node['grpc-opts'] = self::grpcOptions($spec);
                        } elseif ($client['network'] === 'xhttp') {
                            $node['xhttp-opts'] = [
                                'host' => $spec->transportHost($node_custom_config['host'] ?? ''),
                                'path' => $node_custom_config['path'] ?? '/',
                                'mode' => $spec->xhttpMode(),
                            ];
                        }
                        break;
                    }

                    $v2_port = $spec->clientPort();
                    $security = $node_custom_config['security'] ?? 'none';
                    $encryption = $node_custom_config['encryption'] ?? 'auto';
                    $network = $node_custom_config['network'] ?? '';
                    $host = $node_custom_config['header']['request']['headers']['Host'][0] ??
                        $node_custom_config['host'] ?? '';
                    $allow_insecure = $node_custom_config['allow_insecure'] ?? false;
                    $tls = $security === 'tls';
                    // Clash 特定配置
                    $udp = $node_custom_config['udp'] ?? true;
                    $ws_opts = $node_custom_config['ws-opts'] ?? $node_custom_config['ws_opts'] ?? null;
                    $h2_opts = $node_custom_config['h2-opts'] ?? $node_custom_config['h2_opts'] ?? null;
                    $http_opts = $node_custom_config['http-opts'] ?? $node_custom_config['http_opts'] ?? null;
                    $grpc_opts = $node_custom_config['grpc-opts'] ?? $node_custom_config['grpc_opts'] ?? null;
                    if ($network === 'ws' || $network === 'httpupgrade') {
                        $ws_opts = self::wsOptions($spec, $network, $host);
                        $network = 'ws';
                    }
                    // TCP 加 HTTP 伪装在 Clash.Meta 内核中叫 http
                    if ($spec->network() === 'tcp' && ($node_custom_config['header']['type'] ?? '') === 'http') {
                        $network = 'http';
                        $http_opts ??= array_filter([
                            'path' => $node_custom_config['header']['request']['path'] ?? [],
                            'headers' => array_filter(['Host' => $node_custom_config['header']['request']['headers']['Host'] ?? []]),
                        ]);
                    }
                    if ($network === 'grpc') {
                        $grpc_opts = self::grpcOptions($spec);
                    }

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'vmess',
                        'server' => $node_raw->server,
                        'port' => (int) $v2_port,
                        'uuid' => $user->uuid,
                        'alterId' => 0,
                        'cipher' => $encryption,
                        'udp' => (bool) $udp,
                        'tls' => $tls,
                        'skip-cert-verify' => (bool) $allow_insecure,
                        'servername' => $host,
                        'network' => $network,
                        'ws-opts' => $ws_opts,
                        'h2-opts' => $h2_opts,
                        'http-opts' => $http_opts,
                        'grpc-opts' => $grpc_opts,
                    ];

                    if (isset($node_custom_config['fingerprint'])) {
                        $node['client-fingerprint'] = $node_custom_config['fingerprint'];
                    }

                    break;
                case 14:
                    $trojan_port = $spec->clientPort();
                    $network = $node_custom_config['header']['type'] ?? $node_custom_config['network'] ?? 'tcp';
                    $host = $spec->host($node_raw, $user) ?? '';
                    $allow_insecure = $node_custom_config['allow_insecure'] ?? false;
                    // Clash 特定配置
                    $udp = $node_custom_config['udp'] ?? true;
                    $ws_opts = $node_custom_config['ws-opts'] ?? $node_custom_config['ws_opts'] ?? null;
                    $grpc_opts = $node_custom_config['grpc-opts'] ?? $node_custom_config['grpc_opts'] ?? null;
                    if ($network === 'ws' || $network === 'httpupgrade') {
                        $ws_opts = self::wsOptions($spec, $network, $host);
                        $network = 'ws';
                    } elseif ($network === 'grpc') {
                        $grpc_opts = self::grpcOptions($spec);
                    }

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'trojan',
                        'server' => $node_raw->server,
                        'sni' => $host,
                        'port' => (int) $trojan_port,
                        'password' => $user->uuid,
                        'network' => $network,
                        'udp' => (bool) $udp,
                        'skip-cert-verify' => (bool) $allow_insecure,
                        'ws-opts' => $ws_opts,
                        'grpc-opts' => $grpc_opts,
                    ];

                    if (isset($node_custom_config['fingerprint'])) {
                        $node['client-fingerprint'] = $node_custom_config['fingerprint'];
                    }

                    break;
                case 15:
                    $hy2 = Hysteria2::config($node_raw);
                    if ($hy2 === null) {
                        $node = [];

                        break;
                    }

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'hysteria2',
                        'server' => $hy2['server'],
                        'port' => $hy2['port'],
                        'password' => $user->uuid,
                        'sni' => $hy2['sni'],
                        'skip-cert-verify' => $hy2['insecure'],
                    ];

                    if ($hy2['obfs'] === 'salamander') {
                        $node['obfs'] = 'salamander';
                        $node['obfs-password'] = $hy2['obfs_password'];
                    }
                    if ($hy2['up'] !== null) {
                        $node['up'] = $hy2['up'];
                    }
                    if ($hy2['down'] !== null) {
                        $node['down'] = $hy2['down'];
                    }
                    if ($hy2['hop_enabled']) {
                        $node['ports'] = $hy2['ports'];
                    }
                    if ($hy2['hop_interval'] !== null) {
                        $node['hop-interval'] = $hy2['hop_interval'];
                    }

                    break;
                case 16:
                    $client = $this->anyTlsClient($node_raw, $user);

                    // mihomo 的 AnyTLS 不支持 REALITY
                    if ($client === null || $client['security'] === 'reality') {
                        $node = [];

                        break;
                    }

                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'anytls',
                        'server' => $node_raw->server,
                        'port' => $client['port'],
                        'password' => $user->uuid,
                        'sni' => $client['server_name'],
                        'skip-cert-verify' => $client['allow_insecure'],
                        'udp' => (bool) ($node_custom_config['udp'] ?? true),
                    ];

                    if (isset($node_custom_config['fingerprint'])) {
                        $node['client-fingerprint'] = $client['fingerprint'];
                    }

                    break;
                case 17:
                    $node = [
                        'name' => $node_raw->name,
                        'type' => 'mieru',
                        'server' => $node_raw->server,
                        'port' => (int) $spec->clientPort(),
                        'transport' => $spec->mieruTransport(),
                        'username' => $user->uuid,
                        'password' => $user->uuid,
                        'udp' => (bool) ($node_custom_config['udp'] ?? true),
                    ];

                    if (($node_custom_config['multiplexing'] ?? '') !== '') {
                        $node['multiplexing'] = $node_custom_config['multiplexing'];
                    }
                    if (($node_custom_config['traffic_pattern'] ?? '') !== '') {
                        $node['traffic-pattern'] = $node_custom_config['traffic_pattern'];
                    }

                    break;
                default:
                    $node = [];
                    break;
            }

            if ($node === []) {
                continue;
            }

            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * HTTPUpgrade 在 Clash.Meta 内核中属于 ws 类型
     *
     * @param string $host the Host header, unless the node says another one
     *
     * @return array<string, mixed>
     */
    private static function wsOptions(NodeSpec $spec, string $network, string $host): array
    {
        $options = $spec->clashOptions('ws') + ['path' => $spec->path()];
        $host = $spec->transportHost($host);

        if ($host !== '') {
            $options['headers'] = (is_array($options['headers'] ?? null) ? $options['headers'] : []) + ['Host' => $host];
        }

        return $options + ($network === 'httpupgrade' ? ['v2ray-http-upgrade' => true] : []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function grpcOptions(NodeSpec $spec): array
    {
        return $spec->clashOptions('grpc') + ['grpc-service-name' => $spec->serviceName()];
    }

    /**
     * @param array<string> $proxies of a group, with {nodes} for all nodes or {nodes:/regex/} for those with such a name
     * @param array<string> $names
     *
     * @return list<string>|null null if it says neither
     */
    private static function placeNodes(array $proxies, array $names): ?array
    {
        $placed = [];
        $is_placed = false;

        foreach ($proxies as $proxy) {
            $pattern = preg_match('/^\{nodes(?::(.+))?\}$/su', $proxy, $match) === 1 ? $match[1] ?? '' : null;
            $is_placed = $is_placed || $pattern !== null;
            $found = match ($pattern) {
                null => [$proxy],
                '' => $names,
                default => preg_grep($pattern, $names) ?: [],
            };
            $placed = [...$placed, ...$found];
        }

        if (! $is_placed) {
            return null;
        }

        // Clash refuses a profile with an empty group.
        return $placed === [] ? ['REJECT'] : array_values(array_unique($placed));
    }
}

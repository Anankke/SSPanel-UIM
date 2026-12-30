<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Models\User;
use App\Services\AppProfile;
use App\Services\Node\NodeSpec;
use function array_column;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function array_walk_recursive;
use function explode;
use function in_array;
use function is_array;
use function is_float;
use function json_encode;
use function max;
use function preg_replace;
use function str_contains;
use function str_replace;

final class SingBox extends Base
{
    private const NO_NODE = '没有符合的节点';
    private const NOT_NODES = ['selector', 'urltest', 'direct', 'block', 'dns'];
    private const DETOURS = ['detour', 'download_detour', 'external_ui_download_detour'];

    public function getContent($user): string
    {
        $nodes = [];
        $singbox_config = AppProfile::get('SingBox_Config');
        $nodes_raw = $this->nodes($user);

        foreach ($nodes_raw as $index => $node_raw) {
            $spec = NodeSpec::of($node_raw);
            $node_custom_config = $spec->config;

            switch ((int) $node_raw->sort) {
                case 0:
                    $plugin = $spec->ssPlugin()->singBox();

                    if ($plugin === null) {
                        $node = [];

                        break;
                    }

                    $node = [
                        'type' => 'shadowsocks',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => (int) $user->port,
                        'method' => $user->method,
                        'password' => $user->passwd,
                    ] + ($plugin[0] === '' ? [] : ['plugin' => $plugin[0], 'plugin_opts' => $plugin[1]]);

                    break;
                case 1:
                    $ss_2022_port = $spec->clientPort();
                    $method = $spec->ssMethod();
                    $password = $spec->ssClientPassword($user);
                    $uot = $node_custom_config['uot'] ?? false;

                    if ($password === null) {
                        $node = [];
                        break;
                    }

                    $node = [
                        'type' => 'shadowsocks',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => (int) $ss_2022_port,
                        'method' => $method,
                        'password' => $password,
                        'udp_over_tcp' => (bool) $uot,
                    ];

                    break;
                case 2:
                    $tuic_port = $spec->clientPort();
                    $host = $node_custom_config['host'] ?? '';
                    $allow_insecure = $node_custom_config['allow_insecure'] ?? false;

                    $node = [
                        'type' => 'tuic',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => (int) $tuic_port,
                        'uuid' => $user->uuid,
                        'password' => $spec->tuicPassword($user),
                        'congestion_control' => $spec->tuicCongestionControl(),
                        'udp_relay_mode' => $spec->tuicUdpRelayMode(),
                        'zero_rtt_handshake' => $spec->tuicZeroRtt(),
                        'tls' => [
                            'enabled' => true,
                            'server_name' => $host,
                            'insecure' => (bool) $allow_insecure,
                            // 不写 sing-box 就不带，服务端会拒绝握手
                            'alpn' => ['h3'],
                        ],
                    ];

                    $node['tls'] = array_filter($node['tls']);

                    break;
                case 11:
                    if (Vless::enabled($node_custom_config)) {
                        $client = $this->vlessClient($node_raw, $node_custom_config);
                        if ($client === null) {
                            continue 2;
                        }
                        // Official sing-box has no XHTTP transport and no VLESS encryption; omit rather than emit an invalid outbound.
                        if ($client['network'] === 'xhttp' || $client['encryption'] !== 'none') {
                            $node = [];
                            break;
                        }
                        $node = [
                            'type' => 'vless',
                            'tag' => $node_raw->name,
                            'server' => $node_raw->server,
                            'server_port' => $client['port'],
                            'uuid' => $user->uuid,
                        ];
                        if ($client['flow'] !== '') {
                            $node['flow'] = $client['flow'];
                        }
                        if ($client['security'] !== 'none') {
                            $node['tls'] = self::tls($client, $node_custom_config);
                        }
                        if ($client['network'] !== 'tcp') {
                            $node['transport'] = self::transport($spec, $node_custom_config['host'] ?? '');
                        }
                        break;
                    }

                    $v2_port = $spec->clientPort();
                    $host = $node_custom_config['header']['request']['headers']['Host'][0] ??
                        $node_custom_config['host'] ?? '';
                    $utls = $node_custom_config['utls'] ?? isset($node_custom_config['fingerprint']);
                    $encryption = $node_custom_config['encryption'] ?? 'auto';

                    // 有 TLS 时 sing-box 把 auto 换成 zero，Xray 26.9 起不认 zero
                    if ($encryption === 'auto' && $spec->security() === 'tls') {
                        $encryption = 'aes-128-gcm';
                    }

                    $node = [
                        'type' => 'vmess',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => (int) $v2_port,
                        'uuid' => $user->uuid,
                        'security' => $encryption,
                        'alter_id' => 0,
                        'tls' => [
                            'enabled' => true,
                            'server_name' => $host,
                            'insecure' => (bool) ($node_custom_config['allow_insecure'] ?? false),
                            'utls' => [
                                'enabled' => $utls,
                                'fingerprint' => $node_custom_config['fingerprint'] ?? 'chrome',
                            ],
                        ],
                        'packet_encoding' => 'xudp',
                        'global_padding' => true,
                        'authenticated_length' => true,
                        'transport' => self::transport($spec, $host),
                    ];

                    $node['tls'] = array_filter($node['tls']);
                    if ($spec->security() !== 'tls') {
                        unset($node['tls']);
                    }

                    break;
                case 14:
                    $trojan_port = $spec->clientPort();
                    $host = $spec->host($node_raw, $user) ?? '';
                    $allow_insecure = $node_custom_config['allow_insecure'] ?? '0';

                    $node = [
                        'type' => 'trojan',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => (int) $trojan_port,
                        'password' => $user->uuid,
                        'tls' => [
                            'enabled' => true,
                            'server_name' => $host,
                            'insecure' => (bool) $allow_insecure,
                        ],
                        'transport' => self::transport($spec, $host),
                    ];

                    $node['tls'] = array_filter($node['tls']);

                    if (isset($node_custom_config['fingerprint'])) {
                        $node['tls']['utls'] = ['enabled' => true, 'fingerprint' => $node_custom_config['fingerprint']];
                    }

                    break;
                case 15:
                    $hy2 = Hysteria2::config($node_raw);
                    if ($hy2 === null) {
                        $node = [];

                        break;
                    }

                    $node = [
                        'type' => 'hysteria2',
                        'tag' => $node_raw->name,
                        'server' => $hy2['server'],
                        'server_port' => $hy2['port'],
                        'password' => $user->uuid,
                        'tls' => [
                            'enabled' => true,
                            'server_name' => $hy2['sni'],
                            'insecure' => $hy2['insecure'],
                        ],
                    ];

                    if ($hy2['obfs'] === 'salamander') {
                        $node['obfs'] = [
                            'type' => 'salamander',
                            'password' => $hy2['obfs_password'],
                        ];
                    }
                    if ($hy2['up_mbps'] !== null) {
                        $node['up_mbps'] = $hy2['up_mbps'];
                    }
                    if ($hy2['down_mbps'] !== null) {
                        $node['down_mbps'] = $hy2['down_mbps'];
                    }
                    $ranges = SingBoxTemplate::isBefore('1.11') ? [] : self::portRanges($hy2['ports']);

                    if ($ranges !== []) {
                        unset($node['server_port']);
                        $node['server_ports'] = $ranges;
                    }
                    if ($hy2['hop_interval'] !== null && ! SingBoxTemplate::isBefore('1.11')) {
                        $node['hop_interval'] = $hy2['hop_interval'] . 's';
                    }

                    break;
                case 16:
                    $client = SingBoxTemplate::isBefore('1.12') ? null : $this->anyTlsClient($node_raw, $user);
                    $node = $client === null ? [] : [
                        'type' => 'anytls',
                        'tag' => $node_raw->name,
                        'server' => $node_raw->server,
                        'server_port' => $client['port'],
                        'password' => $user->uuid,
                        'tls' => self::tls($client, $node_custom_config),
                    ];

                    break;
                default:
                    $node = [];
                    break;
            }

            if ($node === []) {
                continue;
            }

            $nodes[$index] = $node;
        }

        $own = array_filter(
            $singbox_config['outbounds'],
            static fn (array $outbound): bool => ! in_array($outbound['type'] ?? '', self::NOT_NODES, true)
        );

        if ($this->askedByLink()->hasNone($nodes, [...$own, ...$singbox_config['endpoints'] ?? []])) {
            return '';
        }

        $left_out = array_diff(
            $this->askedByLink()->leftOut($user, $nodes_raw),
            array_column($singbox_config['outbounds'], 'tag')
        );
        $blocks = [];

        foreach ($left_out === [] ? [] : array_keys($singbox_config) as $section) {
            $keys = [...self::DETOURS, ...$section === 'route' ? ['outbound', 'final'] : []];

            // Inbounds have detours too, to each other.
            if ($section === 'inbounds' || ! is_array($singbox_config[$section])) {
                continue;
            }

            array_walk_recursive($singbox_config[$section], static function (mixed &$value, int|string $key) use ($keys, $left_out, &$blocks): void {
                if (in_array($key, $keys, true) && in_array($value, $left_out, true)) {
                    $value = self::NO_NODE;
                    $blocks = [self::NO_NODE];
                }
            });
        }

        $names = array_map(static fn (array $node): string => $node['tag'], $nodes);
        $singbox_config['outbounds'] = [...$this->fillGroups($user, $singbox_config['outbounds'], $names, $left_out, $blocks), ...$nodes];
        $singbox_config['experimental']['cache_file']['cache_id'] = Config::obtain('appName');

        return json_encode($singbox_config);
    }

    /**
     * A template that does not say where the nodes go has them in its first two groups.
     *
     * @param list<array<string, mixed>> $outbounds
     * @param array<int, string> $names
     * @param array<string> $left_out
     * @param list<string> $blocks
     *
     * @return list<array<string, mixed>>
     */
    private function fillGroups(User $user, array $outbounds, array $names, array $left_out, array $blocks): array
    {
        $placed = array_filter(
            array_map(fn (array $outbound): ?array => $this->placeNodes($user, $outbound['outbounds'] ?? [], $names), $outbounds),
            static fn (?array $members): bool => $members !== null
        );

        if ($placed === []) {
            foreach ([0, 1] as $index) {
                $placed[$index] = [...$outbounds[$index]['outbounds'] ?? [], ...$names];
            }
        }

        foreach ($outbounds as $index => $outbound) {
            $members = $placed[$index] ?? $outbound['outbounds'] ?? [];

            if (array_intersect($members, $left_out) !== []) {
                $placed[$index] = array_values(array_diff($members, $left_out));
            }

            if (in_array($outbound['default'] ?? null, $left_out, true)) {
                unset($outbounds[$index]['default']);
            }
        }

        foreach ($placed as $index => $members) {
            if ($members === []) {
                // sing-box refuses a profile with an empty group.
                $limits = array_filter(array_map(self::rateLimit(...), $outbounds[$index]['outbounds'] ?? []), is_float(...));
                $members = $limits === []
                    ? [self::NO_NODE]
                    : array_values(array_unique(array_map(static fn (float $limit): string => '没有 ' . max($limit, 0) . 'x 以内的节点', $limits)));
                $blocks = [...$blocks, ...$members];
            }

            $outbounds[$index]['outbounds'] = $members;
        }

        return [
            ...$outbounds,
            ...array_map(static fn (string $tag): array => ['type' => 'block', 'tag' => $tag], array_values(array_unique($blocks))),
        ];
    }

    /**
     * @return list<string>
     */
    private static function portRanges(string $ports): array
    {
        $ranges = array_filter(explode(',', str_replace('-', ':', (string) preg_replace('/\s+/', '', $ports))));

        return array_values(array_map(
            static fn (string $range): string => str_contains($range, ':') ? $range : $range . ':' . $range,
            $ranges
        ));
    }

    /**
     * @param string $host the Host header, unless the node says another one
     *
     * @return array<string, mixed>
     */
    private static function transport(NodeSpec $spec, string $host): array
    {
        $config = $spec->config;
        $network = $spec->network();
        $headers = $config['header']['request']['headers'] ?? [];
        $host = $spec->transportHost($host);

        return array_filter(match ($network) {
            'tcp' => [],
            'ws' => [
                'type' => $network,
                'path' => $spec->path(),
                'headers' => $headers + array_filter(['Host' => $host]),
                'max_early_data' => (int) ($config['max_early_data'] ?? 0),
                'early_data_header_name' => $config['early_data_header_name'] ?? '',
            ],
            'httpupgrade' => ['type' => $network, 'host' => $host, 'path' => $spec->path(), 'headers' => $headers],
            'grpc' => ['type' => $network, 'service_name' => $spec->serviceName()],
            default => [
                'type' => $network,
                'path' => $config['header']['request']['path'][0] ?? $config['path'] ?? '',
                'method' => $config['method'] ?? '',
                'headers' => $headers,
            ],
        });
    }

    private static function tls(array $client, array $custom_config): array
    {
        $tls = ['enabled' => true, 'server_name' => $client['server_name']];
        $utls = ['utls' => ['enabled' => true, 'fingerprint' => $client['fingerprint']]];

        if ($client['security'] !== 'reality') {
            return [...$tls, 'insecure' => $client['allow_insecure'], ...isset($custom_config['fingerprint']) ? $utls : []];
        }

        return [
            ...$tls,
            ...$utls,
            'reality' => [
                'enabled' => true,
                'public_key' => $client['public_key'],
                'short_id' => $client['short_id'],
            ],
        ];
    }
}

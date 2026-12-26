<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Services\Node\NodeSpec;
use function http_build_query;
use function rawurlencode;
use const PHP_EOL;
use const PHP_QUERY_RFC3986;

final class Hysteria2 extends Base
{
    public function getContent($user): string
    {
        $links = '';

        foreach ($this->nodes($user) as $node) {
            if ((int) $node->sort !== 15) {
                continue;
            }

            $uri = self::buildUri($node, $user);
            if ($uri !== null) {
                $links .= $uri . PHP_EOL;
            }
        }

        return $links;
    }

    public static function config($node): ?array
    {
        $spec = NodeSpec::of($node);
        $custom = $spec->config;
        if (! is_array($custom['hysteria2'] ?? null)) {
            return null;
        }

        $hysteria = $custom['hysteria2'];
        $finalMask = $hysteria['finalmask'] ?? [];
        $quic = $finalMask['quicParams'] ?? [];
        $udpMasks = $finalMask['udp'] ?? [];
        $nativeHop = null;
        $obfs = 'none';
        $obfsPassword = '';

        foreach ($udpMasks as $mask) {
            if (($mask['type'] ?? '') === 'udphop') {
                $nativeHop = $mask['settings'] ?? [];
            }
            if ($obfs === 'none' && ($mask['type'] ?? '') === 'salamander') {
                $obfs = 'salamander';
                $obfsPassword = (string) ($mask['settings']['password'] ?? '');
            }
        }

        $hop = self::portHopping($custom);
        if ($hop !== null) {
            $hopEnabled = ($hop['enabled'] ?? false) === true;
            $hopSource = $hop;
            $hopPorts = $hop['ports'] ?? '';
        } else {
            $hopEnabled = $nativeHop !== null;
            $hopSource = $nativeHop;
            $hopPorts = $nativeHop['remotePorts'] ?? '';
        }
        if (is_array($hopPorts)) {
            $hopPorts = implode(',', $hopPorts);
        }

        return [
            'server' => $node->server,
            'port' => (int) $spec->clientPort(),
            'sni' => (string) ($custom['host'] ?? $node->server),
            'insecure' => filter_var($custom['allow_insecure'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'obfs' => $obfs,
            'obfs_password' => $obfsPassword,
            'up' => $quic['brutalUp'] ?? null,
            'down' => $quic['brutalDown'] ?? null,
            'up_mbps' => self::bandwidthMbps($quic['brutalUp'] ?? null),
            'down_mbps' => self::bandwidthMbps($quic['brutalDown'] ?? null),
            'hop_enabled' => $hopEnabled,
            'ports' => $hopEnabled ? (string) $hopPorts : '',
            'hop_interval' => $hopEnabled ? self::intervalSeconds($hopSource['interval'] ?? null) : null,
        ];
    }

    /**
     * 节点固定用的收发速率，Mbps，0 为由拥塞控制决定。写了 bbr 或 reno 时带宽只给客户端看；
     * 只有下行时节点没有可用的发送速率，也算 0。写了 nodeBandwidth 就用它，客户端看不到
     *
     * @return array{up: int, down: int}
     */
    public static function nodeBandwidth(object $node): array
    {
        $hysteria = NodeSpec::of($node)->config['hysteria2'] ?? [];

        if (isset($hysteria['nodeBandwidth'])) {
            return ['up' => (int) $hysteria['nodeBandwidth']['up'], 'down' => (int) $hysteria['nodeBandwidth']['down']];
        }

        $congestion = $hysteria['finalmask']['quicParams']['congestion'] ?? '';
        $config = in_array($congestion, ['bbr', 'reno'], true) ? null : self::config($node);
        $up = (int) ($config['up_mbps'] ?? 0);

        return ['up' => $up, 'down' => $up === 0 ? 0 : (int) ($config['down_mbps'] ?? 0)];
    }

    /** Select one whole deployment object by priority, without merging lower-level ones. */
    public static function portHopping(array $custom): mixed
    {
        return $custom['portHopping'] ?? $custom['hysteria2']['portHopping']
            ?? $custom['hysteria2']['finalmask']['quicParams']['udpHop'] ?? null;
    }

    public static function buildUri($node, $user): ?string
    {
        $config = self::config($node);
        if ($config === null) {
            return null;
        }

        $query = ['sni' => $config['sni']];

        if ($config['insecure']) {
            $query['insecure'] = '1';
        }
        if ($config['obfs'] === 'salamander') {
            $query['obfs'] = 'salamander';
            $query['obfs-password'] = $config['obfs_password'];
        }
        if ($config['hop_enabled']) {
            $query['mport'] = $config['ports'];
        }

        return 'hysteria2://' . rawurlencode($user->uuid) . '@' . self::formatHost($config['server']) . ':' . $config['port']
            . '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($node->name);
    }

    public static function formatHost(string $host): string
    {
        return str_contains($host, ':') && $host[0] !== '[' ? '[' . $host . ']' : $host;
    }

    public static function bandwidthMbps(mixed $bandwidth): ?float
    {
        if ($bandwidth === null || $bandwidth === '') {
            return null;
        }
        if (is_int($bandwidth) || is_float($bandwidth)) {
            return (float) $bandwidth / 1000000;
        }
        if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)\s*([kmgt]?)b(?:ps)?\s*$/i', (string) $bandwidth, $match) !== 1) {
            return null;
        }
        $multiplier = match (strtolower($match[2])) {
            'k' => 1 / 1024,
            'm' => 1,
            'g' => 1024,
            't' => 1024 * 1024,
            default => 1 / (1024 * 1024),
        };

        return (float) $match[1] * $multiplier;
    }

    private static function intervalSeconds(mixed $interval): int|float|null
    {
        if (is_array($interval)) {
            $interval = $interval['from'] ?? $interval['to'] ?? null;
        }

        return is_numeric($interval) ? (float) $interval : null;
    }
}

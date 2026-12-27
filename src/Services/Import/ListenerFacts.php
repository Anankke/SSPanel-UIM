<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\Node\NodeSpec;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_map;
use function implode;
use function is_array;
use function json_encode;
use function ksort;
use function strtolower;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * What a back end learns about its node from an answer to UniProxy/config or v2/server/config, in one form for both sites.
 */
final class ListenerFacts
{
    private const REALITY = 2;

    // Left out: security, the cipher of VMess clients. It is compared where they get it.
    private const NAMED_SETTINGS = ['path', 'headers', 'host', 'header', 'serviceName', 'security'];
    // Only Xboard gives them.
    private const PASSED_ON = ['多路复用' => 'multiplex', '自定义出口' => 'custom_outbounds', '自定义路由' => 'custom_routes', '证书设置' => 'cert_config'];

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, bool|int|string>
     */
    public static function of(OldNode $node, array $answer): array
    {
        $protocol = (string) (new NodeSpec($node->custom_config, $node->sort))->protocol();
        $tls = $answer['tlsSettings'] ?? $answer['tls_settings'] ?? [];
        $security = (int) ($answer['tls'] ?? 1);

        return [
            '监听端口' => (int) ($answer['server_port'] ?? 0),
            ...$node->protocol === 'v2node' ? [
                '监听地址' => self::filled($answer, 'listen_ip', '0.0.0.0'),
                '协议' => (string) ($answer['protocol'] ?? ''),
            ] : [],
            ...match ($protocol) {
                'shadowsocks' => ['加密方式' => (string) ($answer['cipher'] ?? ''), '服务端密钥' => (string) ($answer['server_key'] ?? '')],
                'vmess' => ['TLS' => $security, ...self::transport($answer)],
                'vless' => [
                    'TLS' => $security,
                    ...self::transport($answer),
                    '流控' => (string) ($answer['flow'] ?? ''),
                    '加密' => self::encryption($answer),
                ],
                'trojan' => self::transport($answer),
                'hysteria2' => [
                    '上行' => (int) ($answer['up_mbps'] ?? 0),
                    '下行' => (int) ($answer['down_mbps'] ?? 0),
                    // Xboard does not say, and its back end does not ask.
                    '不看客户端报的带宽' => (bool) ($answer['ignore_client_bandwidth'] ?? ($answer['up_mbps'] ?? 0) + ($answer['down_mbps'] ?? 0) === 0),
                    '混淆' => (string) ($answer['obfs'] ?? ''),
                    '混淆口令' => ($answer['obfs'] ?? '') === '' ? '' : (string) ($answer['obfs-password'] ?? $answer['obfs_password'] ?? ''),
                ],
                'tuic' => ['拥塞控制' => self::filled($answer, 'congestion_control', 'cubic'), '0-RTT' => (bool) ($answer['zero_rtt_handshake'] ?? false)],
                'anytls' => ['填充规则' => self::text($answer['padding_scheme'] ?? [])],
                'mieru' => ['传输' => (string) ($answer['transport'] ?? ''), '流量特征' => (string) ($answer['traffic_pattern'] ?? '')],
                default => [],
            },
            ...$protocol !== 'shadowsocks' && $security === self::REALITY ? self::reality($tls) : [],
            ...$node->protocol === 'v2node' && $protocol !== 'shadowsocks' && $security === 1 ? self::certificate($node, $tls) : [],
            ...$node->protocol !== 'v2node' && isset(['trojan' => 1, 'hysteria2' => 1, 'tuic' => 1, 'anytls' => 1][$protocol])
                ? ['证书的名字' => self::filled($answer, 'server_name', $node->server)]
                : [],
            ...array_map(static fn (string $key): string => self::text($answer[$key] ?? null), self::PASSED_ON),
        ];
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return array<string, string>
     */
    private static function transport(array $answer): array
    {
        $network = strtolower(self::filled($answer, 'network', 'tcp'));
        $settings = $answer['networkSettings'] ?? $answer['network_settings'] ?? [];
        $others = array_diff_key($settings, array_flip(self::NAMED_SETTINGS));

        if (($others['mode'] ?? '') === 'auto') {
            unset($others['mode']);
        }

        return [
            '传输' => $network,
            '路径' => isset(['ws' => 1, 'httpupgrade' => 1, 'xhttp' => 1][$network]) ? self::filled($settings, 'path', '/') : '',
            '只收的 Host' => (string) ($settings['headers']['Host'] ?? $settings['host'] ?? ''),
            'gRPC 服务名' => (string) ($settings['serviceName'] ?? ''),
            'HTTP 伪装' => ($settings['header']['type'] ?? '') === 'http' ? self::text($settings['header']) : '',
            '其他传输设置' => self::text($others),
        ];
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function encryption(array $answer): string
    {
        $settings = $answer['encryption_settings'] ?? [];

        // Xboard gives it whole.
        if (($answer['encryption'] ?? '') === '' || $settings === []) {
            return (string) ($answer['decryption'] ?? '');
        }

        return implode('.', array_filter([
            $answer['encryption'],
            $settings['mode'] ?? 'native',
            $settings['ticket'] ?? '0s',
            $settings['server_padding'] ?? '',
            $settings['private_key'] ?? '',
        ], static fn (?string $part): bool => ($part ?? '') !== ''));
    }

    /**
     * @param array<string, mixed> $tls
     *
     * @return array<string, int|string>
     */
    private static function reality(array $tls): array
    {
        $names = $tls['server_names'] ?? [$tls['server_name'] ?? ''];

        return [
            'REALITY 的名字' => self::text($names),
            'REALITY 回落目标' => self::filled($tls, 'dest', $names[0] ?? '') . ':' . ($tls['server_port'] ?? 443),
            'REALITY 私钥' => (string) ($tls['private_key'] ?? ''),
            'REALITY 短编号' => self::text($tls['short_ids'] ?? [$tls['short_id'] ?? '']),
            'REALITY 的 PROXY protocol' => (int) ($tls['xver'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $tls
     *
     * @return array<string, string>
     */
    private static function certificate(OldNode $node, array $tls): array
    {
        return [
            '证书的名字' => self::filled($tls, 'server_name', $node->server),
            '证书来源' => self::filled($tls, 'cert_mode', 'none'),
            '证书文件' => (string) ($tls['cert_file'] ?? ''),
            '私钥文件' => (string) ($tls['key_file'] ?? ''),
            '证书的 DNS 服务商' => (string) ($tls['provider'] ?? ''),
            '证书的 DNS 环境变量' => (string) ($tls['dns_env'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $from
     */
    private static function filled(array $from, string $key, string $default): string
    {
        $value = (string) ($from[$key] ?? '');

        return $value === '' ? $default : $value;
    }

    private static function text(mixed $value): string
    {
        return $value === null || $value === [] ? '' : (string) json_encode(self::sorted($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        ksort($value);

        return array_map(self::sorted(...), $value);
    }
}

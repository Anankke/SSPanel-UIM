<?php

declare(strict_types=1);

namespace App\Services\Import;

use function explode;
use function in_array;
use function is_array;
use function str_starts_with;

/**
 * What a client learns about a node from a proxy of a Clash subscription, in one form for both sites.
 */
final class ProxyFacts
{
    private const ALWAYS_TLS = ['trojan', 'hysteria2', 'tuic', 'anytls'];

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, bool|int|string>
     */
    public static function of(array $proxy): array
    {
        $type = (string) ($proxy['type'] ?? '');
        $server = (string) ($proxy['server'] ?? '');
        $password = (string) ($proxy['uuid'] ?? $proxy['password'] ?? '');
        [$server_key, $user_key] = self::isSs2022($proxy) ? [...explode(':', $password, 2), ''] : ['', $password];
        $transport = self::transport($proxy);

        return [
            '协议' => $type,
            '地址' => $server,
            '端口' => (int) ($proxy['port'] ?? 0),
            '端口跳跃' => (string) ($proxy['ports'] ?? ''),
            '凭据' => $user_key,
            '服务端密钥' => $server_key,
            // Xboard gives one to VLESS, which has none.
            '加密方式' => $type === 'vless' ? '' : (string) ($proxy['cipher'] ?? ''),
            '插件' => (string) ($proxy['plugin'] ?? ''),
            ...$transport,
            ...self::tls($proxy, $type, $transport['Host'] ?: $server, $server),
            '流控' => (string) ($proxy['flow'] ?? ''),
            'VLESS 加密' => ($proxy['encryption'] ?? 'none') === 'none' ? '' : (string) $proxy['encryption'],
            '混淆' => (string) ($proxy['obfs'] ?? ''),
            '混淆口令' => (string) ($proxy['obfs-password'] ?? ''),
            'Mieru 传输' => (string) ($proxy['transport'] ?? ''),
            ...$type === 'tuic' ? [
                'TUIC 口令' => (string) ($proxy['password'] ?? ''),
                '拥塞控制' => (string) ($proxy['congestion-controller'] ?? 'cubic'),
                'UDP 转发方式' => (string) ($proxy['udp-relay-mode'] ?? 'native'),
            ] : [],
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     */
    public static function isSs2022(array $proxy): bool
    {
        return str_starts_with((string) ($proxy['cipher'] ?? ''), '2022-');
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array{传输: string, 路径: string, Host: string, 'gRPC 服务名': string, 'xhttp 模式': string}
     */
    private static function transport(array $proxy): array
    {
        $network = self::first($proxy['network'] ?? 'tcp');
        $options = $proxy[$network . '-opts'] ?? [];
        $is_upgrade = $options['v2ray-http-upgrade'] ?? false;
        $path = self::first($options['path'] ?? '');

        return [
            '传输' => $is_upgrade ? 'httpupgrade' : $network,
            '路径' => $path === '' && in_array($network, ['ws', 'http', 'xhttp'], true) ? '/' : $path,
            'Host' => self::first($options['headers']['Host'] ?? $options['host'] ?? ''),
            'gRPC 服务名' => (string) ($options['grpc-service-name'] ?? ''),
            'xhttp 模式' => $network === 'xhttp' ? $options['mode'] ?? 'auto' : '',
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     * @param string $host what mihomo takes for the name of a VMess or VLESS server that has none
     *
     * @return array<string, bool|string>
     */
    private static function tls(array $proxy, string $type, string $host, string $server): array
    {
        $always = in_array($type, self::ALWAYS_TLS, true);

        if (! $always && ($proxy['tls'] ?? false) !== true) {
            return ['TLS' => false];
        }

        $reality = $proxy['reality-opts'] ?? [];
        $name = (string) ($proxy['servername'] ?? $proxy['sni'] ?? '');
        $fallback = $always ? $server : $host;

        return [
            'TLS' => true,
            'TLS 名字' => $name === '' ? $fallback : $name,
            // REALITY has no certificate to check.
            '不校验证书' => $reality === [] && ($proxy['skip-cert-verify'] ?? false),
            '证书指纹' => (string) ($proxy['fingerprint'] ?? ''),
            'TLS 指纹' => (string) ($proxy['client-fingerprint'] ?? ''),
            'REALITY 公钥' => (string) ($reality['public-key'] ?? ''),
            'REALITY 短编号' => (string) ($reality['short-id'] ?? ''),
            'REALITY 的 X25519MLKEM768' => (bool) ($reality['support-x25519mlkem768'] ?? false),
        ];
    }

    /**
     * Some options may be a list of one.
     */
    private static function first(mixed $value): string
    {
        return (string) (is_array($value) ? $value[0] ?? '' : $value);
    }
}

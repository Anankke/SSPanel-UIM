<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\User;
use function implode;
use function in_array;
use function is_bool;
use function is_int;
use function ltrim;
use function preg_match;
use function preg_replace;
use function str_contains;

/**
 * @phpstan-type Node array<int|string, bool|int|string>
 */
final class Loon extends Base
{
    private const SS_METHODS = [
        '2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm', 'aes-128-gcm', 'aes-192-gcm', 'aes-256-gcm',
        'chacha20-ietf-poly1305', 'xchacha20-ietf-poly1305', 'rc4', 'rc4-md5', 'aes-128-cfb', 'aes-192-cfb', 'aes-256-cfb',
        'aes-128-ctr', 'aes-192-ctr', 'aes-256-ctr', 'bf-cfb', 'camellia-128-cfb', 'camellia-192-cfb', 'camellia-256-cfb',
        'cast5-cfb', 'des-cfb', 'idea-cfb', 'rc2-cfb', 'seed-cfb', 'salsa20', 'chacha20', 'chacha20-ietf',
    ];

    /**
     * @param User $user
     */
    public function getContent($user): string
    {
        $nodes = $this->nodes($user);

        if (! Client::readsLoon()) {
            return (new Links($nodes))->getContent($user);
        }

        $lines = '';

        foreach ((new Clash($nodes))->proxies($user) as $proxy) {
            $node = Client::reads('loon', $proxy) ? self::node($proxy) : null;

            if ($node !== null) {
                $lines .= SurgeProfile::name($proxy['name']) . ' = '
                    . self::render([...$node, 'udp' => (bool) ($proxy['udp'] ?? true)]) . "\r\n";
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Node|null
     */
    private static function node(array $proxy): ?array
    {
        $address = [$proxy['server'], $proxy['port']];

        return match ($proxy['type']) {
            'ss' => self::ss($proxy, $address),
            // With "auto" some send no encryption over TLS, which Xray refuses from 26.9 on.
            'vmess' => self::overTransport($proxy, ['VMess', ...$address, 'aes-128-gcm', self::quote($proxy['uuid'])], ['alterId' => '0']),
            'vless' => self::overTransport($proxy, ['VLESS', ...$address, self::quote($proxy['uuid'])], [
                'flow' => $proxy['flow'] ?? '',
                ...self::encryption($proxy['encryption'] ?? ''),
            ]),
            'trojan' => self::trojan($proxy, $address),
            'hysteria2' => str_contains($proxy['obfs-password'] ?? '', '"') ? null : [
                'Hysteria2',
                ...$address,
                self::quote($proxy['password']),
                ...self::tls($proxy),
                'salamander-password' => $proxy['obfs-password'] ?? '',
                'server-ports' => (string) preg_replace('/\s+/', '', $proxy['ports'] ?? ''),
                'hop-interval' => (int) ($proxy['hop-interval'] ?? 0) ?: '',
                'download-bandwidth' => (int) Hysteria2::bandwidthMbps($proxy['down'] ?? null) ?: '',
            ],
            'anytls' => ['AnyTLS', ...$address, self::quote($proxy['password']), ...self::tls($proxy)],
            'mieru' => $proxy['transport'] === 'TCP' ? [
                'Mieru',
                Hysteria2::formatHost($proxy['server']),
                $proxy['port'],
                self::quote($proxy['username']),
                self::quote($proxy['password']),
                'traffic-pattern' => isset($proxy['traffic-pattern']) ? self::quote($proxy['traffic-pattern']) : '',
            ] : null,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $proxy
     * @param Node $address
     *
     * @return Node|null
     */
    private static function ss(array $proxy, array $address): ?array
    {
        $has_plugin = ($proxy['plugin'] ?? '') !== '';
        $obfs = $has_plugin && $proxy['plugin'] === 'obfs' ? $proxy['plugin-opts'] : [];

        return $has_plugin && ! isset($obfs['mode']) || ! in_array($proxy['cipher'], self::SS_METHODS, true) ? null : [
            'Shadowsocks',
            ...$address,
            $proxy['cipher'],
            self::quote($proxy['password']),
            'obfs-name' => $obfs['mode'] ?? '',
            'obfs-host' => $obfs['host'] ?? '',
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     * @param Node $address
     *
     * @return Node|null
     */
    private static function trojan(array $proxy, array $address): ?array
    {
        $transport = self::transport($proxy);

        return $transport === null ? null : [
            'Trojan',
            ...$address,
            self::quote($proxy['password']),
            ...$transport === ['transport' => 'tcp'] ? [] : $transport,
            ...self::tls($proxy),
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     * @param Node $start
     * @param Node $parameters
     *
     * @return Node|null
     */
    private static function overTransport(array $proxy, array $start, array $parameters): ?array
    {
        $transport = self::transport($proxy);

        return $transport === null ? null : [
            ...$start,
            'transport' => $transport['transport'],
            ...$parameters,
            ...$transport,
            'over-tls' => $proxy['tls'],
            ...$proxy['tls'] ? self::tls($proxy) : [],
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, string>|null
     */
    private static function transport(array $proxy): ?array
    {
        $network = $proxy['network'] ?? '';
        $ws = $proxy['ws-opts'] ?? [];
        $http = $proxy['http-opts'] ?? [];
        $xhttp = $proxy['xhttp-opts'] ?? null;

        return match (true) {
            $network === '' || $network === 'tcp' => ['transport' => 'tcp'],
            $network === 'ws' && ! ($ws['v2ray-http-upgrade'] ?? false) => [
                'transport' => 'ws',
                'path' => $ws['path'] ?? '/',
                'host' => $ws['headers']['Host'] ?? '',
            ],
            $network === 'http' && $proxy['type'] === 'vmess' => [
                'transport' => 'http',
                'path' => $http['path'][0] ?? '/',
                'host' => $http['headers']['Host'][0] ?? '',
            ],
            $network === 'grpc' => ['transport' => 'grpc', 'grpc-service-name' => $proxy['grpc-opts']['grpc-service-name']],
            $network === 'xhttp' && $xhttp !== null => [
                'transport' => 'xhttp',
                'path' => $xhttp['path'],
                'host' => $xhttp['host'],
                'xhttp-mode' => $xhttp['mode'],
            ],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return Node
     */
    private static function tls(array $proxy): array
    {
        $reality = $proxy['reality-opts'] ?? null;

        return [
            'sni' => $proxy['servername'] ?? $proxy['sni'] ?? '',
            ...$reality === null
                ? ['skip-cert-verify' => ($proxy['skip-cert-verify'] ?? false) === true ? true : '']
                : [
                    'public-key' => self::quote($reality['public-key']),
                    'short-id' => $reality['short-id'],
                    // Its default handshake for REALITY has no X25519MLKEM768 in builds before 1018.
                    'tls-profile' => isset($reality['support-x25519mlkem768']) ? 'safari-ios-26' : '',
                ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function encryption(string $encryption): array
    {
        return preg_match('/^\w+\.(\w+)\.(\w+)((?:\.[\d-]{1,19})*)\.(.+)$/', $encryption, $part) !== 1 ? [] : [
            'encryption-mode' => $part[1],
            'encryption-rtt' => $part[2],
            'encryption-padding' => ltrim($part[3], '.'),
            'encryption-public-keys' => $part[4],
        ];
    }

    private static function quote(string $value): string
    {
        return '"' . $value . '"';
    }

    /**
     * @param Node $node
     */
    private static function render(array $node): string
    {
        $parts = [];

        foreach ($node as $name => $value) {
            if ($value === '') {
                continue;
            }

            $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $value = preg_match('/^[^"]*[,\s]/', $value) === 1 ? self::quote($value) : $value;
            $parts[] = is_int($name) ? $value : $name . '=' . $value;
        }

        return implode(',', $parts);
    }
}

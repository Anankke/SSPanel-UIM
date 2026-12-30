<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\User;
use function base64_encode;
use function implode;
use function preg_replace;
use function str_contains;

/**
 * The nodes as Quantumult X writes them in its own profile. It knows links of Shadowsocks only.
 */
final class QuantumultX extends Base
{
    /**
     * @param User $user
     */
    public function getContent($user): string
    {
        $lines = [];

        foreach ((new Clash($this->nodes($user)))->proxies($user) as $proxy) {
            $server = Client::reads('quantumultx', $proxy) ? self::server($proxy) : null;

            if ($server !== null) {
                $udp = (bool) ($proxy['udp'] ?? true);
                $lines[] = self::render([
                    ...$server,
                    'udp-relay' => $udp,
                    'udp-over-tcp' => $udp && $proxy['type'] === 'mieru',
                    'tag' => SurgeProfile::name($proxy['name']),
                ]);
            }
        }

        return base64_encode(implode("\r\n", $lines));
    }

    /**
     * @param array<string, mixed> $proxy as Clash has it
     *
     * @return array<string, bool|string>|null null if the client cannot connect to it
     */
    private static function server(array $proxy): ?array
    {
        $address = Hysteria2::formatHost($proxy['server']) . ':' . $proxy['port'];

        return match ($proxy['type']) {
            'ss' => self::ss($proxy, $address),
            'vmess' => self::obfuscated($proxy, [
                'vmess' => $address,
                'method' => 'chacha20-poly1305',
                'password' => $proxy['uuid'],
            ]),
            'vless' => isset($proxy['encryption']) ? null : self::obfuscated($proxy, [
                'vless' => $address,
                'method' => 'none',
                'password' => $proxy['uuid'],
                'vless-flow' => $proxy['flow'] ?? '',
            ]),
            'trojan' => self::trojan($proxy, $address),
            'anytls' => ['anytls' => $address, 'password' => $proxy['password'], ...self::overTls($proxy)],
            'hysteria2' => str_contains($proxy['obfs-password'] ?? '', ',') ? null : self::hysteria2($proxy, $address),
            'mieru' => $proxy['transport'] === 'TCP'
                ? ['mieru' => $address, 'username' => $proxy['username'], 'password' => $proxy['password']]
                : null,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, bool|string>|null
     */
    private static function ss(array $proxy, string $address): ?array
    {
        $has_plugin = ($proxy['plugin'] ?? '') !== '';
        $obfs = $has_plugin && $proxy['plugin'] === 'obfs' ? $proxy['plugin-opts'] : [];

        return $has_plugin && ! isset($obfs['mode']) ? null : [
            'shadowsocks' => $address,
            'method' => $proxy['cipher'],
            'password' => $proxy['password'],
            'obfs' => $obfs['mode'] ?? '',
            'obfs-host' => $obfs['host'] ?? '',
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, bool|string>|null
     */
    private static function trojan(array $proxy, string $address): ?array
    {
        $server = ['trojan' => $address, 'password' => $proxy['password']];

        return ($proxy['network'] ?? 'tcp') === 'tcp'
            ? [...$server, ...self::overTls($proxy)]
            : self::obfuscated(['tls' => true, 'servername' => $proxy['sni']] + $proxy, $server);
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, string>
     */
    private static function hysteria2(array $proxy, string $address): array
    {
        $interval = (int) ($proxy['hop-interval'] ?? 0);

        return [
            'hysteria2' => $address,
            'password' => $proxy['password'],
            'salamander-password' => $proxy['obfs-password'] ?? '',
            'download-bandwidth' => (string) ((int) Hysteria2::bandwidthMbps($proxy['down'] ?? null) ?: ''),
            'port-hopping' => (string) preg_replace('/\s+/', '', $proxy['ports'] ?? ''),
            'port-hopping-interval' => $interval >= 5 && $interval <= 3600 ? (string) $interval : '',
            'tls-host' => $proxy['sni'],
            ...self::verification($proxy),
        ];
    }

    /**
     * @param array<string, mixed> $proxy
     *
     * @return array<string, bool|string>
     */
    private static function overTls(array $proxy): array
    {
        return ['over-tls' => true, 'tls-host' => $proxy['sni'], ...self::verification($proxy)];
    }

    /**
     * The same option says whom the client asks for in the TLS handshake and in the header.
     *
     * @param array<string, mixed> $proxy
     * @param array<string, bool|string> $server
     *
     * @return array<string, bool|string>|null
     */
    private static function obfuscated(array $proxy, array $server): ?array
    {
        $has_tls = (bool) $proxy['tls'];
        $name = $proxy['servername'] ?? '';
        $ws = $proxy['ws-opts'] ?? [];
        $http = $proxy['http-opts'] ?? [];
        $network = $ws['v2ray-http-upgrade'] ?? false ? 'httpupgrade' : $proxy['network'];

        $obfuscation = match (true) {
            $network === 'ws' => [
                'obfs' => $has_tls ? 'wss' : 'ws',
                'obfs-host' => $ws['headers']['Host'] ?? '' ?: $name,
                'obfs-uri' => $ws['path'] ?? '/',
            ],
            $network === 'http' && ! $has_tls => [
                'obfs' => 'http',
                'obfs-host' => $http['headers']['Host'][0] ?? '',
                'obfs-uri' => $http['path'][0] ?? '/',
            ],
            $network === 'tcp' || $network === '' => $has_tls ? ['obfs' => 'over-tls', 'obfs-host' => $name] : [],
            default => null,
        };

        return $obfuscation === null ? null : [...$server, ...$obfuscation, ...$has_tls ? self::verification($proxy) : []];
    }

    /**
     * Without the option the client takes any certificate.
     *
     * @param array<string, mixed> $proxy
     *
     * @return array<string, string>
     */
    private static function verification(array $proxy): array
    {
        return isset($proxy['reality-opts'])
            ? [
                'reality-base64-pubkey' => $proxy['reality-opts']['public-key'],
                'reality-hex-shortid' => $proxy['reality-opts']['short-id'],
            ]
            : ['tls-verification' => $proxy['skip-cert-verify'] ?? false ? 'false' : 'true'];
    }

    /**
     * @param array<string, bool|string> $server
     */
    private static function render(array $server): string
    {
        $parts = [];

        foreach ($server as $name => $value) {
            if ($value !== '' && $value !== false) {
                $parts[] = $name . '=' . ($value === true ? 'true' : $value);
            }
        }

        return implode(', ', $parts);
    }
}

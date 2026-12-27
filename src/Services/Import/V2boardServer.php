<?php

declare(strict_types=1);

namespace App\Services\Import;

use stdClass;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function base64_encode;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function md5;
use function preg_match;
use function preg_split;
use function strtolower;
use function substr;

/**
 * A row of a node table of V2Board, whose tables call the same things by different names, as custom_config. What only
 * Xboard has is in columns that XboardNodes adds.
 */
final readonly class V2boardServer
{
    private const LABELS = [
        'vmess' => 'VMess',
        'vless' => 'VLESS',
        'trojan' => 'Trojan',
        'shadowsocks' => 'Shadowsocks',
        'hysteria2' => 'Hysteria 2',
        'anytls' => 'AnyTLS',
        'tuic' => 'TUIC',
        'mieru' => 'Mieru',
        'socks' => 'SOCKS',
        'http' => 'HTTP',
        'naive' => 'NaiveProxy',
    ];
    private const SORTS = [
        'shadowsocks' => 1,
        'vmess' => 11,
        'vless' => 11,
        'tuic' => 2,
        'trojan' => 14,
        'hysteria2' => 15,
        'anytls' => 16,
        'mieru' => 17,
    ];
    private const CIPHERS = [
        'aes-128-gcm' => 0,
        'aes-256-gcm' => 0,
        'chacha20-ietf-poly1305' => 0,
        '2022-blake3-aes-128-gcm' => 16,
        '2022-blake3-aes-256-gcm' => 32,
    ];
    private const NETWORKS = [
        'vmess' => ['tcp', 'ws', 'grpc', 'httpupgrade'],
        'vless' => ['tcp', 'ws', 'grpc', 'httpupgrade', 'xhttp'],
        'trojan' => ['tcp', 'ws', 'grpc', 'httpupgrade'],
    ];
    private const WITH_HOST = ['ws', 'httpupgrade', 'xhttp'];
    // Those that custom_config has names of its own for.
    private const NAMED_SETTINGS = ['path', 'headers', 'host', 'header', 'serviceName', 'security'];

    private const TLS = 1;
    private const REALITY = 2;

    private string $protocol;
    private string $network;

    /**
     * @var array<mixed>
     */
    private array $settings;

    /**
     * @var array<mixed>
     */
    private array $tls;

    /**
     * @param string $table_protocol v2node for the table that has a column for it
     */
    public function __construct(private string $table_protocol, private stdClass $row, private ?stdClass $parent)
    {
        $this->protocol = $row->protocol ?? $table_protocol;
        $this->network = strtolower((string) ($row->network ?? '')) ?: 'tcp';
        $this->settings = self::decode($row->networkSettings ?? $row->network_settings ?? null);
        $this->tls = self::decode($row->tlsSettings ?? $row->tls_settings ?? null);
    }

    /**
     * Why there is no equal of it here, null when there is.
     */
    public function lack(): ?string
    {
        $label = (self::LABELS[$this->protocol] ?? $this->protocol) . ' 节点';
        $cipher = (string) ($this->row->cipher ?? '');

        return match (true) {
            $this->protocol === 'tuic' && (int) ($this->row->version ?? 5) === 4 => 'TUIC 4 节点',
            ! isset(self::SORTS[$this->protocol]) => $label,
            $this->protocol === 'hysteria2' && $this->table_protocol !== 'v2node' && (int) ($this->row->version ?? 1) !== 2 => 'Hysteria 1 节点',
            $this->protocol === 'hysteria2' && ! in_array((string) ($this->row->obfs ?? ''), ['', 'salamander'], true) => $label . '（混淆 ' . $this->row->obfs . '）',
            $this->protocol === 'shadowsocks' && ! isset(self::CIPHERS[$cipher]) => $label . '（加密方式 ' . $cipher . '）',
            $this->protocol === 'shadowsocks' && ((string) ($this->row->obfs ?? '') !== '' || $this->network !== 'tcp') => $label . '（开了混淆）',
            ! in_array($this->network, self::NETWORKS[$this->protocol] ?? [$this->network], true) => $label . '（传输方式 ' . $this->network . '）',
            $this->protocol === 'trojan' && (int) ($this->row->tls ?? self::TLS) === self::REALITY => $label . '（REALITY）',
            $this->protocol !== 'vmess' && $this->hasHttpHeader() => $label . '（TCP 加 HTTP 伪装）',
            ($this->tls['cert_mode'] ?? '') === 'remote' => $label . '（证书由面板下发）',
            ($this->tls['ech'] ?? '') !== '' => $label . '（开了 ECH）',
            default => null,
        };
    }

    public function sort(): int
    {
        return self::SORTS[$this->protocol];
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        $config = match ($this->protocol) {
            'shadowsocks' => $this->shadowsocks(),
            'vmess' => [
                ...$this->transport(),
                'security' => $this->isTls() ? 'tls' : 'none',
                'encryption' => $this->settings['security'] ?? '',
                'fingerprint' => $this->isTls() ? $this->row->utls ?? '' : '',
            ],
            'vless' => $this->vless(),
            'trojan' => $this->trojan(),
            'hysteria2' => $this->hysteria2(),
            'tuic' => [
                'host' => $this->serverName(),
                'user_key' => 'uuid',
                'congestion_control' => $this->row->congestion_control ?? '' ?: 'cubic',
                'udp_relay_mode' => $this->row->udp_relay_mode ?? '',
                'zero_rtt_handshake' => (int) ($this->row->zero_rtt_handshake ?? 0),
            ],
            'mieru' => ['transport' => $this->row->transport, 'traffic_pattern' => $this->row->traffic_pattern],
            default => [
                'host' => $this->serverName(),
                'padding_scheme' => self::decode($this->row->padding_scheme ?? null),
                'fingerprint' => $this->fingerprint(),
                ...$this->reality(),
            ],
        };

        return array_filter([
            'offset_port_node' => (string) $this->row->server_port,
            'offset_port_user' => $this->firstPort(),
            ...$config,
            'allow_insecure' => $this->isInsecure(),
            ...$this->table_protocol === 'v2node' ? $this->v2node() : [],
            ...$this->row->more_config ?? [],
        ], static fn (mixed $value): bool => ! in_array($value, ['', [], null, false], true));
    }

    /**
     * @return array<string, mixed>
     */
    private function shadowsocks(): array
    {
        $length = self::CIPHERS[$this->row->cipher];

        return [
            'method' => $this->row->cipher,
            // The old site gives the clients of a relay the key of the node behind it.
            'server_key' => $length === 0
                ? ''
                : base64_encode(substr(md5((string) (int) ($this->parent ?? $this->row)->created_at), 0, $length)),
            ...$length === 0 ? [] : ['user_key' => 'uuid'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transport(): array
    {
        $host = $this->isTls() && $this->serverName() !== '' ? $this->serverName() : $this->transportHost();

        return [
            'network' => $this->network,
            'host' => $host,
            'path' => $this->settings['path'] ?? '',
            'servicename' => $this->settings['serviceName'] ?? '',
            'header' => $this->hasHttpHeader() ? $this->settings['header'] : [],
            // Without a Host here clients would take $host for it, also when it is empty on purpose.
            'network_settings' => $this->otherSettings($host !== ''),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function otherSettings(bool $with_host): array
    {
        $others = array_diff_key($this->settings, array_flip(self::NAMED_SETTINGS));
        $host = $this->transportHost();

        if (($others['mode'] ?? '') === 'auto') {
            unset($others['mode']);
        }

        if ($with_host && in_array($this->network, self::WITH_HOST, true)) {
            $others += $this->network === 'ws' ? ['headers' => ['Host' => $host]] : ['host' => $host];
        }

        return $others;
    }

    /**
     * @return array<string, mixed>
     */
    private function vless(): array
    {
        $settings = self::decode($this->row->encryption_settings ?? null);
        $method = (string) ($this->row->encryption ?? '');
        $join = static fn (string ...$parts): string => implode('.', array_filter($parts, static fn (string $part): bool => $part !== ''));

        return [
            ...$this->transport(),
            'enable_vless' => '1',
            'flow' => $this->row->flow ?? '',
            ...(int) $this->row->tls === self::REALITY
                ? $this->reality()
                : ['security' => $this->isTls() ? 'tls' : 'none', 'fingerprint' => $this->isTls() ? $this->fingerprint() : ''],
            ...$method === '' || $settings === [] ? [] : [
                'vless_decryption' => $join(
                    $method,
                    $settings['mode'] ?? 'native',
                    $settings['ticket'] ?? '0s',
                    $settings['server_padding'] ?? '',
                    $settings['private_key'] ?? ''
                ),
                'vless_encryption' => $join(
                    $method,
                    $settings['mode'] ?? 'native',
                    $settings['rtt'] ?? '1rtt',
                    $settings['client_padding'] ?? '',
                    $settings['password'] ?? ''
                ),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reality(): array
    {
        if ((int) ($this->row->tls ?? self::TLS) !== self::REALITY) {
            return [];
        }

        $names = $this->tls['server_names'] ?? [$this->serverName()];
        $dest = (string) ($this->tls['dest'] ?? '') ?: (string) ($names[0] ?? '');

        return [
            'enable_reality' => true,
            'reality-opts' => [
                'dest' => preg_match('/:\d+$/', $dest) === 1 ? $dest : $dest . ':' . ($this->tls['server_port'] ?? 443),
                'server_names' => $names,
                'short_ids' => $this->tls['short_ids'] ?? [(string) ($this->tls['short_id'] ?? '')],
                'private_key' => (string) ($this->tls['private_key'] ?? ''),
                'proxy_protocol_ver' => (int) ($this->tls['xver'] ?? 0),
            ],
            'reality_x25519mlkem768' => $this->row->x25519mlkem768 ?? true,
            'fingerprint' => $this->fingerprint(),
        ];
    }

    /**
     * The formats of a subscription do not all look at the same keys for it.
     *
     * @return array<string, mixed>
     */
    private function trojan(): array
    {
        $path = $this->settings['path'] ?? '';
        $host = $this->transportHost();
        $headers = $host === '' ? [] : ['Host' => $host];

        return [
            'host' => $this->serverName(),
            ...match ($this->network) {
                'ws', 'httpupgrade' => [
                    'path' => $path,
                    'header' => $headers === [] ? [] : ['request' => ['headers' => ['Host' => [$host]]]],
                    'ws-opts' => array_filter([
                        'path' => $path,
                        'headers' => $headers,
                        'v2ray-http-upgrade' => $this->network === 'httpupgrade',
                    ]),
                ],
                'grpc' => [
                    'servicename' => $this->settings['serviceName'] ?? '',
                    'grpc-opts' => ['grpc-service-name' => $this->settings['serviceName'] ?? ''],
                ],
                default => [],
            },
            'network' => $this->network === 'tcp' ? '' : $this->network,
            'network_settings' => $this->otherSettings($host !== '' || $this->serverName() !== ''),
            'fingerprint' => $this->row->utls ?? '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function hysteria2(): array
    {
        $port = (string) $this->row->port;
        $obfuscation = ['type' => 'salamander', 'settings' => ['password' => (string) ($this->row->obfs_password ?? '')]];

        return [
            'host' => $this->serverName(),
            'portHopping' => $port === $this->firstPort() ? [] : array_filter([
                'enabled' => true,
                'ports' => $port,
                'interval' => $this->row->hop_interval ?? 0,
            ]),
            'hysteria2' => array_filter([
                'version' => 2,
                'nodeBandwidth' => ['up' => (int) $this->row->up_mbps, 'down' => (int) $this->row->down_mbps],
                'finalmask' => (string) ($this->row->obfs ?? '') === '' ? [] : ['udp' => [$obfuscation]],
            ]),
        ];
    }

    /**
     * What v2node is told by the panel, and other back ends find in their own configuration.
     *
     * @return array<string, mixed>
     */
    private function v2node(): array
    {
        $listen_ip = (string) ($this->row->listen_ip ?? '');
        $cert_mode = (string) ($this->tls['cert_mode'] ?? '');

        return [
            'listen_ip' => $listen_ip === '0.0.0.0' ? '' : $listen_ip,
            ...$this->isTls() ? [
                'cert_mode' => $cert_mode === '' ? 'none' : $cert_mode,
                'cert_file' => $this->tls['cert_file'] ?? '',
                'key_file' => $this->tls['key_file'] ?? '',
                'cert_dns_provider' => $this->tls['provider'] ?? '',
                'cert_dns_env' => $this->tls['dns_env'] ?? '',
            ] : [],
        ];
    }

    private function isTls(): bool
    {
        return (int) ($this->row->tls ?? self::TLS) === self::TLS && $this->protocol !== 'shadowsocks';
    }

    private function isInsecure(): bool
    {
        return (int) ($this->row->allow_insecure ?? $this->row->insecure ?? $this->tls['allow_insecure'] ?? $this->tls['allowInsecure'] ?? 0) === 1;
    }

    private function serverName(): string
    {
        return (string) ($this->row->server_name ?? $this->tls['server_name'] ?? $this->tls['serverName'] ?? '');
    }

    /**
     * What the Clash subscription of the old site gives. V2Board always gives one, Xboard has a switch for it.
     */
    private function fingerprint(): string
    {
        return $this->row->utls ?? ((string) ($this->tls['fingerprint'] ?? '') ?: 'chrome');
    }

    private function transportHost(): string
    {
        $host = $this->settings['headers']['Host'] ?? $this->settings['host'] ?? '';

        return is_array($host) ? (string) ($host[0] ?? '') : (string) $host;
    }

    private function hasHttpHeader(): bool
    {
        return $this->network === 'tcp' && ($this->settings['header']['type'] ?? '') === 'http';
    }

    private function firstPort(): string
    {
        return (preg_split('/[-,]/', (string) $this->row->port) ?: [''])[0];
    }

    /**
     * @return array<mixed>
     */
    private static function decode(?string $json): array
    {
        $value = json_decode((string) $json, true);

        return is_array($value) ? $value : [];
    }
}

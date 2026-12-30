<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Services\Subscribe\Vless;
use App\Utils\Tools;
use function array_filter;
use function array_values;
use function base64_decode;
use function count;
use function hash;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_match;
use function strlen;
use function strtolower;

final readonly class NodeSpec
{
    private const AEAD_METHODS = ['aes-128-gcm', 'aes-256-gcm', 'chacha20-ietf-poly1305'];
    private const MOD_MU_STRINGS = ['offset_port_node', 'offset_port_user', 'enable_vless', 'enable_xtls', 'allow_insecure', 'tls', 'alter_id'];
    private const NETWORK_ALIASES = ['' => 'tcp', 'raw' => 'tcp', 'websocket' => 'ws', 'splithttp' => 'xhttp'];

    public array $config;

    public function __construct(public mixed $raw, private int $sort = 0)
    {
        $this->config = is_array($raw) ? $raw : [];
    }

    public static function of(object $node): self
    {
        return new self(json_decode($node->custom_config, true), (int) ($node->sort ?? 0));
    }

    /**
     * /mod_mu 给节点的 custom_config。说这个接口的后端只读 path 和 servicename，所以没写时从 ws-opts、grpc-opts 补；
     * MOD_MU_STRINGS 里的，XrayR 0.9.4 只收字符串，碰到布尔或数字整份不认；VMess 没写 alter_id，soga 当成 2
     */
    public function modMuConfig(): mixed
    {
        if (! is_array($this->raw)) {
            return $this->raw;
        }

        $config = $this->raw + array_filter([
            'path' => $this->clashOptions('ws')['path'] ?? '',
            'servicename' => $this->clashOptions('grpc')['grpc-service-name'] ?? '',
        ]) + ($this->sort === 11 ? ['alter_id' => '0'] : []);

        foreach (self::MOD_MU_STRINGS as $key) {
            $value = $config[$key] ?? null;

            if (is_bool($value) || is_int($value)) {
                $config[$key] = (string) (int) $value;
            }
        }

        return $config;
    }

    /**
     * 除 /mod_mu 以外的节点接口用的协议名。那些接口每个用户只有一个凭据字段，也没有每用户的端口，
     * 所以口令不是 uuid 的 TUIC、多端口 Shadowsocks、加密方式不认识的单端口 Shadowsocks、没有 server_key 的 Shadowsocks 2022 为 null
     */
    public function protocol(): ?string
    {
        return match ($this->sort) {
            1 => $this->isAead() || ($this->ssServerKey() !== '' && Tools::genSs2022UserPk('', $this->ssMethod()) !== false) ? 'shadowsocks' : null,
            2 => $this->takesUuidAsKey() ? 'tuic' : null,
            11 => Vless::enabled($this->config) ? 'vless' : 'vmess',
            14 => 'trojan',
            15 => 'hysteria2',
            16 => 'anytls',
            17 => 'mieru',
            default => null,
        };
    }

    public function listenPort(): int
    {
        return (int) ($this->config['offset_port_node'] ?? $this->config['offset_port_user'] ?? 443);
    }

    /**
     * tcp、ws、grpc、httpupgrade 或 xhttp
     */
    public function network(): string
    {
        $network = strtolower((string) ($this->config['network'] ?? ''));

        return self::NETWORK_ALIASES[$network] ?? $network;
    }

    public function path(): string
    {
        return $this->config['header']['request']['path'][0] ?? $this->config['path'] ?? $this->clashOptions('ws')['path'] ?? '/';
    }

    public function serviceName(): string
    {
        return $this->config['servicename'] ?? $this->clashOptions('grpc')['grpc-service-name'] ?? '';
    }

    /**
     * 照 Clash 的写法填的 ws-opts、grpc-opts，也可以写成 ws_opts、grpc_opts
     *
     * @return array<string, mixed>
     */
    public function clashOptions(string $transport): array
    {
        $options = $this->config[$transport . '-opts'] ?? $this->config[$transport . '_opts'] ?? null;

        return is_array($options) ? $options : [];
    }

    /**
     * Xray 里这种传输方式的 settings，只给服务端用得上的键。没有单独的键可写的，比如 acceptProxyProtocol，写在 network_settings 里
     */
    public function networkSettings(): array
    {
        $settings = match ($this->network()) {
            'ws', 'httpupgrade', 'xhttp' => ['path' => $this->path()],
            'grpc' => ['serviceName' => $this->serviceName()],
            'tcp' => ($this->config['header']['type'] ?? 'none') === 'http' ? ['header' => $this->config['header']] : [],
            default => [],
        };

        return $settings + ($this->config['network_settings'] ?? []);
    }

    /**
     * 客户端连 ws、httpupgrade、xhttp 时给的 Host，哪里都没写就是 $host。写进 network_settings 的话，节点也只收这一个
     */
    public function transportHost(string $host): string
    {
        $settings = $this->config['network_settings'] ?? [];

        return $settings['headers']['Host'] ?? $settings['host'] ?? $this->config['header']['request']['headers']['Host'][0]
            ?? $this->clashOptions('ws')['headers']['Host'] ?? $host;
    }

    public function xhttpMode(): string
    {
        return $this->config['network_settings']['mode'] ?? 'auto';
    }

    public function listenIp(): string
    {
        return $this->config['listen_ip'] ?? '0.0.0.0';
    }

    /**
     * none、tls 或 reality
     */
    public function security(): string
    {
        if (in_array($this->sort, [2, 14, 15], true)) {
            return 'tls';
        }

        if (($this->config['enable_reality'] ?? false) === true) {
            return 'reality';
        }

        return $this->sort === 16 || in_array($this->config['security'] ?? 'none', ['tls', 'xtls'], true) ? 'tls' : 'none';
    }

    /**
     * 节点上的证书从哪来；不填就是文件，路径用后端自己的缺省
     *
     * @return array{mode: string, file: string, key: string, dns_provider: string, dns_env: string}
     */
    public function certificate(): array
    {
        return [
            'mode' => $this->config['cert_mode'] ?? 'file',
            'file' => $this->config['cert_file'] ?? '',
            'key' => $this->config['key_file'] ?? '',
            'dns_provider' => $this->config['cert_dns_provider'] ?? '',
            'dns_env' => $this->config['cert_dns_env'] ?? '',
        ];
    }

    /**
     * server_name 和 short_id 是订阅发给客户端的那一个
     *
     * @return array{dest_host: string, dest_port: string, server_name: string, server_names: array<int, string>, private_key: string, short_id: string, short_ids: array<int, string>, xver: int}
     */
    public function reality(): array
    {
        $options = $this->config['reality-opts'] ?? [];
        $names = $options['server_names'] ?? [];
        $short_ids = $options['short_ids'] ?? [];
        $host = $this->config['host'] ?? null;
        preg_match('/^(?:(.*):)?(\d+)$/', (string) ($options['dest'] ?? ''), $dest);

        return [
            'dest_host' => ($dest[1] ?? '') !== '' ? $dest[1] : $names[0] ?? '',
            'dest_port' => $dest[2] ?? '443',
            'server_name' => in_array($host, $names, true) ? $host : $names[0] ?? '',
            'server_names' => $names,
            'private_key' => $options['private_key'] ?? '',
            'short_id' => $short_ids[0] ?? '',
            'short_ids' => $short_ids,
            'xver' => (int) ($options['proxy_protocol_ver'] ?? 0),
        ];
    }

    /**
     * VLESS 加密服务端那串和它拆成的几段，没开加密时为 null
     *
     * @return array{value: string, method: string, mode: string, ticket: string, padding: string, private_key: string}|null
     */
    public function vlessDecryption(): ?array
    {
        $pattern = '/^(mlkem768x25519plus)\.(native|xorpub|random)\.(\d+(?:-\d+)?s?)((?:\.[\d-]{1,19})*)\.([\w-]{20,}(?:\.[\w-]{20,})*)$/D';

        if (preg_match($pattern, (string) ($this->config['vless_decryption'] ?? ''), $part) !== 1) {
            return null;
        }

        return [
            'value' => $part[0],
            'method' => $part[1],
            'mode' => $part[2],
            'ticket' => $part[3],
            'padding' => ltrim($part[4], '.'),
            'private_key' => $part[5],
        ];
    }

    /**
     * AnyTLS 的填充规则，空的就用后端默认
     *
     * @return array<int, string>
     */
    public function paddingScheme(): array
    {
        return $this->config['padding_scheme'] ?? [];
    }

    /**
     * Mieru 的传输方式，TCP 或 UDP；后端收到别的值就不启动
     */
    public function mieruTransport(): string
    {
        return $this->config['transport'] ?? 'TCP';
    }

    /**
     * V2Board 的 TUIC 用户名和口令都是 uuid
     */
    public function tuicPassword(object $user): string
    {
        return $this->takesUuidAsKey() ? $user->uuid : $user->passwd;
    }

    public function tuicCongestionControl(): string
    {
        return $this->config['congestion_control'] ?? 'bbr';
    }

    public function tuicZeroRtt(): bool
    {
        return (bool) ($this->config['zero_rtt_handshake'] ?? true);
    }

    /**
     * native 或 quic
     */
    public function tuicUdpRelayMode(): string
    {
        return $this->config['udp_relay_mode'] ?? 'native';
    }

    public function hasSsPlugin(): bool
    {
        return $this->sort === 0 && $this->ssPluginName() !== '';
    }

    public function ssPlugin(): SsPlugin
    {
        return new SsPlugin($this->ssPluginName(), $this->config['plugin_option'] ?? null);
    }

    /**
     * 这个节点上的用户凭据。Shadowsocks 2022 给摘要全长，后端截前 16 或 32 位，和 ssUserKey 得到同一把密钥
     */
    public function credential(object $user): string
    {
        return $this->hashesPassword() ? hash('sha3-256', $user->passwd) : $user->uuid;
    }

    /**
     * credential() 是从 passwd 算的，还是直接给 uuid
     */
    public function hashesPassword(): bool
    {
        return $this->sort === 1 && ! $this->isAead() && ! $this->takesUuidAsKey();
    }

    /**
     * 节点的 host；没有 host 而有 hosts 时，每个用户固定分到其中一个
     */
    public function host(object $node, object $user): ?string
    {
        $hosts = $this->config['hosts'] ?? null;

        if (($this->config['host'] ?? '') !== '' || ! is_array($hosts) || $hosts === []) {
            return $this->config['host'] ?? null;
        }

        return array_values($hosts)[($user->id + $node->id) % count($hosts)];
    }

    /**
     * 节点的证书要有的名字
     */
    public function certificateName(object $node): string
    {
        $host = $this->config['host'] ?? '';

        return $host !== '' ? $host : $this->config['hosts'][0] ?? $node->server;
    }

    /**
     * 客户端连接的端口，原样返回配置里的值：分享链接直接输出它
     */
    public function clientPort(): mixed
    {
        return $this->config['offset_port_user'] ?? $this->config['offset_port_node'] ?? 443;
    }

    public function ssMethod(): string
    {
        return $this->config['method'] ?? '2022-blake3-aes-128-gcm';
    }

    /**
     * 单端口 Shadowsocks 的加密方式是不是 2022 以前的 AEAD，那几种每个用户直接拿 uuid 当口令
     */
    public function isAead(): bool
    {
        return in_array($this->ssMethod(), self::AEAD_METHODS, true);
    }

    /**
     * 只有 Shadowsocks 2022 有。别的加密方式要给空的，v2node 收到非空的就按 2022 处理
     */
    public function ssServerKey(): string
    {
        return $this->isAead() ? '' : $this->config['server_key'] ?? '';
    }

    /**
     * server_key 解码后该有几个字节，用不着它的加密方式为 0
     */
    public function ssServerKeyLength(): int
    {
        $key = Tools::genSs2022UserPk('', $this->ssMethod());

        return $key === false ? 0 : strlen(base64_decode($key));
    }

    /**
     * 节点认的用户密钥，加密方式不认识时为 null
     */
    public function ssUserKey(object $user): ?string
    {
        if ($this->isAead()) {
            return $user->uuid;
        }

        $key = Tools::genSs2022UserPk($user->passwd, $this->ssMethod());

        if ($key === false) {
            return null;
        }

        return $this->takesUuidAsKey() ? base64_encode(substr($user->uuid, 0, strlen(base64_decode($key)))) : $key;
    }

    /**
     * 客户端填的密码
     */
    public function ssClientPassword(object $user): ?string
    {
        $user_key = $this->ssUserKey($user);
        $server_key = $this->ssServerKey();

        return $user_key === null || $server_key === '' ? $user_key : $server_key . ':' . $user_key;
    }

    /**
     * Shadowsocks 2022 的用户密钥、TUIC 的口令是不是照 V2Board 从 uuid 取，搬来的节点是，用户手里的配置才接着能用
     */
    private function takesUuidAsKey(): bool
    {
        return ($this->config['user_key'] ?? '') === 'uuid';
    }

    private function ssPluginName(): string
    {
        $name = $this->config['plugin'] ?? '';

        return is_string($name) ? $name : '';
    }
}

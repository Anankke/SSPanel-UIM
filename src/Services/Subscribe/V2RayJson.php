<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Node;
use App\Models\User;
use App\Services\AppProfile;
use App\Services\Node\NodeSpec;
use function array_filter;
use function in_array;
use function json_encode;

/**
 * A whole config for V2Ray 5 of v2fly, run with "-format jsonv5". One key or value that it does not know, allowInsecure too,
 * makes it refuse all of the config.
 */
final class V2RayJson extends Base
{
    private const NO_NODE = ['freedom', 'blackhole', 'dns', 'loopback'];

    /**
     * @param User $user
     */
    public function getContent($user): string
    {
        $config = LegacyV2RayJson::correct(AppProfile::get('V2RayJson_Config'));
        $own = array_filter(
            $config['outbounds'] ?? [],
            static fn (array $outbound): bool => ! in_array($outbound['protocol'] ?? '', self::NO_NODE, true)
        );
        $written = [];

        foreach ($this->nodes($user) as $node) {
            $outbound = $this->outbound($node, $user);

            if ($outbound !== null) {
                $written[] = [...$outbound, 'tag' => $node->name];
            }
        }

        if ($this->askedByLink()->hasNone($written, $own)) {
            return '';
        }
        if ($written !== []) {
            $config['outbounds'] = [...$config['outbounds'] ?? [], ...$written];
        }

        return json_encode($config);
    }

    /**
     * @return array<string, mixed>|null null if the client cannot connect to it
     */
    private function outbound(Node $node, User $user): ?array
    {
        $spec = NodeSpec::of($node);
        $config = $spec->config;
        $server = ['address' => $node->server, 'port' => (int) $spec->clientPort()];

        return match ((int) $node->sort) {
            0, 1 => $this->overShadowsocks($spec, $node, $user),
            11 => Vless::enabled($config) ? null : self::overTransport(
                $spec,
                $config['header']['request']['headers']['Host'][0] ?? $config['host'] ?? $node->server,
                ['protocol' => 'vmess', 'settings' => [...$server, 'uuid' => $user->uuid]]
            ),
            14 => self::overTransport(
                $spec,
                $spec->host($node, $user) ?? $node->server,
                ['protocol' => 'trojan', 'settings' => [...$server, 'password' => $user->uuid]]
            ),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function overShadowsocks(NodeSpec $spec, Node $node, User $user): ?array
    {
        if ($spec->hasSsPlugin()) {
            return null;
        }

        $shadowsocks = $this->shadowsocks($node, $user);

        if ($shadowsocks !== null) {
            return [
                'protocol' => 'shadowsocks',
                'settings' => [...$shadowsocks, 'address' => $node->server, 'port' => (int) $shadowsocks['port']],
            ];
        }

        $key = $spec->ssUserKey($user);

        return $key === null ? null : [
            'protocol' => 'shadowsocks2022',
            'settings' => array_filter([
                'address' => $node->server,
                'port' => (int) $spec->clientPort(),
                'method' => $spec->ssMethod(),
                'psk' => $key,
                'ipsk' => array_filter([$spec->ssServerKey()]),
            ]),
        ];
    }

    /**
     * @param string $host the name in the TLS handshake, and the Host header, unless the node says another one
     * @param array<string, mixed> $outbound
     *
     * @return array<string, mixed>|null
     */
    private static function overTransport(NodeSpec $spec, string $host, array $outbound): ?array
    {
        $config = $spec->config;
        $network = $spec->network();
        $security = $spec->security();
        $settings = match ($network) {
            'tcp' => ($config['header']['type'] ?? '') === 'http' ? null : [],
            'ws' => ['path' => $spec->path(), 'header' => [['key' => 'Host', 'value' => $spec->transportHost($host)]]],
            'httpupgrade' => ['path' => $spec->path(), 'host' => $spec->transportHost($host)],
            'grpc' => ['serviceName' => $spec->serviceName()],
            'meek' => ['url' => $config['meek_url'] ?? ''],
            'h2', 'kcp', 'quic' => [],
            default => null,
        };

        if ($settings === null || $security === 'reality') {
            return null;
        }

        $outbound['streamSettings'] = array_filter([
            'transport' => $network,
            'transportSettings' => $settings,
            'security' => $security,
            'securitySettings' => $security === 'tls' ? ['serverName' => $host] : [],
        ]);

        return $outbound;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Node;
use App\Models\User;
use App\Services\Node\NodeSpec;
use function http_build_query;
use function rawurlencode;
use const PHP_QUERY_RFC3986;

final class AnyTls
{
    /**
     * 客户端连接这个节点要的参数，REALITY 的键和 VLESS 相同
     *
     * @return array<string, mixed>
     */
    public static function client(Node $node, User $user): array
    {
        $spec = NodeSpec::of($node);

        return Vless::client([
            'network' => 'tcp',
            'flow' => '',
            'security' => $spec->security(),
            'host' => $spec->host($node, $user) ?: null,
        ] + $spec->config, $node->server);
    }

    /**
     * anytls:// 只有 sni 和 insecure 两个参数，写不下 REALITY
     *
     * @param array<string, mixed> $client
     */
    public static function uri(Node $node, User $user, array $client): ?string
    {
        if ($client['security'] === 'reality') {
            return null;
        }

        $query = ['sni' => $client['server_name']];

        if ($client['allow_insecure']) {
            $query['insecure'] = '1';
        }

        return 'anytls://' . rawurlencode($user->uuid) . '@' . Hysteria2::formatHost($node->server) . ':' . $client['port']
            . '/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) . '#' . rawurlencode($node->name);
    }
}

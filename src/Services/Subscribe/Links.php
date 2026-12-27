<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\Node\NodeSpec;
use function array_filter;
use function array_unique;
use function base64_encode;
use function explode;
use function http_build_query;
use function implode;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function strtr;
use const PHP_EOL;
use const PHP_QUERY_RFC3986;

/**
 * The links of all nodes in one base64 text, for clients that take no other format
 */
final class Links extends Base
{
    // V2Ray gives the Hysteria 2 links too, unless it is turned off.
    private const FORMATS = [SIP002::class, V2Ray::class, Trojan::class, Hysteria2::class];

    /**
     * @param User $user
     */
    public function getContent($user): string
    {
        $nodes = $this->nodes($user);
        $links = [];

        foreach (self::FORMATS as $format) {
            $links = [...$links, ...explode(PHP_EOL, (new $format($nodes))->getContent($user))];
        }

        foreach ($nodes as $node) {
            $links[] = match ((int) $node->sort) {
                1 => self::shadowsocks2022($node, $user),
                2 => self::tuic($node, $user),
                default => '',
            };
        }

        return base64_encode(implode(PHP_EOL, array_unique(array_filter($links))));
    }

    private static function shadowsocks2022(Node $node, User $user): string
    {
        $spec = NodeSpec::of($node);
        $password = $spec->ssClientPassword($user);

        // 别的加密方式 SIP002 已经给了
        if ($spec->isAead() || $password === null || ! Config::obtain('enable_ss_sub')) {
            return '';
        }

        $credentials = rtrim(strtr(base64_encode($spec->ssMethod() . ':' . $password), '+/', '-_'), '=');

        return 'ss://' . $credentials . self::place($node, $spec) . self::name($node);
    }

    private static function tuic(Node $node, User $user): string
    {
        $spec = NodeSpec::of($node);

        return 'tuic://' . $user->uuid . ':' . rawurlencode($spec->tuicPassword($user)) . self::place($node, $spec) . '?' .
            http_build_query([
                'sni' => $spec->config['host'] ?? $node->server,
                'alpn' => 'h3',
                'congestion_control' => $spec->tuicCongestionControl(),
                'udp_relay_mode' => $spec->tuicUdpRelayMode(),
                // 各家客户端认的名字不一样
                ...$spec->config['allow_insecure'] ?? false ? ['allow_insecure' => '1', 'insecure' => '1'] : [],
            ], '', '&', PHP_QUERY_RFC3986) . self::name($node);
    }

    private static function place(Node $node, NodeSpec $spec): string
    {
        $host = str_contains($node->server, ':') ? '[' . $node->server . ']' : $node->server;

        return '@' . $host . ':' . $spec->clientPort();
    }

    private static function name(Node $node): string
    {
        return '#' . rawurlencode($node->name);
    }
}

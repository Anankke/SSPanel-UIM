<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\Node;
use App\Services\DynamicRate;
use App\Services\Node\NodeCredential;
use App\Utils\Tools;
use stdClass;
use function array_column;
use function array_search;
use function json_encode;
use function max;
use function str_ends_with;
use function time;
use function usort;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class Nodes
{
    // Whose node keeps a number that several protocols have.
    private const PROTOCOLS = ['vmess', 'trojan', 'shadowsocks', 'vless', 'hysteria2', 'anytls', 'tuic', 'mieru', 'v2node'];

    /**
     * @param list<OldNode> $nodes
     */
    public static function add(array $nodes, Access $access): void
    {
        $ids = self::numbers($nodes);
        $places = self::places($nodes);
        $rows = [];
        $renumbered = [];

        foreach ($nodes as $node) {
            $id = $ids[$node->key()];
            $needed = $access->ofNode($node);
            $rows[] = [
                'id' => $id,
                'name' => $node->name,
                'type' => $node->is_off ? Node::OFF : (int) $node->is_shown,
                'server' => $node->server,
                'custom_config' => json_encode($node->custom_config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'is_dynamic_rate' => (int) ($node->rate_ranges !== []),
                'dynamic_rate_type' => $node->rate_ranges === [] ? 0 : DynamicRate::RANGES,
                'dynamic_rate_config' => json_encode($node->rate_ranges === [] ? new stdClass() : ['ranges' => $node->rate_ranges], JSON_THROW_ON_ERROR),
                'sort' => $node->sort,
                'traffic_rate' => $node->rate,
                'node_class' => $needed['class'],
                'node_group' => $needed['group'],
                'node_bandwidth' => $node->traffic_used,
                'node_bandwidth_limit' => $node->traffic_limit,
                'password' => Tools::genRandomChar(32),
                'parent_id' => $node->parent_id === null ? 0 : $ids[$node->protocol . ':' . $node->parent_id],
                'display_order' => $places[$node->key()],
            ];

            // No back end asks for a relay.
            foreach ($node->parent_id === null ? [$node->key(), ...$node->also_asked_as] : [] as $asked) {
                if (! str_ends_with($asked, ':' . $id)) {
                    $renumbered[$asked] = $id;
                }
            }
        }

        Rows::add(Node::class, $rows);

        foreach ($nodes as $node) {
            if ($node->own_key !== null) {
                NodeCredential::issue($ids[$node->key()], $node->own_key['deployment'], NodeCredential::PURPOSE_NODE, $node->own_key['verifier'], time());
            }
        }

        Config::set('uniproxy_node_ids', $renumbered);
        // The old site takes requests from any address, also those of nodes that users reach through a relay.
        Config::set('checkNodeIp', '0');
    }

    /**
     * @param list<OldNode> $nodes
     *
     * @return array<string, int> key of the node => its place in the lists of the old site, from 1
     */
    private static function places(array $nodes): array
    {
        usort($nodes, static fn (OldNode $a, OldNode $b): int => $a->order <=> $b->order);
        $places = [];

        foreach ($nodes as $index => $node) {
            $places[$node->key()] = $index + 1;
        }

        return $places;
    }

    /**
     * @param list<OldNode> $nodes
     *
     * @return array<string, int> key of the node => its number here
     */
    private static function numbers(array $nodes): array
    {
        usort($nodes, static fn (OldNode $a, OldNode $b): int => [$a->parent_id !== null, array_search($a->protocol, self::PROTOCOLS, true), $a->id]
            <=> [$b->parent_id !== null, array_search($b->protocol, self::PROTOCOLS, true), $b->id]);
        $next = max([0, ...array_column($nodes, 'id')]);
        $ids = [];
        $taken = [];

        foreach ($nodes as $node) {
            $id = $node->id;

            if (isset($taken[$id])) {
                $next += 1;
                $id = $next;
            }

            $ids[$node->key()] = $id;
            $taken[$id] = true;
        }

        return $ids;
    }
}

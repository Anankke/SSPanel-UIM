<?php

declare(strict_types=1);

namespace App\Services\Import;

use Illuminate\Database\Connection;
use Illuminate\Support\Collection;
use stdClass;
use function array_count_values;
use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function json_decode;

/**
 * The nodes of an old site, in the shape of V2Board: one table for each protocol, each with its own numbers.
 */
final readonly class V2boardNodes
{
    // By the name that the back ends of the protocol ask with. Only the fork has the last four.
    private const TABLES = [
        'vmess' => 'v2_server_vmess',
        'trojan' => 'v2_server_trojan',
        'shadowsocks' => 'v2_server_shadowsocks',
        'hysteria2' => 'v2_server_hysteria',
        'vless' => 'v2_server_vless',
        'anytls' => 'v2_server_anytls',
        'tuic' => 'v2_server_tuic',
        'v2node' => 'v2_server_v2node',
    ];

    /**
     * @param array<string, Collection<int, stdClass>> $tables protocol => its nodes by id
     */
    public function __construct(private array $tables)
    {
    }

    public static function of(Connection $db): self
    {
        $tables = [];

        foreach (self::TABLES as $protocol => $table) {
            if ($db->getSchemaBuilder()->hasTable($table)) {
                $tables[$protocol] = $db->table($table)->orderBy('id')->get()->keyBy('id');
            }
        }

        return new self($tables);
    }

    /**
     * @return list<OldNode>
     */
    public function all(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $found): ?OldNode => $found['node'],
            $this->read()
        )));
    }

    /**
     * @return array<string, int> kinds of nodes that have no equal here => how many
     */
    public function leftBehind(): array
    {
        return array_count_values(array_filter(array_map(
            static fn (array $found): ?string => $found['lack'],
            $this->read()
        )));
    }

    /**
     * @return array<string, string> name of a node that has no equal here => why
     */
    public function lost(): array
    {
        $lost = [];

        foreach ($this->read() as $found) {
            if ($found['lack'] !== null) {
                $lost[$found['name']] = $found['lack'];
            }
        }

        return $lost;
    }

    /**
     * @return list<array{name: string, node: OldNode|null, lack: string|null}>
     */
    private function read(): array
    {
        $found = [];

        foreach ($this->tables as $protocol => $rows) {
            foreach ($rows as $row) {
                $parent = $rows->get((int) $row->parent_id);
                $landing = self::landing($row, $rows);
                $server = new V2boardServer($protocol, $row, $parent);
                $lack = $server->lack() ?? ($landing === null || (new V2boardServer($protocol, $landing, null))->lack() === null
                    ? null
                    : '中转入口（落地节点没有带过来）');

                $found[] = [
                    'name' => $row->name,
                    'node' => $lack === null ? self::node($protocol, $row, $landing, $server) : null,
                    'lack' => $lack,
                ];
            }
        }

        return $found;
    }

    private static function node(string $protocol, stdClass $row, ?stdClass $landing, V2boardServer $server): OldNode
    {
        $group_ids = json_decode($row->group_id, true);

        return new OldNode(
            protocol: $protocol,
            id: (int) $row->id,
            parent_id: $landing === null ? null : (int) $landing->id,
            name: $row->name,
            server: $row->host,
            sort: $server->sort(),
            custom_config: $server->config(),
            rate: (string) $row->rate,
            group_ids: array_map(static fn (mixed $id): int => (int) $id, is_array($group_ids) ? array_values($group_ids) : []),
            is_shown: (int) $row->show === 1,
            order: (int) $row->sort,
            port: (string) $row->port,
            also_asked_as: $row->also_asked_as ?? [],
            traffic_limit: $row->traffic_limit ?? 0,
            traffic_used: $row->traffic_used ?? 0,
            own_key: $row->own_key ?? null,
            rate_ranges: $row->rate_ranges ?? [],
            is_off: $row->is_off ?? false,
        );
    }

    /**
     * The node at the end of the way that starts at $row, null when it is $row.
     *
     * @param Collection<int, stdClass> $rows
     */
    private static function landing(stdClass $row, Collection $rows): ?stdClass
    {
        $seen = [$row->id => true];
        $landing = null;
        $next = $rows->get((int) $row->parent_id);

        while ($next !== null && ! isset($seen[$next->id])) {
            $seen[$next->id] = true;
            $landing = $next;
            $next = $rows->get((int) $next->parent_id);
        }

        return $landing;
    }
}

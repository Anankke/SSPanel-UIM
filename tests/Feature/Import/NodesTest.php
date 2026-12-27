<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Node;
use App\Services\DB;
use App\Services\DynamicRate;
use App\Services\Import\Access;
use App\Services\Import\Nodes;
use App\Services\Import\OldNode;
use App\Services\Node\NodeCredential;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Node::query()->delete();
    $this->node = static fn (string $protocol, int $id, array $attributes = []): OldNode => new OldNode(...$attributes + [
        'protocol' => $protocol, 'id' => $id, 'parent_id' => null, 'name' => $protocol . ' ' . $id, 'server' => 'old.example.com', 'sort' => 14,
        'custom_config' => ['host' => '香港.example.com'], 'rate' => '1.5', 'group_ids' => [1], 'is_shown' => true, 'order' => 0,
    ]);
    $this->add = static fn (OldNode ...$nodes) => Nodes::add($nodes, Access::of([1, 2], $nodes));
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('writes what the old site had', function () {
    ($this->add)(($this->node)('trojan', 4, ['is_shown' => false]), ($this->node)('trojan', 9, ['group_ids' => [1, 2]]));
    [$hidden, $shown] = Node::query()->orderBy('id')->get()->all();

    expect($hidden->only(['id', 'name', 'type', 'server', 'custom_config', 'sort', 'traffic_rate', 'parent_id']))->toEqual([
        'id' => 4, 'name' => 'trojan 4', 'type' => 0, 'server' => 'old.example.com', 'custom_config' => '{"host":"香港.example.com"}',
        'sort' => 14, 'traffic_rate' => 1.5, 'parent_id' => 0,
    ])
        ->and($shown->type)->toBe(1)
        ->and([$shown->node_class, $hidden->node_class])->toBe([1, 2])
        ->and($shown->password)->not->toBe($hidden->password)
        ->and(Config::obtain('uniproxy_node_ids'))->toBe([])
        ->and(Config::obtain('checkNodeIp'))->toBeFalse();
});

it('keeps the order of the old site over all protocols', function () {
    ($this->add)(
        ($this->node)('vmess', 1, ['order' => 5]),
        ($this->node)('vmess', 2, ['order' => 2]),
        ($this->node)('trojan', 3, ['order' => 9]),
        ($this->node)('trojan', 4, ['order' => 2]),
        ($this->node)('trojan', 5, ['parent_id' => 3]),
    );

    expect(Node::query()->orderBy('display_order')->pluck('name', 'display_order')->all())
        ->toBe([1 => 'trojan 5', 2 => 'vmess 2', 3 => 'trojan 4', 4 => 'vmess 1', 5 => 'trojan 3']);
});

it('gives a new number to all but one of the nodes that have the same', function () {
    ($this->add)(
        ($this->node)('v2node', 1),
        ($this->node)('trojan', 1),
        ($this->node)('trojan', 2, ['parent_id' => 1]),
        ($this->node)('vmess', 1),
        ($this->node)('vmess', 2),
    );

    expect(Node::query()->pluck('id', 'name')->all())->toEqual(['vmess 1' => 1, 'vmess 2' => 2, 'trojan 1' => 3, 'v2node 1' => 4, 'trojan 2' => 5])
        ->and(Node::query()->where('name', 'trojan 2')->value('parent_id'))->toBe(3)
        ->and(Config::obtain('uniproxy_node_ids'))->toEqual(['trojan:1' => 3, 'v2node:1' => 4]);
});

it('remembers the numbers of a large site', function () {
    $nodes = [];

    foreach (range(1, 300) as $id) {
        array_push($nodes, ($this->node)('vmess', $id), ($this->node)('trojan', $id));
    }

    ($this->add)(...$nodes);

    expect(Config::obtain('uniproxy_node_ids'))->toHaveCount(300)->toMatchArray(['trojan:300' => 600]);
});

it('remembers what else back ends call a node', function () {
    ($this->add)(
        ($this->node)('vmess', 5, ['also_asked_as' => ['vmess:1', ':1']]),
        ($this->node)('trojan', 6, ['also_asked_as' => ['trojan:6', ':6']]),
        ($this->node)('trojan', 7, ['also_asked_as' => ['trojan:2'], 'parent_id' => 6]),
    );

    expect(Config::obtain('uniproxy_node_ids'))->toEqual(['vmess:1' => 5, ':1' => 5]);
});

it('issues the key of a machine for each node that it runs', function () {
    $key = ['deployment' => 'xboard/machine-3', 'verifier' => hash('sha256', 'three')];
    ($this->add)(($this->node)('vmess', 5, ['own_key' => $key]), ($this->node)('trojan', 6, ['own_key' => $key]), ($this->node)('trojan', 7));

    expect(array_map(static fn (array $row): array => [$row['node_id'], $row['deployment']], NodeCredential::list(null, null, null, 'node', false)))
        ->toBe([[5, 'xboard/machine-3'], [6, 'xboard/machine-3']]);
});

it('has a node off that was', function () {
    ($this->add)(($this->node)('vmess', 5, ['is_off' => true]));

    expect(Node::query()->value('type'))->toBe(Node::OFF);
});

it('sets the rates by time of day', function () {
    ($this->add)(($this->node)('vmess', 5, ['rate_ranges' => [['start' => '08:00', 'end' => '18:30', 'rate' => 0.5]]]), ($this->node)('vmess', 6));
    [$by_day, $always] = Node::query()->orderBy('id')->get()->all();

    expect(array_slice(DynamicRate::ofDay($by_day), 7, 3))->toBe([1.5, 0.5, 0.5])
        ->and($always->only(['is_dynamic_rate', 'dynamic_rate_config']))->toBe(['is_dynamic_rate' => 0, 'dynamic_rate_config' => '{}']);
});

it('keeps the limit of a node and what is used of it', function () {
    ($this->add)(($this->node)('vmess', 5, ['traffic_limit' => 9000000000, 'traffic_used' => 8000000000]));

    expect(Node::query()->first()->only(['node_bandwidth_limit', 'node_bandwidth']))->toBe(['node_bandwidth_limit' => 9000000000, 'node_bandwidth' => 8000000000]);
});

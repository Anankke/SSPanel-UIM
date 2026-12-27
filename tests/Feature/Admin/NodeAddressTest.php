<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;

const NODE_ADDRESS_FORM = [
    'name' => 'behind a relay', 'node_group' => '0', 'server' => '192.0.2.1', 'traffic_rate' => '1', 'node_speedlimit' => '0',
    'type' => 'true', 'sort' => '14', 'node_class' => '0', 'node_bandwidth_limit' => '0', 'bandwidthlimit_resetday' => '0',
    'custom_config' => '{}',
];

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $this->save = fn (array $form): array => json_decode((string) $this->post('/admin/node', $form + NODE_ADDRESS_FORM)->getBody(), true);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

function resolveNodeIp(int $value): void
{
    Config::where('item', 'resolve_node_ip')->delete();
    DB::table('config')->insert(['item' => 'resolve_node_ip', 'value' => $value, 'class' => 'feature', 'type' => 'bool']);
}

function savedAddresses(array $answer): array
{
    ob_start();
    Cron::updateNodeIp();
    ob_end_clean();

    return Node::find($answer['node_id'])->only(['ipv4', 'ipv6']);
}

it('takes the addresses of a node from the address clients use', function () {
    resolveNodeIp(1);

    expect(savedAddresses(($this->save)(['ipv4' => '198.51.100.7'])))->toBe(['ipv4' => '192.0.2.1', 'ipv6' => '::1']);
});

it('leaves the addresses to the admin when it is told to', function () {
    resolveNodeIp(0);

    expect(savedAddresses(($this->save)(['ipv4' => '198.51.100.7', 'ipv6' => '2001:db8::7'])))
        ->toBe(['ipv4' => '198.51.100.7', 'ipv6' => '2001:db8::7'])
        ->and(savedAddresses(($this->save)(['name' => 'direct'])))->toBe(['ipv4' => '127.0.0.1', 'ipv6' => '::1'])
        ->and(($this->save)(['ipv4' => 'relay.example.com'])['ret'])->toBe(0);
});

it('reads addresses by their type and keeps the old ones when there is no answer', function (array $records, array $expected) {
    $node = new Node();
    $node->ipv4 = '198.51.100.7';
    $node->ipv6 = '2001:db8::7';
    $node->takeAddresses($records);

    expect([$node->ipv4, $node->ipv6])->toBe($expected);
})->with([
    'AAAA first' => [
        [['type' => 'AAAA', 'ipv6' => '2001:db8::1'], ['type' => 'A', 'ip' => '192.0.2.1']], ['192.0.2.1', '2001:db8::1'],
    ],
    'A only' => [[['type' => 'A', 'ip' => '192.0.2.1'], ['type' => 'A', 'ip' => '192.0.2.2']], ['192.0.2.1', '::1']],
    'no answer' => [[], ['198.51.100.7', '2001:db8::7']],
]);

it('says IPv6 only of a node that has such an address', function (string $ipv4, string $ipv6, int $type) {
    $node = new Node();
    $node->ipv4 = $ipv4;
    $node->ipv6 = $ipv6;

    expect($node->connection_type)->toBe($type);
})->with([
    'IPv4' => ['192.0.2.1', '::1', 0],
    'IPv6' => ['127.0.0.1', '2001:db8::1', 1],
    'both' => ['192.0.2.1', '2001:db8::1', 2],
    'none known' => ['127.0.0.1', '::1', 0],
]);

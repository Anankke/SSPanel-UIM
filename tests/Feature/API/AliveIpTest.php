<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\Node;
use App\Models\OnlineLog;
use App\Services\Node\NodeService;

beforeEach(function () {
    $this->node = new Node();
    $this->node->name = 'Alive IP Node';
    $this->node->server = 'alive.example.com';
    $this->node->password = bin2hex(random_bytes(32));
    $this->node->save();
});

afterEach(function () {
    OnlineLog::where('node_id', $this->node->id)->delete();
    $this->node->delete();
});

it('writes an address in the form the inet6 column reads back', function (string $ip) {
    $response = $this->post('/mod_mu/users/aliveip?node_id=' . $this->node->id . '&key=' . $_ENV['muKey'], [
        'data' => [['user_id' => 4000000, 'ip' => $ip]],
    ]);

    expect((string) $response->getBody())->toBe('{"ret":1,"msg":"ok"}')
        ->and(OnlineLog::where('node_id', $this->node->id)->pluck('ip')->all())->toBe([NodeService::normalizeIp($ip)]);
})->with([
    '203.0.113.5',
    '::ffff:203.0.113.5',
    '::FFFF:cb00:7105',
    '2001:DB8::0001',
    '2001:0db8:0000:0000:0000:0000:0000:0001',
    '2001:db8:0:0:1::1',
    '1:0:0:2:0:0:0:3',
    '64:ff9b::203.0.113.7',
    '::ffff:0:203.0.113.7',
    '::203.0.113.7',
    '::1:2',
    '::1',
    '::',
]);

it('keeps one row for each user and address, at the node that saw it last', function () {
    $report = fn (array $ips) => $this->post('/mod_mu/users/aliveip?node_id=' . $this->node->id . '&key=' . $_ENV['muKey'], [
        'data' => array_map(static fn (string $ip): array => ['user_id' => 4000000, 'ip' => $ip], $ips),
    ]);
    OnlineLog::query()->insert(['user_id' => 4000000, 'ip' => '::ffff:203.0.113.5', 'node_id' => 0, 'first_time' => 7, 'last_time' => 7]);
    $report(['203.0.113.6', '203.0.113.5', '::ffff:203.0.113.6']);
    $rows = OnlineLog::where('user_id', 4000000)->orderBy('ip')->get();

    expect($rows->pluck('ip')->all())->toBe(['::ffff:203.0.113.5', '::ffff:203.0.113.6'])
        ->and($rows->pluck('node_id')->unique()->all())->toBe([$this->node->id])
        ->and($rows[0]->first_time)->toBe(7)
        ->and($rows->min('last_time'))->toBeGreaterThan(time() - 60);
});

it('skips what is not an address', function () {
    $this->post('/mod_mu/users/aliveip?node_id=' . $this->node->id . '&key=' . $_ENV['muKey'], [
        'data' => [
            ['user_id' => 4000000, 'ip' => '203.0.113.300'],
            ['user_id' => 4000000, 'ip' => '203.0.113.8:443'],
            ['user_id' => 4000000, 'ip' => ''],
        ],
    ]);

    expect(OnlineLog::where('node_id', $this->node->id)->count())->toBe(0);
});

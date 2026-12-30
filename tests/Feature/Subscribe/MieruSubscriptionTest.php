<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group subscribe
 */

use App\Services\DB;
use App\Services\Subscribe;

beforeEach(function () {
    $this->env = $_ENV;
    DB::connection()->beginTransaction();
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
});

it('gives a Mieru node over UDP to mihomo only', function () {
    $user = nodeApiUser();
    $node = nodeApiNode(17, [
        'offset_port_node' => '8443',
        'transport' => 'UDP',
        'multiplexing' => 'MULTIPLEXING_HIGH',
        'traffic_pattern' => 'CAE=',
    ]);

    expect(array_column(yaml_parse(Subscribe::getContent($user, 'clash'))['proxies'], null, 'name')[$node->name])->toBe([
        'name' => $node->name,
        'type' => 'mieru',
        'server' => 'node.example.com',
        'port' => 8443,
        'transport' => 'UDP',
        'username' => $user->uuid,
        'password' => $user->uuid,
        'udp' => true,
        'multiplexing' => 'MULTIPLEXING_HIGH',
        'traffic-pattern' => 'CAE=',
    ])->and(Subscribe::getContent($user, 'singbox'))->not->toContain($node->name)
        ->and(Subscribe::getContent($user, 'v2ray'))->not->toContain($node->name);
});

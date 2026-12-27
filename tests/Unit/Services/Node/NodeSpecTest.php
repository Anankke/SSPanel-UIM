<?php

declare(strict_types=1);

use App\Services\Node\NodeSpec;

function nodeSpecHost(array $config, int $user, int $node = 7): mixed
{
    return (new NodeSpec($config))->host((object) ['id' => $node], (object) ['id' => $user]);
}

it('gives each user one of the hosts, by user and node id', function () {
    $config = ['hosts' => ['a.example.com', 'b.example.com', 'c.example.com']];

    expect(nodeSpecHost($config, 1))->toBe('c.example.com')
        ->and(nodeSpecHost($config, 2))->toBe('a.example.com')
        ->and(nodeSpecHost($config, 2, 8))->toBe('b.example.com');
});

it('keeps the host of a node that has one', function () {
    expect(nodeSpecHost(['host' => 'own.example.com', 'hosts' => ['a.example.com']], 1))->toBe('own.example.com')
        ->and(nodeSpecHost(['hosts' => []], 1))->toBeNull()
        ->and(nodeSpecHost(['hosts' => 'a.example.com'], 1))->toBeNull();
});

it('reads an empty host as none', function () {
    $spec = new NodeSpec(['host' => '', 'hosts' => ['a.example.com']]);
    $node = (object) ['id' => 7, 'server' => 'node.example.com'];

    expect($spec->host($node, (object) ['id' => 1]))->toBe('a.example.com')
        ->and($spec->certificateName($node))->toBe('a.example.com')
        ->and((new NodeSpec(['host' => '']))->certificateName($node))->toBe('node.example.com');
});

it('tells back ends on /mod_mu the transport that is written for Clash only', function () {
    $own = ['network' => 'ws', 'path' => '/own', 'ws-opts' => ['path' => '/x']];

    expect((new NodeSpec(['network' => 'ws', 'ws-opts' => ['path' => '/x']]))->modMuConfig()['path'])->toBe('/x')
        ->and((new NodeSpec(['network' => 'grpc', 'grpc_opts' => ['grpc-service-name' => 'svc']]))->modMuConfig()['servicename'])->toBe('svc')
        ->and((new NodeSpec($own))->modMuConfig())->toBe($own)
        ->and((new NodeSpec([]))->modMuConfig())->toBe([]);
});

it('writes switches and ports as strings for back ends on /mod_mu, however they are in the config', function (mixed $on, mixed $off, mixed $port) {
    $config = [
        'offset_port_node' => $port, 'offset_port_user' => $port, 'enable_vless' => $on, 'allow_insecure' => $off, 'alter_id' => $off,
        'enable_reality' => true, 'reality-opts' => ['proxy_protocol_ver' => 1], 'hysteria2' => ['version' => 2],
    ];

    expect((new NodeSpec($config, 11))->modMuConfig())->toBe([
        'offset_port_node' => '8443', 'offset_port_user' => '8443', 'enable_vless' => '1', 'allow_insecure' => '0', 'alter_id' => '0',
        'enable_reality' => true, 'reality-opts' => ['proxy_protocol_ver' => 1], 'hysteria2' => ['version' => 2],
    ]);
})->with([
    'booleans and a number' => [true, false, 8443],
    'numbers' => [1, 0, 8443],
    'strings' => ['1', '0', '8443'],
]);

it('gives VMess an alter ID of 0 on /mod_mu', function () {
    expect((new NodeSpec([], 11))->modMuConfig())->toBe(['alter_id' => '0'])
        ->and((new NodeSpec(['alter_id' => 2], 11))->modMuConfig())->toBe(['alter_id' => '2'])
        ->and((new NodeSpec([], 14))->modMuConfig())->toBe([]);
});

it('names the protocols the node APIs can carry', function (int $sort, array $config, ?string $protocol) {
    expect((new NodeSpec($config, $sort))->protocol())->toBe($protocol);
})->with([
    'multi-port Shadowsocks' => [0, [], null],
    'Shadowsocks 2022' => [1, ['server_key' => 'a2V5'], 'shadowsocks'],
    'Shadowsocks 2022 without a server key' => [1, [], null],
    'single-port Shadowsocks' => [1, ['method' => 'aes-128-gcm'], 'shadowsocks'],
    'single-port Shadowsocks with an unknown cipher' => [1, ['server_key' => 'a2V5', 'method' => 'rc4-md5'], null],
    'TUIC' => [2, [], null],
    'TUIC with the UUID for a password' => [2, ['user_key' => 'uuid'], 'tuic'],
    'VMess' => [11, [], 'vmess'],
    'VLESS' => [11, ['enable_vless' => '1'], 'vless'],
    'Trojan' => [14, [], 'trojan'],
    'Hysteria 2' => [15, [], 'hysteria2'],
    'AnyTLS' => [16, [], 'anytls'],
    'Mieru' => [17, [], 'mieru'],
]);

it('describes the listener of a node', function () {
    $ws = new NodeSpec([
        'offset_port_node' => '8080',
        'offset_port_user' => '443',
        'network' => 'websocket',
        'security' => 'xtls',
        'header' => ['type' => 'none', 'request' => ['path' => ['/legacy']]],
    ], 11);
    $reality = new NodeSpec([
        'enable_reality' => true,
        'reality-opts' => ['dest' => 'www.example.com:8443', 'server_names' => ['www.example.com'], 'short_ids' => ['']],
    ], 11);

    expect($ws->listenPort())->toBe(8080)
        ->and($ws->network())->toBe('ws')
        ->and($ws->networkSettings())->toBe(['path' => '/legacy'])
        ->and($ws->security())->toBe('tls')
        ->and($reality->security())->toBe('reality')
        ->and($reality->reality()['dest_host'])->toBe('www.example.com')
        ->and($reality->reality()['dest_port'])->toBe('8443')
        ->and((new NodeSpec([], 14))->security())->toBe('tls')
        ->and((new NodeSpec([], 11))->security())->toBe('none');
});

it('serves the REALITY name and short id that subscriptions hand out', function (?string $host, string $name) {
    $reality = (new NodeSpec([
        'host' => $host,
        'reality-opts' => ['server_names' => ['a.example.com', 'b.example.com'], 'short_ids' => ['01', '02']],
    ], 11))->reality();

    expect($reality['server_name'])->toBe($name)->and($reality['short_id'])->toBe('01');
})->with([[null, 'a.example.com'], ['b.example.com', 'b.example.com'], ['other.example.com', 'a.example.com']]);

it('takes the key of a Shadowsocks 2022 user from the uuid where the node says so', function (string $method, int $length) {
    $spec = new NodeSpec(['method' => $method, 'server_key' => 'a2V5', 'user_key' => 'uuid'], 1);
    $uuid = '0f8fad5b-d9cb-469f-a165-70867728950e';
    $user = (object) ['passwd' => 'password', 'uuid' => $uuid];

    expect([$spec->credential($user), $spec->ssUserKey($user)])->toBe([$uuid, base64_encode(substr($uuid, 0, $length))]);
})->with([['2022-blake3-aes-128-gcm', 16], ['2022-blake3-aes-256-gcm', 32]]);

it('gives Shadowsocks 2022 users a credential whose first bytes are their key', function (string $method, int $length) {
    $spec = new NodeSpec(['method' => $method, 'server_key' => 'a2V5'], 1);
    $user = (object) ['passwd' => 'password', 'uuid' => 'uuid'];

    expect(base64_encode(substr($spec->credential($user), 0, $length)))->toBe($spec->ssUserKey($user))
        ->and((new NodeSpec([], 14))->credential($user))->toBe('uuid');
})->with([['2022-blake3-aes-128-gcm', 16], ['2022-blake3-aes-256-gcm', 32]]);

it('lets the users of a single-port Shadowsocks node in with their uuid and no server key', function () {
    $spec = new NodeSpec(['method' => 'aes-256-gcm', 'server_key' => 'a2V5'], 1);
    $user = (object) ['passwd' => 'password', 'uuid' => 'uuid'];

    expect([$spec->credential($user), $spec->ssUserKey($user), $spec->ssClientPassword($user), $spec->ssServerKey()])
        ->toBe(['uuid', 'uuid', 'uuid', '']);
});

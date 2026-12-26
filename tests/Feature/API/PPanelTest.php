<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\DetectRule;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    OnlineLog::query()->delete();
    $this->users = [];
    $this->nodes = [];
    $this->node = function (int $sort, array $config = []): Node {
        return $this->nodes[] = nodeApiNode($sort, $config);
    };
    $this->user = function (array $attributes = []): User {
        return $this->users[] = nodeApiUser($attributes);
    };
    $this->ask = function (string $method, string $path, Node $node, array $body = [], array $headers = []): array {
        $query = '?secret_key=' . $_ENV['muKey'] . '&server_id=' . $node->id . '&protocol=trojan';
        $response = $this->json($method, $path . $query, $body, $headers);

        return [$response->getStatusCode(), (string) $response->getBody()];
    };
});

afterEach(function () {
    OnlineLog::query()->delete();
    DB::table('node_traffic_report')->delete();

    foreach ([...$this->users, ...$this->nodes] as $row) {
        $row->delete();
    }
});

it('describes the listener of a node', function (int $sort, array $config, array $listener) {
    $node = ($this->node)($sort, ['offset_port_node' => '8443', 'offset_port_user' => '443'] + $config);

    $response = $this->get("/v2/server/{$node->id}?secret_key=" . $_ENV['muKey']);
    $body = json_decode((string) $response->getBody(), true);

    expect($body['code'])->toBe(200)
        ->and($body['data']['push_interval'])->toBe(60)
        ->and($body['data']['pull_interval'])->toBe(60)
        ->and($body['data']['protocols'])->toBe([$listener])
        ->and($this->get("/v2/server/{$node->id}?secret_key=" . $_ENV['muKey'], [
            'If-None-Match' => 'W/' . $response->getHeaderLine('ETag'),
        ])->getStatusCode())->toBe(304);
})->with([
    'single-port Shadowsocks' => [
        1,
        ['method' => 'aes-128-gcm'],
        ['type' => 'shadowsocks', 'port' => 8443, 'enable' => true, 'cipher' => 'aes-128-gcm', 'server_key' => ''],
    ],
    'Shadowsocks 2022' => [
        1,
        ['method' => '2022-blake3-aes-256-gcm', 'server_key' => base64_encode('0123456789abcdef0123456789abcdef')],
        ['type' => 'shadowsocks', 'port' => 8443, 'enable' => true, 'cipher' => '2022-blake3-aes-256-gcm', 'server_key' => '0123456789abcdef0123456789abcdef'],
    ],
    'VMess' => [
        11,
        ['network' => 'ws', 'path' => '/ws'],
        ['type' => 'vmess', 'port' => 8443, 'enable' => true, 'security' => 'none', 'transport' => 'ws', 'path' => '/ws', 'service_name' => '', 'flow' => ''],
    ],
    'VLESS with REALITY' => [
        11,
        ['enable_vless' => '1', 'flow' => 'xtls-rprx-vision', 'enable_reality' => true, 'host' => 'b.example.com', 'reality-opts' => [
            'dest' => 'www.example.com:8443', 'server_names' => ['a.example.com', 'b.example.com'], 'private_key' => 'key', 'short_ids' => ['01', '02'],
        ]],
        [
            'type' => 'vless', 'port' => 8443, 'enable' => true, 'security' => 'reality', 'sni' => 'b.example.com',
            'reality_server_addr' => 'www.example.com', 'reality_server_port' => 8443, 'reality_private_key' => 'key', 'reality_short_id' => '01',
            'transport' => 'tcp', 'path' => '', 'service_name' => '', 'flow' => 'xtls-rprx-vision',
        ],
    ],
    'VLESS with encryption' => [
        11,
        ['enable_vless' => '1', 'vless_decryption' => 'mlkem768x25519plus.native.600s.' . str_repeat('s', 43)],
        [
            'type' => 'vless', 'port' => 8443, 'enable' => true, 'security' => 'none', 'transport' => 'tcp', 'path' => '', 'service_name' => '', 'flow' => '',
            'encryption' => 'mlkem768x25519plus', 'encryption_mode' => 'native', 'encryption_ticket' => '600s', 'encryption_server_padding' => '',
            'encryption_private_key' => str_repeat('s', 43),
        ],
    ],
    'Trojan' => [
        14,
        ['network' => 'grpc', 'servicename' => 'svc', 'host' => 'tls.example.com', 'cert_mode' => 'self'],
        [
            'type' => 'trojan', 'port' => 8443, 'enable' => true, 'security' => 'tls', 'sni' => 'tls.example.com', 'cert_mode' => 'self',
            'cert_dns_provider' => '', 'cert_dns_env' => '', 'transport' => 'grpc', 'path' => '', 'service_name' => 'svc', 'flow' => '',
        ],
    ],
    'Hysteria 2' => [
        15,
        ['host' => 'tls.example.com', 'hysteria2' => ['finalmask' => [
            'udp' => [['type' => 'salamander', 'settings' => ['password' => 'mask']]],
            'quicParams' => ['brutalUp' => '100 mbps', 'brutalDown' => '50 mbps'],
        ]]],
        [
            'type' => 'hysteria2', 'port' => 8443, 'enable' => true, 'security' => 'tls', 'sni' => '', 'cert_mode' => 'file',
            'cert_dns_provider' => '', 'cert_dns_env' => '', 'up_mbps' => 100, 'down_mbps' => 50, 'obfs' => 'salamander', 'obfs_password' => 'mask',
        ],
    ],
    'AnyTLS' => [
        16,
        ['host' => 'tls.example.com', 'padding_scheme' => ['stop=1', '0=30-30']],
        [
            'type' => 'anytls', 'port' => 8443, 'enable' => true, 'security' => 'tls', 'sni' => '', 'cert_mode' => 'file',
            'cert_dns_provider' => '', 'cert_dns_env' => '', 'padding_scheme' => "stop=1\n0=30-30",
        ],
    ],
]);

it('says why ppanel-node cannot run a node', function (int $sort, array $config) {
    $node = ($this->node)($sort, $config);

    expect(($this->ask)('GET', "/v2/server/{$node->id}", $node)[0])->toBe(422);
})->with([
    'a binary server_key' => [1, ['server_key' => base64_encode("\xff" . str_repeat('a', 15))]],
    'Mieru' => [17, []],
    'an HTTP header over tcp' => [11, ['network' => 'tcp', 'header' => ['type' => 'http']]],
]);

it('sends plain text audit rules as domain rules', function () {
    $rules = [];

    foreach ([1 => '(.*)\\.example\\.com', 2 => '474554'] as $type => $regex) {
        $rules[$type] = new DetectRule();
        $rules[$type]->name = 'ppanel';
        $rules[$type]->text = 'ppanel';
        $rules[$type]->regex = $regex;
        $rules[$type]->type = $type;
        $rules[$type]->save();
    }

    $node = ($this->node)(14);
    $block = json_decode(($this->ask)('GET', "/v2/server/{$node->id}", $node)[1], true)['data']['block'];

    foreach ($rules as $rule) {
        $rule->delete();
    }

    expect($block)->toContain('regex:(.*)\\.example\\.com')->not->toContain('regex:474554');
});

it('lists the users of a node with their limits', function () {
    $node = ($this->node)(14);
    $node->update(['node_speedlimit' => 50]);
    $user = ($this->user)(['node_speedlimit' => 100, 'node_iplimit' => 3]);

    [$status, $body] = ($this->ask)('GET', '/v1/server/user', $node);

    expect($status)->toBe(200)
        ->and(json_decode($body, true)['users'])
        ->toContain(['id' => $user->id, 'uuid' => $user->uuid, 'speed_limit' => 50, 'device_limit' => 3])
        ->and(Node::find($node->id)->node_heartbeat)->toBeGreaterThan(0)
        ->and(($this->ask)('GET', '/v1/server/user', ($this->node)(11))[0])->toBe(404);
});

it('counts the online addresses of each user', function () {
    $node = ($this->node)(14);
    $user = ($this->user)();

    expect(($this->ask)('GET', '/v1/server/alivelist', $node))->toBe([200, '{"alive":{}}'])
        ->and(($this->ask)('POST', '/v1/server/online', $node, ['users' => [
            ['uid' => $user->id, 'ip' => '203.0.113.1'],
            ['uid' => $user->id, 'ip' => '2001:db8::1'],
            ['uid' => 0, 'ip' => '203.0.113.1'],
        ]])[0])->toBe(200)
        ->and(($this->ask)('GET', '/v1/server/alivelist', $node)[1])->toBe('{"alive":{"' . $user->id . '":2}}')
        ->and(($this->ask)('POST', '/v1/server/online', $node, ['users' => [['uid' => $user->id]]])[0])->toBe(400);
});

it('bills a batch once however often it is sent', function () {
    $node = ($this->node)(14);
    $user = ($this->user)();
    $batch = ['traffic' => [['uid' => $user->id, 'upload' => 10, 'download' => 20]]];
    $headers = ['Idempotency-Key' => 'FQXK2HSYGBFZ6TNPYVDL7IGHPE'];

    expect(($this->ask)('POST', '/v1/server/push', $node, $batch, $headers))->toBe([200, '{"code":200,"msg":"success"}'])
        ->and(($this->ask)('POST', '/v1/server/push', $node, $batch, $headers)[0])->toBe(200)
        ->and(User::find($user->id)->u)->toBe(10)
        ->and(User::find($user->id)->d)->toBe(20);
});

it('rejects a malformed batch', function (array $body) {
    expect(($this->ask)('POST', '/v1/server/push', ($this->node)(14), $body)[0])->toBe(400);
})->with([
    'no traffic' => [['data' => []]],
    'a negative amount' => [['traffic' => [['uid' => 1, 'upload' => -1, 'download' => 0]]]],
    'no amount' => [['traffic' => [['uid' => 1]]]],
]);

it('gives out no more device slots than the limit of the user', function () {
    $node = ($this->node)(14);
    $user = ($this->user)(['node_iplimit' => 1]);
    $claim = fn (mixed $uid, mixed $ip): array => ($this->ask)('POST', '/v1/server/device', $node, ['uid' => $uid, 'ip' => $ip]);
    [$yes, $no] = [[200, '{"allowed":true,"ttl_seconds":90}'], [200, '{"allowed":false,"ttl_seconds":90}']];

    expect($claim($user->id, '203.0.113.1'))->toBe($yes)
        ->and($claim($user->id, '203.0.113.2'))->toBe($no)
        ->and($claim($user->id, '203.0.113.1'))->toBe($yes);

    OnlineLog::query()->update(['last_time' => time() - 91]);

    expect($claim($user->id, '203.0.113.2'))->toBe($yes)
        ->and($claim($user->id, 'not an address'))->toBe($no)
        ->and($claim((string) $user->id, '203.0.113.2'))->toBe($no)
        ->and($claim(4000000, '203.0.113.2'))->toBe($no);

    $user->update(['node_iplimit' => 0]);

    expect($claim($user->id, '203.0.113.3'))->toBe($yes);
});

it('accepts a status report', function () {
    expect(($this->ask)('POST', '/v1/server/status', ($this->node)(14), ['cpu' => 1.5, 'mem' => 2, 'disk' => 3])[0])->toBe(200);
});

it('refuses a wrong key, an unknown node and a TUIC node', function (string $method, string $path) {
    $node = ($this->node)(14);
    $uri = fn (string $key, int $id): string => str_replace('{id}', (string) $id, $path) . "?secret_key=$key&server_id=$id&protocol=trojan";

    expect($this->json($method, $uri('wrong', $node->id))->getStatusCode())->toBe(401)
        ->and((string) $this->json($method, $uri($_ENV['muKey'], 4000000))->getBody())->toBe('{"code":404,"msg":"Node not found."}')
        ->and($this->json($method, $uri($_ENV['muKey'], ($this->node)(2)->id))->getStatusCode())->toBe(404);
})->with([
    ['GET', '/v2/server/{id}'],
    ['GET', '/v1/server/user'],
    ['GET', '/v1/server/alivelist'],
    ['POST', '/v1/server/push'],
    ['POST', '/v1/server/online'],
    ['POST', '/v1/server/device'],
    ['POST', '/v1/server/status'],
]);

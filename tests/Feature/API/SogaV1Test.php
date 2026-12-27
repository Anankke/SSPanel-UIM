<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\DetectLog;
use App\Models\DetectRule;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\Node\NodeSpec;

beforeEach(function () {
    $this->rows = [];
    $this->node = function (int $sort, array $config = []): Node {
        return $this->rows[] = nodeApiNode($sort, $config);
    };
    $this->user = function (array $attributes = []): User {
        return $this->rows[] = nodeApiUser($attributes);
    };
    $this->ask = function (string $method, string $path, Node $node, string $type, array $body = []): array {
        $response = $this->json($method, "/api/v1/$path", $body, [
            'API-KEY' => $_ENV['muKey'], 'NODE-ID' => (string) $node->id, 'NODE-TYPE' => $type,
        ]);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    };
});

afterEach(function () {
    foreach ($this->rows as $row) {
        if ($row instanceof Node) {
            OnlineLog::where('node_id', $row->id)->delete();
            DetectLog::where('node_id', $row->id)->delete();
        }

        $row->delete();
    }
});

it('describes the listener of a node', function (int $sort, string $type, array $config, array $listener) {
    $node = ($this->node)($sort, ['offset_port_node' => '8443'] + $config);

    expect(($this->ask)('GET', 'node', $node, $type))->toBe([200, [
        'basic' => ['pull_interval' => 60, 'push_interval' => 60],
        'config' => ['port' => 8443, ...$listener],
    ]]);
})->with([
    'single-port Shadowsocks' => [
        1, 'shadowsocks', ['method' => 'aes-128-gcm'],
        ['cipher' => 'aes-128-gcm', 'password' => '', 'obfs' => 'plain'],
    ],
    'Shadowsocks 2022' => [
        1, 'shadowsocks', ['server_key' => 'a2V5'],
        ['cipher' => '2022-blake3-aes-128-gcm', 'password' => 'a2V5', 'obfs' => 'plain'],
    ],
    'VMess' => [
        11, 'vmess', ['network' => 'ws', 'path' => '/ws', 'security' => 'tls'],
        ['stream_type' => 'ws', 'path' => '/ws', 'tls_type' => 'tls'],
    ],
    'VMess with an HTTP header' => [
        11, 'vmess', ['network' => 'tcp', 'header' => ['type' => 'http', 'request' => ['path' => ['/x']]]],
        ['stream_type' => 'http', 'path' => '/x', 'tls_type' => 'none'],
    ],
    'VLESS with REALITY' => [
        11, 'vless',
        ['enable_vless' => '1', 'flow' => 'xtls-rprx-vision', 'enable_reality' => true, 'reality-opts' => [
            'dest' => 'www.example.com:8443', 'server_names' => ['a.example.com', 'b.example.com'], 'private_key' => 'key', 'short_ids' => ['01', '02'],
        ]],
        [
            'stream_type' => 'tcp', 'tls_type' => 'reality', 'flow' => 'xtls-rprx-vision', 'server_names' => ['a.example.com', 'b.example.com'],
            'private_key' => 'key', 'short_ids' => ['01', '02'], 'dest' => 'www.example.com:8443', 'decryption' => '',
        ],
    ],
    'VLESS with encryption' => [
        11, 'vless', ['enable_vless' => '1', 'vless_decryption' => 'mlkem768x25519plus.native.600s.' . str_repeat('s', 43)],
        ['stream_type' => 'tcp', 'tls_type' => 'none', 'flow' => '', 'decryption' => 'mlkem768x25519plus.native.600s.' . str_repeat('s', 43)],
    ],
    'Trojan' => [
        14, 'trojan', ['network' => 'grpc', 'servicename' => 'svc'],
        ['stream_type' => 'grpc', 'service_name' => 'svc', 'tls_type' => 'tls'],
    ],
    'Hysteria 2' => [
        15, 'hysteria', ['hysteria2' => ['finalmask' => ['udp' => [['type' => 'salamander', 'settings' => ['password' => 'mask']]]]]],
        ['obfs' => 'salamander', 'obfs_password' => 'mask', 'up_mbps' => 0, 'down_mbps' => 0],
    ],
    'AnyTLS' => [
        16, 'anytls', ['padding_scheme' => ['stop=1', '0=30-30']],
        ['tls_type' => 'tls', 'flow' => '', 'padding_scheme' => ['stop=1', '0=30-30']],
    ],
    'Mieru' => [17, 'mieru', [], ['transport' => 'TCP']],
]);

it('says that soga has no Mieru over UDP', function () {
    expect(($this->ask)('GET', 'node', ($this->node)(17, ['transport' => 'UDP']), 'mieru'))
        ->toBe([400, ['code' => 400, 'message' => 'soga only supports Mieru over TCP.']]);
});

it('does not serve a node of another type', function (string $path) {
    expect(($this->ask)('GET', $path, ($this->node)(14), 'vmess'))->toBe([400, ['code' => 400, 'message' => 'Node not found.']]);
})->with(['node', 'users']);

it('lists the users of a node with their credentials', function (int $sort, string $type, array $config, Closure $credential) {
    $node = ($this->node)($sort, $config);
    $user = ($this->user)(['node_speedlimit' => 100, 'node_iplimit' => 3]);

    expect(($this->ask)('GET', 'users', $node, $type)[1])->toContain([
        'id' => $user->id, ...$credential($user), 'speed_limit' => 100, 'device_limit' => 3, 'tcp_limit' => 0,
    ]);
})->with([
    'VMess' => [11, 'vmess', [], fn (User $user): array => ['uuid' => $user->uuid]],
    'Hysteria 2' => [15, 'hysteria', [], fn (User $user): array => ['password' => $user->uuid]],
    'Mieru' => [17, 'mieru', [], fn (User $user): array => ['username' => $user->uuid, 'password' => $user->uuid]],
    'AnyTLS' => [16, 'anytls', [], fn (User $user): array => ['password' => $user->uuid]],
    'single-port Shadowsocks' => [1, 'shadowsocks', ['method' => 'aes-128-gcm'], fn (User $user): array => ['password' => $user->uuid]],
    'Shadowsocks 2022' => [1, 'shadowsocks', ['server_key' => 'a2V5'], fn (User $user): array => [
        'password' => (new NodeSpec([], 1))->ssUserKey($user),
    ]],
]);

it('sends plain text audit rules and records their hits', function () {
    foreach ([1 => '(.*)\\.example\\.com', 2 => '474554'] as $type => $regex) {
        $rule = $rules[$type] = $this->rows[] = new DetectRule();
        $rule->name = $rule->text = 'soga';
        $rule->regex = $regex;
        $rule->type = $type;
        $rule->save();
    }

    $node = ($this->node)(14);
    $list = ($this->ask)('GET', 'audit_rules', $node, 'trojan')[1];

    expect($list)->toContain(['id' => $rules[1]->id, 'rule' => 'regexp:(.*)\\.example\\.com'])
        ->and(array_column($list, 'id'))->not->toContain($rules[2]->id)
        ->and(($this->ask)('POST', 'audit_log', $node, 'trojan', [['user_id' => 4000000, 'audit_id' => $rules[1]->id]]))
        ->toBe([200, ['code' => 0, 'message' => '']])
        ->and(DetectLog::where('node_id', $node->id)->get(['user_id', 'list_id'])->toArray())
        ->toBe([['user_id' => 4000000, 'list_id' => $rules[1]->id]]);
});

it('records traffic and online addresses', function () {
    $node = ($this->node)(14);
    $user = ($this->user)();

    expect(($this->ask)('POST', 'traffic', $node, 'trojan', [['id' => $user->id, 'u' => 10, 'd' => 20]]))
        ->toBe([200, ['code' => 0, 'message' => '']])
        ->and(User::find($user->id)->only(['u', 'd']))->toBe(['u' => 10, 'd' => 20])
        ->and(($this->ask)('POST', 'alive_ip', $node, 'trojan', [['id' => $user->id, 'ips' => ['203.0.113.1', '2001:db8::1']]])[1]['code'])->toBe(0)
        ->and(OnlineLog::where('user_id', $user->id)->count())->toBe(2);
});

it('has an empty white list and accepts a status report', function () {
    $node = ($this->node)(14);

    expect(($this->ask)('GET', 'white_list', $node, 'trojan'))->toBe([200, []])
        ->and(($this->ask)('POST', 'status', $node, 'trojan', ['cpu' => 1.5])[1]['code'])->toBe(0);
});

it('rejects a malformed report', function (string $path, array $row) {
    expect(($this->ask)('POST', $path, ($this->node)(14), 'trojan', [$row])[0])->toBe(400);
})->with([
    ['traffic', ['id' => 1, 'u' => -1, 'd' => 0]],
    ['alive_ip', ['id' => 1]],
    ['audit_log', ['user_id' => 1]],
]);

it('refuses a wrong key, an unknown node and a TUIC node without a 404', function (string $method, string $path) {
    $ask = fn (string $key, int $id): int => $this->json($method, "/api/v1/$path", [], [
        'API-KEY' => $key, 'NODE-ID' => (string) $id, 'NODE-TYPE' => 'trojan',
    ])->getStatusCode();

    expect($ask('wrong', ($this->node)(14)->id))->toBe(401)
        ->and($ask($_ENV['muKey'], 4000000))->toBe(400)
        ->and($ask($_ENV['muKey'], ($this->node)(2)->id))->toBe(400);
})->with([
    ['GET', 'node'],
    ['GET', 'users'],
    ['GET', 'audit_rules'],
    ['GET', 'white_list'],
    ['POST', 'traffic'],
    ['POST', 'alive_ip'],
    ['POST', 'audit_log'],
    ['POST', 'status'],
]);

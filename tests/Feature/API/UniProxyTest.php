<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\Config;
use App\Models\DetectRule;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\DB;
use App\Services\Node\NodeCredential;
use Ramsey\Uuid\Uuid;

const UNIPROXY = '/api/v1/server/UniProxy/';

beforeEach(function () {
    DB::connection()->beginTransaction();
    DetectRule::query()->delete();
    User::query()->delete();
    OnlineLog::query()->delete();

    $this->node = nodeApiNode(14, ['offset_port_node' => '8443', 'host' => 'cdn.example.com'], ['traffic_rate' => 2, 'node_speedlimit' => 100]);
    $this->ask = fn (string $path, array $query = [], array $headers = []) => $this->get(
        $path . '?' . http_build_query($query + ['node_id' => $this->node->id, 'token' => $_ENV['muKey']]),
        $headers
    );
    $this->read = fn (string $path, array $query = []): array => json_decode((string) ($this->ask)($path, $query)->getBody(), true);
    $this->send = function (string $path, string $body): array {
        $request = $this->createRequest('POST', "$path?node_id={$this->node->id}&token={$_ENV['muKey']}")
            ->withHeader('Content-Type', 'application/json');
        $request->getBody()->write($body);
        $response = $this->app->handle($request);

        return [$response->getStatusCode(), (string) $response->getBody()];
    };
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('refuses a wrong token', function (string $method, string $path) {
    $response = $this->json($method, "$path?node_id={$this->node->id}&token=wrong");

    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response->getBody())->toBe('{"message":"Invalid request."}');
})->with([
    ['GET', UNIPROXY . 'config'],
    ['GET', UNIPROXY . 'user'],
    ['GET', UNIPROXY . 'alivelist'],
    ['POST', UNIPROXY . 'push'],
    ['POST', UNIPROXY . 'alive'],
    ['POST', UNIPROXY . 'status'],
    ['GET', '/api/v2/server/config'],
    ['POST', '/api/v2/server/handshake'],
    ['POST', '/api/v2/server/report'],
]);

it('serves a node only as the protocol it runs', function () {
    $tuic = nodeApiNode(2, []);
    $status = fn (array $query): int => ($this->ask)(UNIPROXY . 'config', $query)->getStatusCode();

    expect($status([]))->toBe(200)
        ->and($status(['node_type' => 'trojan']))->toBe(200)
        ->and($status(['node_type' => 'v2node']))->toBe(200)
        ->and($status(['node_type' => 'vmess']))->toBe(404)
        ->and($status(['node_type' => ['trojan']]))->toBe(404)
        ->and($status(['node_id' => $tuic->id]))->toBe(404)
        ->and($status(['node_id' => 999999999]))->toBe(404);
});

it('describes a REALITY listener to each backend in the form it reads', function () {
    $this->node = nodeApiNode(11, [
        'enable_vless' => '1',
        'offset_port_node' => '8443',
        'flow' => 'xtls-rprx-vision',
        'enable_reality' => true,
        'reality-opts' => [
            'dest' => 'cover.example.com:8443',
            'server_names' => ['a.example.com', 'b.example.com'],
            'private_key' => 'key',
            'short_ids' => ['ab', 'cd'],
        ],
        'host' => 'b.example.com',
    ]);

    expect(($this->read)('/api/v2/server/config', ['node_type' => 'v2node']))->toMatchArray([
        'protocol' => 'vless',
        'listen_ip' => '0.0.0.0',
        'server_port' => 8443,
        'network' => 'tcp',
        'network_settings' => [],
        'flow' => 'xtls-rprx-vision',
        'tls' => 2,
        'tls_settings' => [
            'server_names' => ['a.example.com', 'b.example.com'],
            'dest' => 'cover.example.com',
            'server_port' => '8443',
            'private_key' => 'key',
            'short_ids' => ['ab', 'cd'],
            'xver' => '0',
        ],
    ])->and(($this->read)(UNIPROXY . 'config'))->toMatchArray([
        'protocol' => 'vless',
        'tls' => 2,
        'tlsSettings' => [
            'server_name' => 'b.example.com',
            'dest' => 'cover.example.com',
            'server_port' => '8443',
            'private_key' => 'key',
            'short_id' => 'ab',
            'xver' => '0',
        ],
        'tls_settings' => [
            'server_name' => 'b.example.com',
            'dest' => 'cover.example.com:8443',
            'private_key' => 'key',
            'short_id' => 'ab',
        ],
    ]);
});

it('takes the number that a node had on the site it came from, together with its protocol', function () {
    $vmess = nodeApiNode(11, ['offset_port_node' => '1001']);
    siteSetting('uniproxy_node_ids', ['trojan:' . $vmess->id => $this->node->id]);
    $port = fn (string $type): ?int => ($this->read)(UNIPROXY . 'config', ['node_type' => $type, 'node_id' => $vmess->id])['server_port'] ?? null;

    expect([$port('trojan'), $port('vmess'), $port('v2ray'), $port('vless')])->toBe([8443, 1001, 1001, null]);
});

it('takes such a number without a protocol, as Xboard does', function () {
    $other = nodeApiNode(11, ['offset_port_node' => '1001']);
    siteSetting('uniproxy_node_ids', [':' . $other->id => $this->node->id, ':hk-01' => $other->id]);
    $port = fn (int|string $id): ?int => ($this->read)(UNIPROXY . 'config', ['node_id' => $id])['server_port'] ?? null;

    expect([$port($other->id), $port('hk-01'), $port($this->node->id)])->toBe([8443, 1001, 8443]);
});

it('gives Xboard-Node what custom_config has in its own words', function () {
    $own = [
        'multiplex' => ['enabled' => true, 'padding' => true],
        'custom_outbounds' => [['tag' => 'us', 'protocol' => 'socks', 'settings' => ['port' => 1080]]],
        'custom_routes' => [['domain_suffix' => ['openai.com'], 'outbound' => 'us']],
        'cert_config' => ['cert_mode' => 'content', 'cert_content' => 'PEM', 'key_content' => 'KEY'],
    ];
    $this->node = nodeApiNode(14, $own);

    expect(($this->read)(UNIPROXY . 'config'))->toMatchArray($own);
});

it('sends a server key for Shadowsocks 2022 only', function (string $method, string $key) {
    $this->node = nodeApiNode(1, ['method' => $method, 'server_key' => 'a2V5']);

    expect(($this->read)('/api/v2/server/config'))->toMatchArray(['protocol' => 'shadowsocks', 'cipher' => $method, 'server_key' => $key]);
})->with([['2022-blake3-aes-128-gcm', 'a2V5'], ['aes-128-gcm', '']]);

it('sends the VLESS decryption whole and in parts', function () {
    $key = str_repeat('s', 43);
    $decryption = "mlkem768x25519plus.xorpub.600s.100-111-1111.75-0-111.$key";
    $this->node = nodeApiNode(11, ['enable_vless' => '1', 'vless_decryption' => $decryption]);

    expect(($this->read)('/api/v2/server/config'))->toMatchArray([
        'decryption' => $decryption,
        'encryption' => 'mlkem768x25519plus',
        'encryption_settings' => [
            'mode' => 'xorpub',
            'ticket' => '600s',
            'server_padding' => '100-111-1111.75-0-111',
            'private_key' => $key,
        ],
    ]);
});

it('always names the transport of a Mieru node', function (array $config, array $listener) {
    $this->node = nodeApiNode(17, $config);

    expect(($this->read)(UNIPROXY . 'config'))->toMatchArray(['protocol' => 'mieru', 'tls' => 0, ...$listener]);
})->with([
    [[], ['transport' => 'TCP', 'traffic_pattern' => '']],
    [['transport' => 'UDP', 'traffic_pattern' => 'CAE='], ['transport' => 'UDP', 'traffic_pattern' => 'CAE=']],
]);

it('sends the padding scheme of an AnyTLS node that has one', function () {
    $config = ['offset_port_node' => '8443', 'host' => 'sni.example.com'];
    $this->node = nodeApiNode(16, $config);

    expect(($this->read)(UNIPROXY . 'config'))->toMatchArray(['protocol' => 'anytls', 'tls' => 1, 'server_name' => 'sni.example.com'])
        ->not->toHaveKey('padding_scheme');

    $this->node = nodeApiNode(16, $config + ['padding_scheme' => ['stop=1', '0=30-30']]);

    expect(($this->read)('/api/v2/server/config')['padding_scheme'])->toBe(['stop=1', '0=30-30']);
});

it('names Hysteria 2 the way each backend does', function () {
    $this->node = nodeApiNode(15, ['hysteria2' => ['finalmask' => [
        'quicParams' => ['brutalUp' => '100 mbps'],
        'udp' => [['type' => 'salamander', 'settings' => ['password' => 'secret']]],
    ]]]);
    $common = ['up_mbps' => 100, 'down_mbps' => 0, 'ignore_client_bandwidth' => false, 'obfs' => 'salamander', 'tls' => 1];

    expect(($this->read)('/api/v2/server/config'))
        ->toMatchArray(['protocol' => 'hysteria2', 'obfs_password' => 'secret', ...$common])
        ->and(($this->read)(UNIPROXY . 'config', ['node_type' => 'hysteria']))->toBe(($this->read)(UNIPROXY . 'config', ['node_type' => 'hysteria2']))
        ->and(($this->read)(UNIPROXY . 'config', ['node_type' => 'hysteria2']))
        ->toMatchArray(['protocol' => 'hysteria', 'version' => 2, 'obfs-password' => 'secret', ...$common])
        ->not->toHaveKey('obfs_password');
});

it('sends transport settings as an object, under one name only', function () {
    expect((string) ($this->ask)(UNIPROXY . 'config')->getBody())
        ->toContain('"networkSettings":{}')->not->toContain('network_settings')
        ->and((string) ($this->ask)('/api/v2/server/config')->getBody())
        ->toContain('"network_settings":{}')->not->toContain('networkSettings');
});

it('leaves the certificate to the node unless the panel has one', function () {
    $v2node = ($this->read)('/api/v2/server/config')['tls_settings'];
    $xboard = ($this->read)(UNIPROXY . 'config')['cert_config'];

    $this->node = nodeApiNode(14, [
        'host' => 'cdn.example.com',
        'cert_mode' => 'dns',
        'cert_dns_provider' => 'cloudflare',
        'cert_dns_env' => 'CF_TOKEN=a=b,CF_ZONE=c',
    ]);

    expect($v2node)->toMatchArray(['server_name' => 'cdn.example.com', 'cert_mode' => 'file', 'cert_file' => ''])
        ->and($xboard)->toBeNull()
        ->and(($this->read)('/api/v2/server/config')['tls_settings']['dns_env'])->toBe('CF_TOKEN=a=b,CF_ZONE=c')
        ->and(($this->read)(UNIPROXY . 'config')['cert_config'])->toMatchArray([
            'cert_mode' => 'dns',
            'domain' => 'cdn.example.com',
            'dns_provider' => 'cloudflare',
            'dns_env' => ['CF_TOKEN' => 'a=b', 'CF_ZONE' => 'c'],
        ]);
});

it('turns plain text audit rules into block routes', function () {
    foreach ([['(a|b)\\/c/d\.com', 1], ['^(?!lab)x', 1], ['hex', 2]] as [$regex, $type]) {
        $rule = new DetectRule();
        $rule->regex = $regex;
        $rule->type = $type;
        $rule->save();
    }

    $config = ($this->read)(UNIPROXY . 'config');

    expect(array_column($config['routes'], 'match'))->toBe([['regexp:(a|b)\x2fc\x2fd\.com']])
        ->and($config['routes'][0]['action'])->toBe('block')
        ->and($config['custom_route_rules'])->toBe([
            ['match' => ['domains' => ['regexp:(a|b)\x2fc\x2fd\.com']], 'action' => ['type' => 'block']],
        ]);
});

it('answers 304 while nothing has changed', function (string $path) {
    nodeApiUser();
    $etag = ($this->ask)($path)->getHeaderLine('ETag');

    expect(($this->ask)($path, [], ['If-None-Match' => $etag])->getStatusCode())->toBe(304)
        ->and(($this->ask)($path, [], ['If-None-Match' => 'W/' . $etag])->getStatusCode())->toBe(304);

    nodeApiUser();
    $this->node->update(['custom_config' => '{}']);

    expect(($this->ask)($path, [], ['If-None-Match' => $etag])->getStatusCode())->toBe(200);
})->with([UNIPROXY . 'config', UNIPROXY . 'user', '/api/v2/server/config']);

it('lists the users of a node and notes its heartbeat', function () {
    $user = nodeApiUser(['node_speedlimit' => 50, 'node_iplimit' => 3]);
    nodeApiUser(['account_standing' => 'banned_manual']);

    expect(($this->read)(UNIPROXY . 'user'))->toBe(['users' => [
        ['id' => $user->id, 'uuid' => $user->uuid, 'speed_limit' => 50, 'device_limit' => 3],
    ]])->and(Node::find($this->node->id)->node_heartbeat)->toBeGreaterThan(0);
});

it('replaces an empty user list, which some backends take for no change', function () {
    $user = nodeApiUser();
    $this->node->update(['node_bandwidth_limit' => 1, 'node_bandwidth' => 1]);

    $users = ($this->read)(UNIPROXY . 'user')['users'];
    $etag = ($this->ask)(UNIPROXY . 'user')->getHeaderLine('ETag');

    expect($users)->toHaveCount(1)
        ->and($users[0]['id'])->toBe(0)
        ->and(Uuid::isValid($users[0]['uuid']))->toBeTrue()
        ->and($users[0]['uuid'])->not->toBe($user->uuid)
        ->and(($this->ask)(UNIPROXY . 'user', [], ['If-None-Match' => $etag])->getStatusCode())->toBe(304);

    $_ENV['muKey'] = 'another-key';

    expect(($this->read)(UNIPROXY . 'user')['users'][0]['uuid'])->not->toBe($users[0]['uuid']);

    $this->node = nodeApiNode(1, ['server_key' => 'a2V5'], ['node_bandwidth_limit' => 1, 'node_bandwidth' => 1]);

    expect(($this->read)(UNIPROXY . 'user')['users'][0]['uuid'])->toMatch('/^[0-9a-f]{64}$/');
});

it('counts the addresses of each user', function () {
    expect((string) ($this->ask)(UNIPROXY . 'alivelist')->getBody())->toBe('{"alive":{}}');

    ($this->send)(UNIPROXY . 'alive', '{"7":["203.0.113.5","2001:db8::1"]}');

    expect((string) ($this->ask)(UNIPROXY . 'alivelist')->getBody())->toBe('{"alive":{"7":2}}');
});

it('bills reported traffic', function (string $path, string $body) {
    $user = nodeApiUser();

    expect(($this->send)($path, str_replace('UID', (string) $user->id, $body)))->toBe([200, '{"data":true}'])
        ->and(User::find($user->id)->u)->toBe(20)
        ->and(User::find($user->id)->d)->toBe(40)
        ->and(Node::find($this->node->id)->node_bandwidth)->toBe(30);
})->with([
    'v2node and V2bX' => [UNIPROXY . 'push', '{"UID":[10,20]}'],
    'with the token in the body' => [UNIPROXY . 'push', '{"UID":[10,20],"token":"test_key_123","node_type":"trojan"}'],
    'Xboard-Node' => ['/api/v2/server/report', '{"traffic":{"UID":[10,20]},"alive":{"UID":["203.0.113.5"]},"online":{"UID":1},"status":{"cpu":1}}'],
]);

it('takes a report without data', function (string $path, string $body) {
    expect(($this->send)($path, $body))->toBe([200, '{"data":true}']);
})->with([
    [UNIPROXY . 'push', '{}'],
    [UNIPROXY . 'push', '[]'],
    [UNIPROXY . 'alive', '{}'],
    [UNIPROXY . 'alive', '[]'],
    [UNIPROXY . 'status', '{"cpu":1.5,"mem":{"total":2,"used":1}}'],
    ['/api/v2/server/report', '{"status":{"cpu":1}}'],
]);

it('records nothing of a malformed report', function (string $path, string $body) {
    $user = nodeApiUser();

    expect(($this->send)($path, str_replace('UID', (string) $user->id, $body)))->toBe([400, '{"message":"Invalid data."}'])
        ->and(User::find($user->id)->u)->toBe(0)
        ->and(OnlineLog::where('user_id', $user->id)->count())->toBe(0);
})->with([
    [UNIPROXY . 'push', 'not json'],
    [UNIPROXY . 'push', '{"UID":[10,20],"999999999":[10,-1]}'],
    [UNIPROXY . 'push', '[[10,20],[10,20]]'],
    [UNIPROXY . 'alive', '{"UID":["203.0.113.5",1]}'],
    ['/api/v2/server/report', '{"traffic":{"UID":[10]},"alive":{"UID":["203.0.113.5"]}}'],
]);

it('sends Xboard-Node to polling, with the token in the body', function () {
    $response = $this->post('/api/v2/server/handshake', ['token' => $_ENV['muKey'], 'node_id' => $this->node->id]);

    expect((string) $response->getBody())
        ->toBe('{"websocket":{"enabled":false},"settings":{"push_interval":60,"pull_interval":60}}');
});

it('bills by the time of day, and outside of the ranges at the usual rate', function (string $start, string $end, int $billed) {
    $this->node->update(['is_dynamic_rate' => 1, 'dynamic_rate_type' => 2, 'dynamic_rate_config' => json_encode(['ranges' => [
        ['start' => date('H:i', strtotime($start)), 'end' => date('H:i', strtotime($end)), 'rate' => 3],
    ]])]);
    $user = nodeApiUser();
    ($this->send)(UNIPROXY . 'push', json_encode([$user->id => [0, 1000]]));

    expect($user->refresh()->d)->toBe($billed);
})->with([
    'inside' => ['00:00', '23:59', 3000],
    'outside' => ['+12 hours', '+12 hours', 2000],
]);

it('serves TUIC when the password is the UUID', function () {
    $this->node = nodeApiNode(2, ['offset_port_node' => '8443', 'host' => 'cdn.example.com', 'user_key' => 'uuid', 'congestion_control' => 'cubic', 'zero_rtt_handshake' => 0]);
    $user = nodeApiUser();

    expect(($this->read)(UNIPROXY . 'config', ['node_type' => 'tuic']))
        ->toMatchArray(['protocol' => 'tuic', 'server_port' => 8443, 'server_name' => 'cdn.example.com', 'tls' => 1, 'congestion_control' => 'cubic', 'zero_rtt_handshake' => false])
        ->and(($this->read)('/api/v2/server/config')['tls_settings']['server_name'])->toBe('cdn.example.com')
        ->and(array_column(($this->read)(UNIPROXY . 'user')['users'], 'uuid'))->toBe([$user->uuid])
        ->and(($this->read)('/mod_mu/users', ['key' => $_ENV['muKey']])['data'][0]['passwd'])->toBe($user->uuid);
});

describe('for a machine', function () {
    beforeEach(function () {
        $this->hidden = nodeApiNode(11, ['offset_port_node' => '8444'], ['type' => 0]);
        $tuic = nodeApiNode(2, []);
        $this->issue = fn (Node $node) => NodeCredential::issue($node->id, 'xboard/machine-3', 'node', hash('sha256', 'three'), time());
        array_map($this->issue, [$this->node, $this->hidden, $tuic]);
        $this->post = function (string $path, array $body): array {
            $request = $this->createRequest('POST', '/api/v2/server/' . $path)->withHeader('Content-Type', 'application/json');
            $request->getBody()->write(json_encode($body + ['machine_id' => 3, 'token' => 'three']));
            $response = $this->app->handle($request);

            return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
        };
        $this->names = fn (): array => array_column(($this->post)('machine/nodes', [])[1]['nodes'], 'type', 'id');
    });

    it('lists its nodes', function () {
        expect(($this->post)('machine/nodes', []))->toBe([200, [
            'nodes' => [
                ['id' => $this->node->id, 'type' => 'trojan', 'name' => $this->node->name],
                ['id' => $this->hidden->id, 'type' => 'vmess', 'name' => $this->hidden->name],
            ],
            'base_config' => ['push_interval' => 60, 'pull_interval' => 60],
        ]]);
    });

    it('lists nothing once its key is revoked, and answers a key that it does not know with an error', function () {
        NodeCredential::revokeByDeployment('xboard/machine-3', $this->node->id, null, time());
        expect(($this->names)())->toBe([$this->hidden->id => 'vmess']);

        NodeCredential::revokeByDeployment('xboard/machine-3', null, null, time());
        expect(($this->post)('machine/nodes', [])[1]['nodes'])->toBe([])
            ->and(($this->post)('machine/nodes', ['token' => 'four'])[0])->toBe(401)
            ->and(($this->post)('machine/nodes', ['token' => $_ENV['muKey']])[0])->toBe(401)
            ->and(($this->post)('machine/status', ['token' => 'four'])[0])->toBe(401);
    });

    it('takes its token from the query too', function () {
        $status = fn (string $token): int => $this->json('POST', '/api/v2/server/machine/nodes?machine_id=3&token=' . $token)->getStatusCode();

        expect($status('three'))->toBe(200)->and($status('four'))->toBe(401);
    });

    it('takes what it sends without a node', function () {
        expect(($this->post)('handshake', [])[0])->toBe(200)
            ->and(($this->post)('handshake', ['token' => 'four'])[0])->toBe(401)
            ->and(($this->post)('machine/status', ['cpu' => 1.5]))->toBe([200, ['data' => true]]);
    });

    it('serves each of its nodes by the number here', function () {
        Config::set('uniproxy_node_ids', [':' . $this->hidden->id => $this->node->id]);
        $query = ['machine_id' => 3, 'token' => 'three', 'node_id' => $this->hidden->id];
        $config = ($this->read)('/api/v2/server/config', $query);

        expect($config['protocol'])->toBe('vmess')
            ->and($config['server_port'])->toBe(8444)
            ->and($config)->toHaveKey('networkSettings')
            ->and(($this->read)('/api/v2/server/user', $query))->toHaveKey('users')
            ->and(($this->post)('report', ['node_id' => $this->hidden->id, 'traffic' => []])[0])->toBe(200)
            ->and(($this->ask)('/api/v2/server/config', ['node_id' => 999999999] + $query)->getStatusCode())->toBe(401);
    });
});

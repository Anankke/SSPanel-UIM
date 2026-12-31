<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group subscribe
 */

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\DB;
use App\Services\Node\NodeSpec;
use App\Services\Subscribe;

function clashTrojanNode(string $name, int $class = 0): Node
{
    $node = new Node();
    $node->name = $name;
    $node->server = 'jp.example.com';
    $node->password = bin2hex(random_bytes(32));
    $node->type = 1;
    $node->sort = 14;
    $node->node_class = $class;
    $node->custom_config = '{}';
    $node->save();

    return $node;
}

beforeEach(function (): void {
    DB::connection()->beginTransaction();
    $this->env = $_ENV;
    $_ENV['Clash_Config'] = ['external-controller' => '127.0.0.1:9090'];
    $_ENV['Clash_Group_Indexes'] = [];
    $_ENV['Clash_Group_Config'] = [];
    $_ENV['SingBox_Config'] = ['outbounds' => []];
    $this->user = new User();
    $this->user->id = 1;
    $this->user->uuid = '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34';
    $this->user->class = 0;
    $this->user->node_group = 0;
    $this->user->is_admin = 0;
});

afterEach(function (): void {
    DB::connection()->rollBack();
    $_ENV = $this->env;
});

it('gives the control port of a Clash profile a secret of its user', function (): void {
    $secret = yaml_parse(Subscribe::getContent($this->user, 'clash'))['secret'];
    $this->user->uuid = '0c9b8a7f-1111-4222-8333-444455556666';

    expect($secret)->toMatch('/\A[0-9a-f]{32}\z/')
        ->and(yaml_parse(Subscribe::getContent($this->user, 'clash'))['secret'])->not->toBe($secret);
});

it('keeps the secret a site has set', function (): void {
    $_ENV['Clash_Config']['secret'] = 'set by the site';

    expect(yaml_parse(Subscribe::getContent($this->user, 'clash'))['secret'])->toBe('set by the site');
});

it('lists nodes by name, where a group wants them', function (): void {
    $_ENV['Clash_Group_Indexes'] = [0];
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [
        ['name' => 'end', 'type' => 'select', 'proxies' => ['DIRECT']],
        ['name' => 'between', 'type' => 'select', 'proxies' => ['DIRECT', '{nodes}', 'REJECT']],
        ['name' => 'none', 'type' => 'select', 'proxies' => ['end']],
    ]];
    $this->user->class = 2;
    $nodes = [clashTrojanNode('B free', 0), clashTrojanNode('A paid', 2)];

    try {
        expect(yaml_parse(Subscribe::getContent($this->user, 'clash'))['proxy-groups'])->toBe([
            ['name' => 'end', 'type' => 'select', 'proxies' => ['DIRECT', 'A paid', 'B free']],
            ['name' => 'between', 'type' => 'select', 'proxies' => ['DIRECT', 'A paid', 'B free', 'REJECT']],
            ['name' => 'none', 'type' => 'select', 'proxies' => ['end']],
        ]);
    } finally {
        Node::destroy(array_column($nodes, 'id'));
    }
});

it('puts nodes into a group by their name', function (): void {
    $_ENV['Clash_Config'] = ['proxies' => [['name' => 'own', 'type' => 'direct']]];
    $_ENV['Clash_Group_Indexes'] = [0];
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [
        ['name' => 'some', 'type' => 'select', 'proxies' => ['DIRECT', '{nodes:/hk|香港/i}', '{nodes:/fast/}']],
        ['name' => 'nobody', 'type' => 'url-test', 'proxies' => ['{nodes:/JP/}']],
    ]];
    $nodes = [clashTrojanNode('HK fast'), clashTrojanNode('US fast'), clashTrojanNode('香港'), clashTrojanNode('SG')];

    try {
        $clash = yaml_parse(Subscribe::getContent($this->user, 'clash'));

        expect(array_column($clash['proxy-groups'], 'proxies', 'name'))->toBe([
            'some' => ['DIRECT', 'HK fast', '香港', 'US fast'],
            'nobody' => ['REJECT'],
        ])->and(array_column($clash['proxies'], 'name'))->toBe(['own', 'HK fast', 'SG', 'US fast', '香港']);
    } finally {
        Node::destroy(array_column($nodes, 'id'));
    }
});

it('tells clients whose handshake to copy and to take any certificate, when the node says so', function (): void {
    importTestSettings();
    Config::set('enable_trojan_sub', 1);
    $plain = clashTrojanNode('A');
    $node = clashTrojanNode('B');
    $node->custom_config = '{"allow_insecure":true,"fingerprint":"random"}';
    $node->save();

    try {
        $clash = array_column(yaml_parse(Subscribe::getContent($this->user, 'clash'))['proxies'], null, 'name');
        $singbox = array_column(json_decode(Subscribe::getContent($this->user, 'singbox'), true)['outbounds'], null, 'tag');
        $links = explode(PHP_EOL, Subscribe::getContent($this->user, 'trojan'));

        expect($clash['B']['client-fingerprint'])->toBe('random')
            ->and($clash['A'])->not->toHaveKey('client-fingerprint')
            ->and($singbox['B']['tls']['utls'])->toBe(['enabled' => true, 'fingerprint' => 'random'])
            ->and($singbox['A']['tls'])->not->toHaveKey('utls')
            ->and($links[0])->toContain('&allowInsecure=0&insecure=0&')
            ->and($links[1])->toContain('&allowInsecure=1&insecure=1&');
    } finally {
        Node::destroy([$plain->id, $node->id]);
    }
});

it('tells clients the transport of a Trojan node from the keys that other protocols use too', function (array $config, array $expected): void {
    $node = clashTrojanNode('A');
    $node->custom_config = json_encode(['host' => 'sni.example.com'] + $config);
    $node->save();

    try {
        expect(yaml_parse(Subscribe::getContent($this->user, 'clash'))['proxies'][0])->toMatchArray($expected);
    } finally {
        $node->delete();
    }
})->with([
    'WebSocket' => [
        ['network' => 'ws', 'path' => '/x'],
        ['network' => 'ws', 'ws-opts' => ['path' => '/x', 'headers' => ['Host' => 'sni.example.com']]],
    ],
    'HTTPUpgrade behind another Host' => [
        ['network' => 'httpupgrade', 'path' => '/x', 'network_settings' => ['host' => 'cdn.example.com']],
        ['network' => 'ws', 'ws-opts' => ['path' => '/x', 'headers' => ['Host' => 'cdn.example.com'], 'v2ray-http-upgrade' => true]],
    ],
    'options for Clash, which come first' => [
        ['network' => 'ws', 'path' => '/x', 'ws-opts' => ['path' => '/y', 'headers' => ['Host' => 'own.example.com']]],
        ['network' => 'ws', 'ws-opts' => ['path' => '/y', 'headers' => ['Host' => 'own.example.com']]],
    ],
    'gRPC' => [['network' => 'grpc', 'servicename' => 'svc'], ['network' => 'grpc', 'grpc-opts' => ['grpc-service-name' => 'svc']]],
    'TCP' => [[], ['network' => 'tcp', 'ws-opts' => null, 'grpc-opts' => null]],
]);

it('gives other clients the same transport, whichever keys say it', function (array $config, array $transport, string $link, array $listener): void {
    importTestSettings();
    Config::set('enable_trojan_sub', 1);
    $node = clashTrojanNode('A');
    $node->custom_config = json_encode(['host' => 'sni.example.com'] + $config);
    $node->save();

    try {
        $singbox = array_column(json_decode(Subscribe::getContent($this->user, 'singbox'), true)['outbounds'], null, 'tag');

        expect($singbox['A']['transport'])->toBe($transport)
            ->and(Subscribe::getContent($this->user, 'trojan'))->toContain($link)
            ->and(NodeSpec::of($node)->networkSettings())->toBe($listener);
    } finally {
        $node->delete();
    }
})->with(function (): array {
    $options = ['path' => '/x', 'headers' => ['Host' => 'cdn.example.com']];
    $ws = [['type' => 'ws', 'path' => '/x', 'headers' => ['Host' => 'cdn.example.com']], '&path=/x&host=cdn.example.com&'];
    $upgrade = [['type' => 'httpupgrade', 'host' => 'cdn.example.com', 'path' => '/x'], '&path=/x&host=cdn.example.com&'];
    $grpc = [['type' => 'grpc', 'service_name' => 'svc'], '&serviceName=svc#', ['serviceName' => 'svc']];

    return [
        'WebSocket' => [
            ['network' => 'ws', 'path' => '/x', 'network_settings' => ['host' => 'cdn.example.com']],
            ...$ws,
            ['path' => '/x', 'host' => 'cdn.example.com'],
        ],
        'WebSocket as Clash has it' => [['network' => 'ws', 'ws-opts' => $options], ...$ws, ['path' => '/x']],
        'HTTPUpgrade' => [
            ['network' => 'httpupgrade', 'path' => '/x', 'network_settings' => ['host' => 'cdn.example.com']],
            ...$upgrade,
            ['path' => '/x', 'host' => 'cdn.example.com'],
        ],
        'HTTPUpgrade as Clash has it' => [['network' => 'httpupgrade', 'ws_opts' => $options], ...$upgrade, ['path' => '/x']],
        'gRPC' => [['network' => 'grpc', 'servicename' => 'svc'], ...$grpc],
        'gRPC as Clash has it' => [['network' => 'grpc', 'grpc-opts' => ['grpc-service-name' => 'svc']], ...$grpc],
        'TCP' => [['network' => 'tcp'], [], '&path=&mux=', []],
    ];
});

it('encodes the node name of a Trojan link', function (): void {
    importTestSettings();
    Config::set('enable_trojan_sub', 1);
    $node = clashTrojanNode('JP110|高速 100% #' . bin2hex(random_bytes(4)));

    try {
        expect(Subscribe::getContent($this->user, 'trojan'))->toContain('#' . rawurlencode($node->name) . PHP_EOL);
    } finally {
        $node->delete();
    }
});

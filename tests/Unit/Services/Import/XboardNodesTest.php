<?php

declare(strict_types=1);

use App\Services\Import\OldNode;
use Tests\Fixtures\OldPanel;

beforeEach(function () {
    $this->panel = new OldPanel();
    $this->config = function (string $type, array $settings, array $row = []): array {
        $this->panel->addXboardNode($type, $row + ['protocol_settings' => $settings]);

        return $this->panel->nodes()[0]->custom_config;
    };
});

it('reads who may use a node, where it is, and what back ends call it', function () {
    $this->panel->addXboardNode('trojan', [
        'id' => 7, 'code' => '3', 'name' => '香港', 'host' => 'hk.example.com', 'port' => '20000-20050', 'server_port' => 8443, 'rate' => '1.50',
        'show' => 0, 'sort' => 3, 'group_ids' => ['2', 5], 'transfer_enable' => 900, 'u' => 10, 'd' => 20,
        'protocol_settings' => ['tls' => 1, 'tls_settings' => ['server_name' => 'sni.example.com', 'allow_insecure' => true]],
    ]);

    expect($this->panel->nodes())->toEqual([new OldNode('trojan', 7, null, '香港', 'hk.example.com', 14, [
        'offset_port_node' => '8443', 'offset_port_user' => '20000', 'host' => 'sni.example.com', 'allow_insecure' => true,
    ], '1.50', [2, 5], false, 3, '20000-20050', ['trojan:3', ':3'], 900, 30)]);
});

it('answers to a number without a protocol with the first node that has it', function () {
    $this->panel->addXboardNode('vmess', ['code' => '1']);
    $this->panel->addXboardNode('trojan', ['code' => '1']);
    $this->panel->addXboardNode('hysteria', ['code' => 'kr']);

    expect(array_column($this->panel->nodes(), 'also_asked_as', 'id'))->toBe([1 => ['vmess:1', ':1'], 2 => ['trojan:1'], 3 => ['hysteria2:kr', ':kr']]);
});

it('makes the key of Shadowsocks 2022 from the time in Shanghai', function () {
    $settings = ['protocol_settings' => ['cipher' => '2022-blake3-aes-128-gcm']];
    $this->panel->addXboardNode('shadowsocks', $settings + ['created_at' => '2022-04-16 13:20:01']);
    $this->panel->addXboardNode('shadowsocks', $settings + ['created_at' => '2023-01-01 00:00:00', 'parent_id' => 1]);
    [$landing, $relay] = $this->panel->nodes();

    expect($landing->custom_config['server_key'])->toBe(base64_encode(substr(md5((string) gmmktime(5, 20, 1, 4, 16, 2022)), 0, 16)))
        ->and([$relay->custom_config['server_key'], $relay->parent_id])->toBe([$landing->custom_config['server_key'], 1]);
});

it('gives a fingerprint only where Xboard does', function (string $type, array $settings, ?string $fingerprint) {
    expect(($this->config)($type, $settings)['fingerprint'] ?? null)->toBe($fingerprint);
})->with([
    ['vless', ['tls' => 1], null],
    ['vless', ['tls' => 1, 'utls' => ['enabled' => true, 'fingerprint' => 'firefox']], 'firefox'],
    ['vless', ['tls' => 2, 'utls' => ['enabled' => true, 'fingerprint' => 'random']], 'random'],
    ['vmess', ['tls' => 1, 'utls' => ['enabled' => true]], 'chrome'],
    ['vmess', ['tls' => 0, 'utls' => ['enabled' => true]], null],
    ['trojan', ['utls' => ['enabled' => true, 'fingerprint' => 'ios']], 'ios'],
    ['trojan', ['utls' => ['enabled' => false, 'fingerprint' => 'ios']], null],
    ['anytls', ['tls' => ['server_name' => 'x']], null],
]);

it('keeps what Xboard-Node is told in its own words', function () {
    $route = [['domain_suffix' => ['openai.com'], 'outbound' => 'us']];

    expect(($this->config)('vmess', ['tls' => 0, 'network' => 'ws', 'network_settings' => ['path' => '/x', 'security' => 'none'], 'multiplex' => ['enabled' => true]], [
        'custom_outbounds' => [['tag' => 'us', 'protocol' => 'socks']], 'custom_routes' => $route, 'cert_config' => ['mode' => 'content', 'cert_content' => 'PEM'],
    ]))->toBe([
        'offset_port_node' => '10443', 'offset_port_user' => '443', 'network' => 'ws', 'path' => '/x', 'security' => 'none', 'multiplex' => ['enabled' => true],
        'custom_outbounds' => [['tag' => 'us', 'protocol' => 'socks']], 'custom_routes' => $route,
        'cert_config' => ['cert_mode' => 'content', 'cert_content' => 'PEM'],
    ]);
});

it('leaves out what is switched off', function () {
    expect(($this->config)('hysteria', [
        'version' => 2, 'bandwidth' => ['up' => 100, 'down' => null], 'obfs' => ['open' => false, 'type' => 'salamander', 'password' => 'unused'],
        'tls' => ['server_name' => 'hy.example.com', 'ech' => ['enabled' => false, 'config' => 'x']],
    ], ['cert_config' => ['cert_mode' => 'none'], 'port' => '2000-2100']))->toBe([
        'offset_port_node' => '10443', 'offset_port_user' => '2000', 'host' => 'hy.example.com', 'portHopping' => ['enabled' => true, 'ports' => '2000-2100'],
        'hysteria2' => ['version' => 2, 'nodeBandwidth' => ['up' => 100, 'down' => 0]],
    ]);
});

it('counts the nodes that have no equal here by kind', function () {
    foreach ([
        ['hysteria', ['version' => 1]],
        ['tuic', ['version' => 5]],
        ['socks', ['tls' => 0]],
        ['http', ['tls' => 1]],
        ['naive', ['tls' => 1]],
        ['shadowsocks', ['cipher' => 'aes-128-gcm', 'plugin' => 'obfs-local']],
        ['trojan', ['tls' => 2, 'reality_settings' => ['server_name' => 'x']]],
        ['vmess', ['tls' => 1, 'network' => 'h2']],
        ['vless', ['tls' => 1, 'tls_settings' => ['ech' => ['enabled' => true]]]],
    ] as [$type, $settings]) {
        $this->panel->addXboardNode($type, ['protocol_settings' => $settings]);
    }

    expect($this->panel->nodes())->toBe([])
        ->and(array_keys($this->panel->leftBehind()))->toBe([
            'Hysteria 1 节点', 'TUIC 节点（新站的 TUIC 只能走 /mod_mu）', 'SOCKS 节点', 'HTTP 节点', 'NaiveProxy 节点', 'Shadowsocks 节点（开了混淆）',
            'Trojan 节点（REALITY）', 'VMess 节点（传输方式 h2）', 'VLESS 节点（开了 ECH）',
        ]);
});

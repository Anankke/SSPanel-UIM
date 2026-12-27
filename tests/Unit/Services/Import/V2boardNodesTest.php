<?php

declare(strict_types=1);

use App\Services\Import\OldNode;
use Tests\Fixtures\OldPanel;

beforeEach(function () {
    $this->panel = new OldPanel();
    $this->read = function (string $type, array $row): OldNode {
        $this->panel->addNode($type, $row);

        return $this->panel->nodes()[0];
    };
});

it('reads who may use a node, where it is and what clients are told of it', function () {
    $this->panel->addNode('trojan', [
        'id' => 7, 'name' => '香港', 'host' => 'hk.example.com', 'port' => '20000-20050', 'server_port' => 8443, 'rate' => '1.5', 'show' => 0,
        'sort' => 3, 'group_id' => ['2', 5], 'server_name' => 'sni.example.com', 'allow_insecure' => 1,
    ]);

    expect($this->panel->nodes())->toEqual([new OldNode('trojan', 7, null, '香港', 'hk.example.com', 14, [
        'offset_port_node' => '8443', 'offset_port_user' => '20000', 'host' => 'sni.example.com', 'allow_insecure' => true,
    ], '1.5', [2, 5], false, 3, '20000-20050')]);
});

it('takes the port range of a Hysteria 2 node as port hopping', function () {
    expect(($this->read)('hysteria', ['version' => 2, 'port' => '20000-20050,30000', 'up_mbps' => 100, 'down_mbps' => 50])->custom_config)->toBe([
        'offset_port_node' => '10443',
        'offset_port_user' => '20000',
        'portHopping' => ['enabled' => true, 'ports' => '20000-20050,30000'],
        'hysteria2' => ['version' => 2, 'nodeBandwidth' => ['up' => 100, 'down' => 50]],
    ]);
});

it('keeps the UUID as the password of TUIC', function (string $table, array $row, array $more) {
    expect(($this->read)($table, $row + ['server_name' => 'tu.example.com', 'udp_relay_mode' => 'quic', 'zero_rtt_handshake' => 1]))
        ->sort->toBe(2)
        ->custom_config->toEqual([
            'offset_port_node' => '10443', 'offset_port_user' => '443', 'host' => 'tu.example.com', 'user_key' => 'uuid',
            'congestion_control' => 'cubic', 'udp_relay_mode' => 'quic', 'zero_rtt_handshake' => 1,
        ] + $more);
})->with([
    'its own table' => ['tuic', [], []],
    'the table of v2node' => ['v2node', ['protocol' => 'tuic', 'tls' => 1, 'tls_settings' => ['cert_mode' => 'self']], ['cert_mode' => 'self']],
]);

it('gives a relay the Shadowsocks 2022 key of the node behind it', function (string $cipher, int $length) {
    $this->panel->addNode('shadowsocks', ['cipher' => $cipher, 'created_at' => 1650000000]);
    $this->panel->addNode('shadowsocks', ['cipher' => $cipher, 'created_at' => 1660000000, 'parent_id' => 1]);
    [$landing, $relay] = $this->panel->nodes();

    expect($landing->custom_config['server_key'])->toBe(base64_encode(substr(md5('1650000000'), 0, $length)))
        ->and($relay->custom_config['server_key'])->toBe($landing->custom_config['server_key'])
        ->and([$landing->parent_id, $relay->parent_id])->toBe([null, 1]);
})->with([['2022-blake3-aes-128-gcm', 16], ['2022-blake3-aes-256-gcm', 32]]);

it('takes a relay to the end of the way, and one whose node is gone for a node', function () {
    $this->panel->addNode('trojan', []);
    $this->panel->addNode('trojan', ['parent_id' => 1]);
    $this->panel->addNode('trojan', ['parent_id' => 2]);
    $this->panel->addNode('trojan', ['parent_id' => 99]);

    expect(array_column($this->panel->nodes(), 'parent_id', 'id'))->toBe([1 => null, 2 => 1, 3 => 1, 4 => null]);
});

it('counts the nodes that have no equal here by kind', function () {
    $this->panel->addNode('hysteria', ['name' => 'one', 'up_mbps' => 1, 'down_mbps' => 1]);
    $this->panel->addNode('hysteria', ['name' => 'one again', 'version' => 1]);
    $this->panel->addNode('hysteria', ['name' => 'relay', 'version' => 2, 'parent_id' => 1]);
    $this->panel->addNode('shadowsocks', ['name' => '192', 'cipher' => 'aes-192-gcm']);
    $this->panel->addNode('shadowsocks', ['name' => 'obfs', 'cipher' => 'aes-128-gcm', 'obfs' => 'http']);
    $this->panel->addNode('vmess', ['name' => 'kcp', 'network' => 'kcp', 'tls' => 0]);
    $this->panel->addNode('v2node', ['name' => 'remote', 'protocol' => 'trojan', 'tls' => 1, 'tls_settings' => ['cert_mode' => 'remote']]);
    $this->panel->addNode('v2node', ['name' => 'ech', 'protocol' => 'vless', 'tls' => 1, 'tls_settings' => ['ech' => 'cloudflare']]);

    expect($this->panel->nodes())->toBe([])
        ->and($this->panel->leftBehind())->toEqual([
            'Shadowsocks 节点（加密方式 aes-192-gcm）' => 1,
            'Shadowsocks 节点（开了混淆）' => 1,
            'Hysteria 1 节点' => 2,
            '中转入口（落地节点没有带过来）' => 1,
            'VMess 节点（传输方式 kcp）' => 1,
            'Trojan 节点（证书由面板下发）' => 1,
            'VLESS 节点（开了 ECH）' => 1,
        ])
        ->and($this->panel->lostNodes())->toHaveKeys(['one', 'relay', '192', 'obfs', 'kcp', 'remote', 'ech']);
});

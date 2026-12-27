<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $this->save = fn (int $sort, array $config): array => json_decode((string) $this->post('/admin/node', [
        'name' => 'config', 'node_group' => '0', 'server' => 'node.example.com', 'traffic_rate' => '1', 'node_speedlimit' => '0',
        'type' => 'false', 'sort' => (string) $sort, 'node_class' => '0', 'node_bandwidth_limit' => '0', 'bandwidthlimit_resetday' => '0',
        'custom_config' => json_encode($config),
    ])->getBody(), true);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('saves a node with the server_key it made', function () {
    $answer = ($this->save)(1, ['method' => '2022-blake3-aes-256-gcm']);
    $saved = json_decode(Node::find($answer['node_id'])->custom_config, true);

    expect(strlen(base64_decode($saved['server_key'])))->toBe(32);
});

it('hops between the ports that are filled in, now or later', function () {
    $config = ['offset_port_node' => '443', 'hysteria2' => ['version' => 2, 'portHopping' => ['autoConfigureFirewall' => false, 'ports' => '']]];
    $hop = fn (array $answer): array => json_decode(Node::find($answer['node_id'])->custom_config, true)['hysteria2']['portHopping'];

    expect($hop(($this->save)(15, $config)))->toBe(['autoConfigureFirewall' => false, 'ports' => '']);

    $config['hysteria2']['portHopping']['ports'] = '20000-30000';
    expect($hop(($this->save)(15, $config)))->toBe(['autoConfigureFirewall' => false, 'ports' => '20000-30000', 'enabled' => true]);
});

it('saves a REALITY node with the key and the ID it made', function (int $sort, array $config) {
    $answer = ($this->save)($sort, $config + [
        'enable_reality' => true, 'offset_port_node' => '443', 'reality-opts' => ['server_names' => ['www.example.com']],
    ]);
    $saved = json_decode(Node::find($answer['node_id'])->custom_config, true)['reality-opts'];

    expect($saved['server_names'])->toBe(['www.example.com'])
        ->and(strlen(base64_decode(strtr($saved['private_key'], '-_', '+/'))))->toBe(32)
        ->and($saved['short_ids'][0])->toMatch('/^[0-9a-f]{16}$/');
})->with([
    'VLESS' => [11, ['enable_vless' => '1', 'flow' => 'xtls-rprx-vision']],
    'AnyTLS' => [16, []],
]);

it('says what is wrong with a server_key', function (string $key, string $said) {
    $answer = ($this->save)(1, ['method' => '2022-blake3-aes-256-gcm', 'server_key' => $key]);

    expect($answer['ret'])->toBe(0)
        ->and($answer['msg'])->toContain($said);
})->with([
    'too short' => [base64_encode(str_repeat('k', 16)), '是 16 字节，2022-blake3-aes-256-gcm 要 32 字节'],
    'plain text' => ['my key', '不是 Base64'],
]);

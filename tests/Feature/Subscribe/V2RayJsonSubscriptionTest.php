<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group subscribe
 */

use App\Services\Subscribe;

it('writes a node the way V2Ray 5 reads it, and leaves out what it cannot connect to', function (int $sort, array $config, ?array $expected): void {
    $env = $_ENV;
    $_ENV['V2RayJson_Config'] = ['outbounds' => []];
    $user = nodeApiUser(['passwd' => 'password', 'uuid' => '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34', 'port' => 10001, 'method' => $config['method'] ?? '']);
    $node = nodeApiNode($sort, ['host' => 'sni.example.com', 'offset_port_user' => '8443'] + $config, ['name' => 'HK']);

    try {
        expect(json_decode(Subscribe::getContent($user, 'v2rayjson'), true)['outbounds'])
            ->toBe($expected === null ? [] : [[...$expected, 'tag' => 'HK']]);
    } finally {
        $node->delete();
        $user->delete();
        $_ENV = $env;
    }
})->with(function (): array {
    $server = ['address' => 'node.example.com', 'port' => 8443];
    $uuid = '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34';
    $trojan = ['protocol' => 'trojan', 'settings' => [...$server, 'password' => $uuid]];
    $vmess = ['protocol' => 'vmess', 'settings' => [...$server, 'uuid' => $uuid]];
    $tls = ['security' => 'tls', 'securitySettings' => ['serverName' => 'sni.example.com']];
    $key = base64_encode('0123456789abcdef');

    return [
        'Trojan' => [14, [], [...$trojan, 'streamSettings' => ['transport' => 'tcp', ...$tls]]],
        'Trojan over WebSocket' => [14, ['network' => 'ws', 'path' => '/x', 'network_settings' => ['host' => 'cdn.example.com']], [
            ...$trojan,
            'streamSettings' => [
                'transport' => 'ws',
                'transportSettings' => ['path' => '/x', 'header' => [['key' => 'Host', 'value' => 'cdn.example.com']]],
                ...$tls,
            ],
        ]],
        'Trojan with any certificate' => [14, ['allow_insecure' => '1'], [...$trojan, 'streamSettings' => ['transport' => 'tcp', ...$tls]]],
        'VMess' => [11, ['network' => 'tcp'], [...$vmess, 'streamSettings' => ['transport' => 'tcp', 'security' => 'none']]],
        'VMess over HTTPUpgrade' => [11, ['network' => 'httpupgrade', 'path' => '/x', 'security' => 'tls'], [
            ...$vmess,
            'streamSettings' => [
                'transport' => 'httpupgrade',
                'transportSettings' => ['path' => '/x', 'host' => 'sni.example.com'],
                ...$tls,
            ],
        ]],
        'VMess over gRPC' => [11, ['network' => 'grpc', 'servicename' => 'svc', 'security' => 'tls'], [
            ...$vmess,
            'streamSettings' => ['transport' => 'grpc', 'transportSettings' => ['serviceName' => 'svc'], ...$tls],
        ]],
        'VMess over a transport it does not have' => [11, ['network' => 'xhttp'], null],
        'Shadowsocks' => [0, ['method' => 'aes-256-gcm'], [
            'protocol' => 'shadowsocks',
            'settings' => ['port' => 10001, 'method' => 'aes-256-gcm', 'password' => 'password', 'address' => 'node.example.com'],
        ]],
        'Shadowsocks 2022' => [1, ['method' => '2022-blake3-aes-128-gcm', 'server_key' => $key], [
            'protocol' => 'shadowsocks2022',
            'settings' => [
                ...$server,
                'method' => '2022-blake3-aes-128-gcm',
                'psk' => 'YzAwNjdkNGFmNGU4N2YwMA==',
                'ipsk' => [$key],
            ],
        ]],
        'Shadowsocks 2022 without a server key' => [1, ['method' => '2022-blake3-aes-128-gcm'], [
            'protocol' => 'shadowsocks2022',
            'settings' => [...$server, 'method' => '2022-blake3-aes-128-gcm', 'psk' => 'YzAwNjdkNGFmNGU4N2YwMA=='],
        ]],
    ];
});

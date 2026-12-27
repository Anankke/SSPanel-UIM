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
    importTestSettings();
    paymentSetting('enable_v2_sub', '1');
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
});

it('gives an AnyTLS node to the clients that can use it', function () {
    $user = nodeApiUser();
    $config = ['offset_port_node' => '8443', 'offset_port_user' => '443', 'host' => 'sni.example.com', 'allow_insecure' => true];
    $tls = nodeApiNode(16, $config);
    $reality = nodeApiNode(16, $config + ['enable_reality' => true, 'reality-opts' => [
        'dest' => 'cover.example.com:443',
        'server_names' => ['cover.example.com'],
        'private_key' => rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '='),
        'short_ids' => ['ab'],
    ]]);

    $mihomo = array_column(yaml_parse(Subscribe::getContent($user, 'clash'))['proxies'], null, 'name');
    $singbox = array_column(json_decode(Subscribe::getContent($user, 'singbox'), true)['outbounds'], null, 'tag');
    $links = Subscribe::getContent($user, 'v2ray');

    expect($mihomo[$tls->name])->toBe([
        'name' => $tls->name,
        'type' => 'anytls',
        'server' => 'node.example.com',
        'port' => 443,
        'password' => $user->uuid,
        'sni' => 'sni.example.com',
        'skip-cert-verify' => true,
        'udp' => true,
    ])->and($mihomo)->not->toHaveKey($reality->name)
        ->and($singbox[$tls->name])->toBe([
            'type' => 'anytls',
            'tag' => $tls->name,
            'server' => 'node.example.com',
            'server_port' => 443,
            'password' => $user->uuid,
            'tls' => ['enabled' => true, 'server_name' => 'sni.example.com', 'insecure' => true],
        ])
        ->and($singbox[$reality->name]['tls'])->toBe([
            'enabled' => true,
            'server_name' => 'cover.example.com',
            'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            'reality' => [
                'enabled' => true,
                'public_key' => rtrim(strtr(base64_encode(sodium_crypto_scalarmult_base(str_repeat("\x11", 32))), '+/', '-_'), '='),
                'short_id' => 'ab',
            ],
        ])
        ->and($links)->toBe("anytls://{$user->uuid}@node.example.com:443/?sni=sni.example.com&insecure=1#" . rawurlencode($tls->name) . PHP_EOL);
});

<?php

declare(strict_types=1);

use App\Services\Node\NodeConfig;

it('turns port hopping on for ports, unless it says off', function (string $given, string $saved) {
    foreach (['{"portHopping":%s}', '{"hysteria2":{"portHopping":%s}}', '{"hysteria2":{"finalmask":{"quicParams":{"udpHop":%s}}}}'] as $place) {
        expect(NodeConfig::complete(15, sprintf($place, $given)))->toBe(sprintf($place, $saved));
    }
})->with([
    'old key' => ['{"ports":"20000-30000","enable":true}', '{"ports":"20000-30000","enabled":true}'],
    'old key, off' => ['{"ports":"20000-30000","enable":false}', '{"ports":"20000-30000","enabled":false}'],
    'both keys' => ['{"enable":true,"enabled":false}', '{"enabled":false}'],
    'only ports' => ['{"ports":"20000-30000"}', '{"ports":"20000-30000","enabled":true}'],
    'no ports' => ['{"ports":""}', '{"ports":""}'],
    'off' => ['{"ports":"20000-30000","enabled":false}', '{"ports":"20000-30000","enabled":false}'],
    'no object' => ['[]', '[]'],
]);

it('makes a server_key as long as the method needs', function (string $method, int $length) {
    $complete = fn (string $config): array => json_decode(NodeConfig::complete(1, $config), true);
    $made = $complete('{"method":"' . $method . '","server_key":""}');

    expect(base64_decode($made['server_key'], true))->toMatch('/^[0-9a-f]{' . $length . '}$/')
        ->and($complete('{"method":"' . $method . '"}')['server_key'])->not->toBe($made['server_key'])
        ->and($complete(json_encode($made)))->toBe($made);
})->with([['2022-blake3-aes-128-gcm', 16], ['2022-blake3-aes-256-gcm', 32], ['2022-blake3-chacha20-poly1305', 32]]);

it('leaves what it does not know as it is', function (int $sort, string $raw) {
    expect(NodeConfig::complete($sort, $raw))->toBe($raw);
})->with([
    'empty objects and lists' => [15, '{ "hysteria2": {"masquerade": {}, "finalmask": {"udp": []}} }'],
    'another type' => [14, '{"portHopping":{"enable":true}}'],
    'a REALITY key' => [11, '{"enable_vless":"1","enable_reality":true,"reality-opts":{"private_key":"key","short_ids":[""]}}'],
    'VMess' => [11, '{"enable_reality":true}'],
    'VLESS with TLS' => [11, '{"enable_vless":"1","security":"tls"}'],
    'a cipher without a server_key' => [1, '{"method":"aes-128-gcm"}'],
    'an unknown cipher' => [1, '{"method":"rc4-md5"}'],
    'no cipher' => [1, '{"method":[]}'],
    'no JSON' => [15, 'not json'],
    'no object' => [15, '[]'],
    'empty' => [15, ''],
]);

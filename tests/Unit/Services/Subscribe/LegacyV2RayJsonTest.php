<?php

declare(strict_types=1);

use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Subscribe\LegacyV2RayJson;

it('corrects what the template of 26.3 got wrong and keeps what the site wrote', function () {
    $dns = static fn (string $address): array => ['network' => 'UDP', 'address' => $address, 'port' => 53];
    $server = ['address' => 'relay.example.com', 'port' => 443, 'uuid' => '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34'];

    expect(LegacyV2RayJson::correct([
        'log' => ['error' => ['level' => 'warning', 'type' => 'file', 'path' => '/tmp/V2Ray.log'], 'access' => ['type' => 'none']],
        'dns' => [
            'nameServer' => [
                ['address' => '1.1.1.1'],
                ['address' => 'https://dns.example.com/dns-query', 'skipFallback' => true],
                ['address' => ['network' => 'TCP', 'address' => '9.9.9.9', 'port' => 5353]],
            ],
        ],
        'inbounds' => [
            ['protocol' => 'socks', 'settings' => ['udpEnabled' => true, 'packetEncoding' => 'packet'], 'port' => 1080],
            ['protocol' => 'http', 'settings' => [], 'port' => 1081],
        ],
        'outbounds' => [
            ['protocol' => 'freedom', 'settings' => new stdClass(), 'tag' => 'direct'],
            ['protocol' => 'vmess', 'settings' => $server, 'tag' => 'relay', 'streamSettings' => [
                'transport' => 'ws',
                'transportSettings' => ['ws' => ['path' => '/x', 'header' => ['Host' => ['cdn.example.com'], 'X-Site' => 'a']]],
                'security' => 'tls',
                'securitySettings' => ['tls' => ['allow_insecure' => true, 'server_name' => 'sni.example.com']],
            ]],
            ['protocol' => 'vmess', 'settings' => $server, 'streamSettings' => [
                'transport' => 'tcp', 'transportSettings' => [], 'security' => 'none', 'securitySettings' => [],
            ]],
        ],
        'router' => ['domainStrategy' => 'AsIs', 'rule' => []],
    ]))->toEqual([
        'log' => ['error' => ['level' => 'Warning', 'type' => 'File', 'path' => '/tmp/V2Ray.log'], 'access' => ['type' => 'None']],
        'dns' => [
            'nameServer' => [
                ['address' => $dns('1.1.1.1')],
                ['address' => $dns('https://dns.example.com/dns-query'), 'skipFallback' => true],
                ['address' => ['network' => 'TCP', 'address' => '9.9.9.9', 'port' => 5353]],
            ],
        ],
        'inbounds' => [
            ['protocol' => 'socks', 'settings' => ['udpEnabled' => true, 'packetEncoding' => 'Packet'], 'port' => 1080],
            ['protocol' => 'http', 'port' => 1081],
        ],
        'outbounds' => [
            ['protocol' => 'freedom', 'settings' => new stdClass(), 'tag' => 'direct'],
            ['protocol' => 'vmess', 'settings' => $server, 'tag' => 'relay', 'streamSettings' => [
                'transport' => 'ws',
                'transportSettings' => [
                    'path' => '/x',
                    'header' => [['key' => 'Host', 'value' => 'cdn.example.com'], ['key' => 'X-Site', 'value' => 'a']],
                ],
                'security' => 'tls',
                'securitySettings' => ['server_name' => 'sni.example.com'],
            ]],
            ['protocol' => 'vmess', 'settings' => $server, 'streamSettings' => ['transport' => 'tcp', 'security' => 'none']],
        ],
        'router' => ['domainStrategy' => 'AsIs', 'rule' => []],
    ]);
});

it('leaves the template of today as it is', function () {
    $env = $_ENV;
    unset($_ENV['V2RayJson_Config']);
    DB::init();
    $template = AppProfile::get('V2RayJson_Config');
    $_ENV = $env;

    expect(LegacyV2RayJson::correct($template))->toBe($template);
});

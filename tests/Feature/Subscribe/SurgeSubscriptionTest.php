<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group subscribe
 */

use App\Models\Config;
use App\Services\DB;
use App\Services\Subscribe;

/**
 * @return array{first: string, proxies: array<string, string>, groups: array<string, list<string>>, rules: list<string>}
 */
function readSurgeProfile(string $profile, int $core = 6012000): array
{
    $is_met = static function (string $requirement) use ($core): bool {
        foreach (explode(' AND ', trim($requirement, '"')) as $condition) {
            preg_match('/^CORE_VERSION(>=|<)(\d+)$/', $condition, $match);

            if (! ($match[1] === '<' ? $core < (int) $match[2] : $core >= (int) $match[2])) {
                return false;
            }
        }

        return true;
    };
    $section = '';
    $read = ['first' => strtok($profile, "\n"), 'proxies' => [], 'groups' => [], 'rules' => []];

    foreach (explode("\n", $profile) as $line) {
        // Those before 22 take both for a comment.
        if ($core >= 22 && preg_match('/^#!REQUIREMENT ("[^"]+"|\S+) (.+)$/', $line, $match) === 1) {
            $line = $is_met($match[1]) ? $match[2] : '';
        } elseif ($core >= 22 && preg_match('~^(.+) //!REQUIREMENT (\S+)$~', $line, $match) === 1) {
            $line = $is_met($match[2]) ? $match[1] : '';
        }

        // A comment starts at the beginning of a line or after a space.
        $line = trim(preg_split('~(?:^|\s)(?:#|;|//)~', $line)[0]);

        if (preg_match('/^\[(.+)\]$/', $line, $match) === 1) {
            $section = $match[1];
        } elseif ($line !== '' && $section === 'Proxy') {
            [$name, $policy] = explode('=', $line, 2);
            $read['proxies'][trim($name)] = trim($policy);
        } elseif ($line !== '' && $section === 'Proxy Group') {
            [$name, $members] = explode('=', $line, 2);
            $members = array_slice(array_map(trim(...), explode(',', $members)), 1);
            $read['groups'][trim($name)] = array_values(array_filter($members, static fn (string $member): bool => ! str_contains($member, '=')));
        } elseif ($line !== '' && $section === 'Rule') {
            $read['rules'][] = $line;
        }
    }

    return $read;
}

beforeEach(function () {
    $this->env = $_ENV;
    $this->server = $_SERVER;
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('subscribe_update_interval', 6);

    if (is_file(BASE_PATH . '/local/surge.conf') || is_file(BASE_PATH . '/local/surfboard.conf')) {
        $this->markTestSkipped('the site has a template of its own');
    }

    DB::table('node')->delete();
    $this->user = nodeApiUser([
        'uuid' => '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34',
        'passwd' => 'password',
        'class' => 1,
        'class_expire' => '2099-12-31 00:00:00',
        'u' => 1024 ** 3,
        'd' => 2 * 1024 ** 3,
        'transfer_enable' => 10 * 1024 ** 3,
    ]);
    $this->profile = fn (string $format, int $core = 6012000): array => readSurgeProfile(Subscribe::getContent($this->user, $format), $core);
    $this->links = fn (): array => explode("\r\n", (string) base64_decode(Subscribe::getContent($this->user, 'quantumultx'), true));
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
});

it('writes a node the way each client reads it', function (int $sort, array $config, ?string $surge, ?string $surfboard, ?string $quantumultx, ?string $loon) {
    nodeApiNode($sort, ['offset_port_user' => '8443'] + $config, ['name' => 'HK']);

    expect(($this->profile)('surge')['proxies'])->toBe($surge === null ? [] : ['HK' => $surge])
        ->and(($this->profile)('surfboard')['proxies'])->toBe($surfboard === null ? [] : ['HK' => $surfboard])
        ->and(($this->links)())->toBe([(string) $quantumultx])
        ->and(Subscribe::getContent($this->user, 'loon'))->toBe($loon === null ? '' : 'HK = ' . $loon . "\r\n");
})->with(function () {
    $uuid = '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34';
    $key = base64_encode(substr(hash('sha3-256', 'password'), 0, 16));
    $private = rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '=');
    $public = rtrim(strtr(base64_encode(sodium_crypto_scalarmult_base(str_repeat("\x11", 32))), '+/', '-_'), '=');
    $address = 'node.example.com, 8443';
    $loon = 'node.example.com,8443';
    $tls = ['security' => 'tls', 'host' => 'sni.example.com'];
    $reality = [
        'enable_vless' => '1',
        'enable_reality' => true,
        'flow' => 'xtls-rprx-vision',
        'reality-opts' => ['server_names' => ['cover.example.com'], 'private_key' => $private, 'short_ids' => ['0123456789abcdef']],
    ];
    $encrypted = static fn (string $padding): array => [
        'enable_vless' => '1',
        'network' => 'tcp',
        'vless_encryption' => "mlkem768x25519plus.native.0rtt.{$padding}{$public}.{$private}",
        'vless_decryption' => "mlkem768x25519plus.native.600s.{$padding}{$private}.{$public}",
    ];

    return [
        'Shadowsocks' => [
            1,
            ['method' => 'aes-128-gcm'],
            "ss, {$address}, encrypt-method=aes-128-gcm, password={$uuid}, udp-relay=true",
            "ss, {$address}, encrypt-method=aes-128-gcm, password={$uuid}, udp-relay=true",
            "shadowsocks=node.example.com:8443, method=aes-128-gcm, password={$uuid}, udp-relay=true, tag=HK",
            "Shadowsocks,{$loon},aes-128-gcm,\"{$uuid}\",udp=true",
        ],
        'Shadowsocks 2022' => [
            1,
            ['method' => '2022-blake3-aes-128-gcm', 'server_key' => 'c2VydmVyc2VydmVyc2VydA=='],
            "ss, {$address}, encrypt-method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true",
            "ss, {$address}, encrypt-method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true",
            "shadowsocks=node.example.com:8443, method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true, tag=HK",
            "Shadowsocks,{$loon},2022-blake3-aes-128-gcm,\"c2VydmVyc2VydmVyc2VydA==:{$key}\",udp=true",
        ],
        'VMess' => [
            11,
            ['network' => 'tcp'],
            "vmess, {$address}, username={$uuid}, vmess-aead=true, udp-relay=true",
            "vmess, {$address}, username={$uuid}, vmess-aead=true, udp-relay=true",
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, udp-relay=true, tag=HK",
            "VMess,{$loon},aes-128-gcm,\"{$uuid}\",transport=tcp,alterId=0,over-tls=false,udp=true",
        ],
        'VMess over TLS' => [
            11,
            ['network' => 'tcp', 'allow_insecure' => true] + $tls,
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, skip-cert-verify=true, udp-relay=true",
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, skip-cert-verify=true, udp-relay=true",
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, obfs=over-tls, obfs-host=sni.example.com, "
                . 'tls-verification=false, udp-relay=true, tag=HK',
            "VMess,{$loon},aes-128-gcm,\"{$uuid}\",transport=tcp,alterId=0,over-tls=true,sni=sni.example.com,skip-cert-verify=true,udp=true",
        ],
        'VMess over WebSocket and TLS' => [
            11,
            ['network' => 'ws', 'path' => '/ws', 'network_settings' => ['headers' => ['Host' => 'cdn.example.com']]] + $tls,
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, ws=true, ws-path=/ws, "
                . 'ws-headers=Host:cdn.example.com, udp-relay=true',
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, ws=true, ws-path=/ws, "
                . 'ws-headers=Host:cdn.example.com, udp-relay=true',
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, obfs=wss, obfs-host=cdn.example.com, obfs-uri=/ws, "
                . 'tls-verification=true, udp-relay=true, tag=HK',
            "VMess,{$loon},aes-128-gcm,\"{$uuid}\",transport=ws,alterId=0,path=/ws,host=cdn.example.com,over-tls=true,sni=sni.example.com,udp=true",
        ],
        'VMess with an HTTP header' => [
            11,
            [
                'network' => 'tcp',
                'header' => ['type' => 'http', 'request' => ['path' => ['/file'], 'headers' => ['Host' => ['www.example.com']]]],
            ],
            null,
            null,
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, obfs=http, obfs-host=www.example.com, obfs-uri=/file, "
                . 'udp-relay=true, tag=HK',
            "VMess,{$loon},aes-128-gcm,\"{$uuid}\",transport=http,alterId=0,path=/file,host=www.example.com,over-tls=false,udp=true",
        ],
        'VMess over gRPC' => [
            11,
            ['network' => 'grpc', 'servicename' => 'x'] + $tls,
            null,
            null,
            null,
            "VMess,{$loon},aes-128-gcm,\"{$uuid}\",transport=grpc,alterId=0,grpc-service-name=x,over-tls=true,sni=sni.example.com,udp=true",
        ],
        'VMess over HTTP/2' => [11, ['network' => 'h2'] + $tls, null, null, null, null],
        'VMess over HTTPUpgrade' => [
            11,
            ['network' => 'httpupgrade', 'path' => '/up'] + $tls,
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, ws=true, ws-http-upgrade=true, ws-path=/up, "
                . 'ws-headers=Host:sni.example.com, udp-relay=true',
            null,
            null,
            null,
        ],
        'VLESS with REALITY' => [
            11,
            $reality,
            "vless, {$address}, username={$uuid}, flow=xtls-rprx-vision, reality-public-key={$public}, reality-short-id=0123456789abcdef, "
                . 'sni=cover.example.com, udp-relay=true',
            null,
            "vless=node.example.com:8443, method=none, password={$uuid}, vless-flow=xtls-rprx-vision, obfs=over-tls, obfs-host=cover.example.com, "
                . "reality-base64-pubkey={$public}, reality-hex-shortid=0123456789abcdef, udp-relay=true, tag=HK",
            "VLESS,{$loon},\"{$uuid}\",transport=tcp,flow=xtls-rprx-vision,over-tls=true,sni=cover.example.com,public-key=\"{$public}\","
                . 'short-id=0123456789abcdef,udp=true',
        ],
        'VLESS over XHTTP' => [
            11,
            ['enable_vless' => '1', 'network' => 'xhttp', 'path' => '/x'] + $tls,
            "vless, {$address}, username={$uuid}, tls=true, sni=sni.example.com, xhttp=true, xhttp-path=/x, xhttp-host=sni.example.com, "
                . 'xhttp-mode=auto, udp-relay=true',
            null,
            null,
            "VLESS,{$loon},\"{$uuid}\",transport=xhttp,path=/x,host=sni.example.com,xhttp-mode=auto,over-tls=true,sni=sni.example.com,udp=true",
        ],
        'Trojan' => [
            14,
            ['host' => 'sni.example.com'],
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, udp-relay=true",
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, udp-relay=true",
            "trojan=node.example.com:8443, password={$uuid}, over-tls=true, tls-host=sni.example.com, tls-verification=true, udp-relay=true, tag=HK",
            "Trojan,{$loon},\"{$uuid}\",sni=sni.example.com,udp=true",
        ],
        'Trojan over gRPC' => [
            14,
            ['host' => 'sni.example.com', 'network' => 'grpc', 'servicename' => 'x'],
            null,
            null,
            null,
            "Trojan,{$loon},\"{$uuid}\",transport=grpc,grpc-service-name=x,sni=sni.example.com,udp=true",
        ],
        'Trojan over WebSocket' => [
            14,
            ['host' => 'sni.example.com', 'network' => 'ws', 'path' => '/ws,1'],
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, ws=true, ws-path=\"/ws,1\", ws-headers=Host:sni.example.com, udp-relay=true",
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, ws=true, ws-path=\"/ws,1\", ws-headers=Host:sni.example.com, udp-relay=true",
            "trojan=node.example.com:8443, password={$uuid}, obfs=wss, obfs-host=sni.example.com, obfs-uri=/ws,1, tls-verification=true, "
                . 'udp-relay=true, tag=HK',
            "Trojan,{$loon},\"{$uuid}\",transport=ws,path=\"/ws,1\",host=sni.example.com,sni=sni.example.com,udp=true",
        ],
        'Hysteria 2' => [
            15,
            [
                'host' => 'sni.example.com',
                'portHopping' => ['enabled' => true, 'ports' => '1000-2000,3000', 'interval' => 20],
                'hysteria2' => ['finalmask' => [
                    'quicParams' => ['brutalDown' => '100 mbps'],
                    'udp' => [['type' => 'salamander', 'settings' => ['password' => 'secret']]],
                ]],
            ],
            "hysteria2, {$address}, password={$uuid}, sni=sni.example.com, salamander-password=secret, download-bandwidth=100, "
                . 'port-hopping="1000-2000;3000", port-hopping-interval=20',
            null,
            "hysteria2=node.example.com:8443, password={$uuid}, salamander-password=secret, download-bandwidth=100, port-hopping=1000-2000,3000, "
                . 'port-hopping-interval=20, tls-host=sni.example.com, tls-verification=true, udp-relay=true, tag=HK',
            "Hysteria2,{$loon},\"{$uuid}\",sni=sni.example.com,salamander-password=secret,server-ports=\"1000-2000,3000\",hop-interval=20,"
                . 'download-bandwidth=100,udp=true',
        ],
        'Hysteria 2 without a check of the certificate' => [
            15,
            [
                'host' => 'sni.example.com',
                'allow_insecure' => true,
                'portHopping' => ['enabled' => true, 'ports' => '1000-2000, 3000', 'interval' => 4],
                'hysteria2' => ['version' => 2, 'finalmask' => ['quicParams' => ['brutalDown' => '100 kbps']]],
            ],
            "hysteria2, {$address}, password={$uuid}, sni=sni.example.com, skip-cert-verify=true, port-hopping=\"1000-2000;3000\", "
                . 'port-hopping-interval=4',
            null,
            "hysteria2=node.example.com:8443, password={$uuid}, port-hopping=1000-2000,3000, tls-host=sni.example.com, tls-verification=false, "
                . 'udp-relay=true, tag=HK',
            "Hysteria2,{$loon},\"{$uuid}\",sni=sni.example.com,skip-cert-verify=true,server-ports=\"1000-2000,3000\",hop-interval=4,udp=true",
        ],
        'AnyTLS' => [
            16,
            ['host' => 'sni.example.com'],
            "anytls, {$address}, password={$uuid}, sni=sni.example.com",
            "anytls, {$address}, {$uuid}, sni=sni.example.com",
            "anytls=node.example.com:8443, password={$uuid}, over-tls=true, tls-host=sni.example.com, tls-verification=true, udp-relay=true, tag=HK",
            "AnyTLS,{$loon},\"{$uuid}\",sni=sni.example.com,udp=true",
        ],
        'AnyTLS with REALITY' => [
            16,
            ['host' => 'sni.example.com'] + $reality,
            null,
            null,
            "anytls=node.example.com:8443, password={$uuid}, over-tls=true, tls-host=cover.example.com, reality-base64-pubkey={$public}, "
                . 'reality-hex-shortid=0123456789abcdef, udp-relay=true, tag=HK',
            "AnyTLS,{$loon},\"{$uuid}\",sni=cover.example.com,public-key=\"{$public}\",short-id=0123456789abcdef,udp=true",
        ],
        'TUIC' => [
            2,
            ['host' => 'sni.example.com'],
            "tuic-v5, {$address}, uuid={$uuid}, password=password, sni=sni.example.com",
            null,
            null,
            null,
        ],
        'TUIC with the UUID for a password' => [
            2,
            ['host' => 'sni.example.com', 'user_key' => 'uuid', 'allow_insecure' => true],
            "tuic-v5, {$address}, uuid={$uuid}, password={$uuid}, sni=sni.example.com, skip-cert-verify=true",
            null,
            null,
            null,
        ],
        'Mieru' => [
            17,
            [],
            null,
            null,
            "mieru=node.example.com:8443, username={$uuid}, password={$uuid}, udp-relay=true, udp-over-tcp=true, tag=HK",
            "Mieru,{$loon},\"{$uuid}\",\"{$uuid}\",udp=true",
        ],
        'Mieru without UDP for the user' => [
            17,
            ['udp' => false],
            null,
            null,
            "mieru=node.example.com:8443, username={$uuid}, password={$uuid}, tag=HK",
            "Mieru,{$loon},\"{$uuid}\",\"{$uuid}\",udp=false",
        ],
        'Mieru with a traffic pattern' => [
            17,
            ['traffic_pattern' => 'CAE='],
            null,
            null,
            "mieru=node.example.com:8443, username={$uuid}, password={$uuid}, udp-relay=true, udp-over-tcp=true, tag=HK",
            "Mieru,{$loon},\"{$uuid}\",\"{$uuid}\",traffic-pattern=\"CAE=\",udp=true",
        ],
        'Mieru over UDP' => [17, ['transport' => 'UDP'], null, null, null, null],
        'VLESS with encryption' => [
            11,
            $encrypted('100-111-1111.75-0-111.'),
            "vless, {$address}, username={$uuid}, encryption=mlkem768x25519plus.native.0rtt.100-111-1111.75-0-111.{$public}.{$private}, udp-relay=true",
            null,
            null,
            "VLESS,{$loon},\"{$uuid}\",transport=tcp,encryption-mode=native,encryption-rtt=0rtt,encryption-padding=100-111-1111.75-0-111,"
                . "encryption-public-keys={$public}.{$private},over-tls=false,udp=true",
        ],
        'VLESS with encryption of the default padding' => [
            11,
            $encrypted(''),
            "vless, {$address}, username={$uuid}, encryption=mlkem768x25519plus.native.0rtt.{$public}.{$private}, udp-relay=true",
            null,
            null,
            "VLESS,{$loon},\"{$uuid}\",transport=tcp,encryption-mode=native,encryption-rtt=0rtt,encryption-public-keys={$public}.{$private},"
                . 'over-tls=false,udp=true',
        ],
    ];
});

it('names nodes in the groups as it defines them', function (string $format) {
    foreach (['HK #1', '#2', 'JP, Tokyo = fast', 'US //3', 'plain#4'] as $name) {
        nodeApiNode(14, [], ['name' => $name]);
    }

    $profile = ($this->profile)($format);
    $names = array_keys($profile['proxies']);

    expect($names)->toHaveCount(5)
        ->and($profile['groups']['♻️ 自动选择'])->toBe($names)
        ->and(array_slice($profile['groups']['🔰 手动选择'], 1, -1))->toBe($names)
        ->and($profile['first'])->toBe('#!MANAGED-CONFIG ' . Subscribe::getUniversalSubLink($this->user) . "/{$format} interval=21600 strict=false")
        ->and($profile['rules'][0])->toBe('DOMAIN,' . parse_url($_ENV['subUrl'], PHP_URL_HOST) . ',DIRECT');
})->with(['surge', 'surfboard']);

it('keeps what an older Surge does not know out of its sight', function (int $core, array $names) {
    nodeApiNode(14, [], ['name' => '1 Trojan']);
    nodeApiNode(15, ['hysteria2' => ['version' => 2]], ['name' => '2 Hysteria 2']);
    nodeApiNode(16, [], ['name' => '3 AnyTLS']);
    nodeApiNode(2, [], ['name' => '4 TUIC']);

    $profile = ($this->profile)('surge', $core);

    expect(array_keys($profile['proxies']))->toBe($names)
        ->and($profile['groups']['♻️ 自动选择'])->toBe($names)
        ->and(array_slice($profile['groups']['🔰 手动选择'], 1, -1))->toBe($names);
})->with([
    'iOS 6.0' => [6012000, ['1 Trojan', '2 Hysteria 2', '3 AnyTLS', '4 TUIC']],
    'iOS 5.21' => [6008000, ['1 Trojan', '2 Hysteria 2', '3 AnyTLS']],
    'iOS 5.11' => [22, ['1 Trojan', '2 Hysteria 2']],
    'iOS 5.7' => [0, ['1 Trojan']],
]);

it('gives Quantumult X only the nodes that its version knows', function (string $client, int $count) {
    $reality = [
        'enable_reality' => true,
        'reality-opts' => [
            'server_names' => ['cover.example.com'],
            'private_key' => rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '='),
            'short_ids' => ['ab'],
        ],
    ];

    $nodes = [
        'Trojan' => [14, []],
        'VLESS' => [11, ['enable_vless' => '1']],
        'Shadowsocks 2022' => [1, ['method' => '2022-blake3-aes-128-gcm', 'server_key' => 'c2VydmVyc2VydmVyc2VydA==']],
        'REALITY' => [11, ['enable_vless' => '1'] + $reality],
        'Vision' => [11, ['enable_vless' => '1', 'security' => 'tls', 'flow' => 'xtls-rprx-vision']],
        'AnyTLS' => [16, []],
        'AnyTLS with REALITY' => [16, $reality],
        'Hysteria 2' => [15, ['hysteria2' => ['version' => 2]]],
        'Mieru' => [17, []],
    ];

    foreach ($nodes as $name => [$sort, $config]) {
        nodeApiNode($sort, ['offset_port_node' => 443] + $config, ['name' => $name]);
    }

    $_SERVER['HTTP_USER_AGENT'] = $client;
    $given = array_map(static fn (string $line): string => substr($line, strpos($line, 'tag=') + 4), ($this->links)());

    expect($given)->toEqualCanonicalizing(array_slice(array_keys($nodes), 0, $count));
})->with([
    ['Quantumult%20X/1.4.9 (iPhone12,1; iOS 18.7.8)', 1],
    ['Quantumult%20X/1.5.0 (iPhone12,1; iOS 18.7.8)', 2],
    ['Quantumult%20X/1.5.1 (iPhone12,1; iOS 18.7.8)', 3],
    ['Quantumult%20X/1.5.4 (iPhone12,1; iOS 18.7.8)', 3],
    ['Quantumult%20X/1.5.5 (iPhone12,1; iOS 18.7.8)', 5],
    ['Quantumult%20X/1.8.1 (iPhone12,1; iOS 18.7.8)', 7],
    ['Quantumult%20X/1.9.1 (iPhone12,1; iOS 18.7.8)', 9],
    ['Mozilla/5.0', 9],
]);

it('takes websocket for ws in the profiles of the clients', function (int $sort) {
    $config = ['offset_port_node' => 443, 'security' => 'tls', 'host' => 'sni.example.com', 'path' => '/ws'];
    $node = nodeApiNode($sort, ['network' => 'ws'] + $config, ['name' => 'HK']);
    $formats = ['clash', 'surge', 'surfboard', 'quantumultx', 'loon'];
    $get = fn (string $format): string => Subscribe::getContent($this->user, $format);
    $short = array_map($get, $formats);
    $node->custom_config = json_encode(['network' => 'websocket'] + $config);
    $node->save();

    expect(array_map($get, $formats))->toBe($short)
        ->and($short[0])->toContain('path: /ws')
        ->and($short[4])->toContain('transport=ws');
})->with(['VMess' => 11, 'Trojan' => 14]);

it('does not take WebSocket for HTTPUpgrade when the node says that it is not', function (int $sort, string $format) {
    $config = ['offset_port_node' => 443, 'network' => 'ws', 'security' => 'tls', 'host' => 'sni.example.com', 'ws-opts' => ['path' => '/ws']];
    $node = nodeApiNode($sort, $config, ['name' => 'HK']);
    $plain = Subscribe::getContent($this->user, $format);
    $config['ws-opts']['v2ray-http-upgrade'] = false;
    $node->custom_config = json_encode($config);
    $node->save();

    expect(Subscribe::getContent($this->user, $format))->toBe($plain)->not->toBe('');
})->with(['VMess' => 11, 'Trojan' => 14])->with(['surfboard', 'quantumultx', 'loon']);

it('takes a node for HTTPUpgrade when that is its network, whatever its ws-opts say', function (int $sort) {
    $config = ['offset_port_node' => 443, 'network' => 'httpupgrade', 'security' => 'tls', 'host' => 'sni.example.com', 'ws-opts' => ['path' => '/up']];
    $node = nodeApiNode($sort, $config, ['name' => 'HK']);
    $formats = ['surge', 'surfboard', 'quantumultx', 'loon'];
    $get = fn (string $format): string => Subscribe::getContent($this->user, $format);
    $plain = array_map($get, $formats);
    $config['ws-opts']['v2ray-http-upgrade'] = false;
    $node->custom_config = json_encode($config);
    $node->save();

    expect(array_map($get, $formats))->toBe($plain)
        ->and($plain[0])->toContain('ws-http-upgrade=true')
        ->and(yaml_parse($get('clash'))['proxies'][0]['ws-opts']['v2ray-http-upgrade'])->toBeTrue();
})->with(['VMess' => 11, 'Trojan' => 14]);

it('opens TLS to a VMess node that says xtls, as its backend does', function () {
    $config = ['offset_port_node' => 443, 'network' => 'websocket', 'security' => 'tls', 'host' => 'sni.example.com', 'path' => '/ws'];
    $node = nodeApiNode(11, $config, ['name' => 'HK']);
    $formats = ['clash', 'surge', 'surfboard', 'quantumultx', 'loon', 'singbox'];
    $get = fn (string $format): string => Subscribe::getContent($this->user, $format);
    $tls = array_map($get, $formats);
    $node->custom_config = json_encode(['security' => 'xtls'] + $config);
    $node->save();

    expect(array_map($get, $formats))->toBe($tls)->and($tls[4])->toContain('over-tls=true');
});

it('gives Loon only the nodes that its build knows', function (string $client, int $count) {
    $keys = str_repeat('A', 43);
    $reality = [
        'enable_reality' => true,
        'reality-opts' => [
            'server_names' => ['cover.example.com'],
            'private_key' => rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '='),
            'short_ids' => ['ab'],
        ],
    ];
    $nodes = [
        'Trojan' => [14, []],
        'Shadowsocks 2022' => [1, ['method' => '2022-blake3-aes-128-gcm', 'server_key' => 'c2VydmVyc2VydmVyc2VydA==']],
        'REALITY' => [11, ['enable_vless' => '1'] + $reality],
        'Vision' => [11, ['enable_vless' => '1', 'security' => 'tls', 'flow' => 'xtls-rprx-vision']],
        'AnyTLS' => [16, []],
        'AnyTLS with REALITY' => [16, $reality],
        'REALITY with X25519MLKEM768' => [11, ['enable_vless' => '1', 'reality_x25519mlkem768' => true] + $reality],
        'XHTTP' => [11, ['enable_vless' => '1', 'network' => 'xhttp']],
        'encryption' => [11, [
            'enable_vless' => '1',
            'vless_encryption' => 'mlkem768x25519plus.native.0rtt.' . $keys,
            'vless_decryption' => 'mlkem768x25519plus.native.600s.' . $keys,
        ]],
        'Mieru' => [17, []],
        'gRPC' => [14, ['network' => 'grpc']],
    ];

    foreach ($nodes as $name => [$sort, $config]) {
        nodeApiNode($sort, ['offset_port_node' => 443] + $config, ['name' => $name]);
    }

    $_SERVER['HTTP_USER_AGENT'] = $client;
    preg_match_all('/^(.+?) = /m', Subscribe::getContent($this->user, 'loon'), $match);

    expect($match[1])->toEqualCanonicalizing(array_slice(array_keys($nodes), 0, $count));
})->with([
    ['Loon/731 CFNetwork/1410.0.3 Darwin/22.6.0', 1],
    ['Loon/791 CFNetwork/1410.0.3 Darwin/22.6.0', 1],
    ['Loon/792 CFNetwork/1410.0.3 Darwin/22.6.0', 2],
    ['Loon/841 CFNetwork/1410.0.3 Darwin/22.6.0', 2],
    ['Loon/842 CFNetwork/1410.0.3 Darwin/22.6.0', 4],
    ['Loon/944 CFNetwork/1410.0.3 Darwin/22.6.0', 4],
    ['Loon/945 CFNetwork/1410.0.3 Darwin/22.6.0', 5],
    ['Loon/969 CFNetwork/1410.0.3 Darwin/22.6.0', 5],
    ['Loon/970 CFNetwork/1410.0.3 Darwin/22.6.0', 7],
    ['Loon/1016 CFNetwork/1410.0.3 Darwin/22.6.0', 7],
    ['Loon/1017 CFNetwork/1410.0.3 Darwin/22.6.0', 8],
    ['Loon/1018 CFNetwork/1410.0.3 Darwin/22.6.0', 10],
    ['Loon/1021 CFNetwork/1410.0.3 Darwin/22.6.0', 11],
    ['Loon', 11],
]);

it('gives Loon links until the build that reads sni in its own syntax', function (string $client, bool $is_link) {
    nodeApiNode(14, ['offset_port_node' => 443, 'host' => 'sni.example.com'], ['name' => 'HK']);
    $_SERVER['HTTP_USER_AGENT'] = $client;

    expect(Subscribe::getContent($this->user, 'loon'))->toBe($is_link
        ? Subscribe::getContent($this->user, 'links')
        : "HK = Trojan,node.example.com,443,\"{$this->user->uuid}\",sni=sni.example.com,udp=true\r\n");
})->with([
    ['Loon/2.1.0 (iPhone; iOS 14.4; Scale/3.00)', true],
    ['Loon/730 CFNetwork/1410.0.3 Darwin/22.6.0', true],
    ['Loon/731 CFNetwork/1410.0.3 Darwin/22.6.0', false],
    ['Loon', false],
    ['Mozilla/5.0', false],
]);

it('has Loon offer X25519MLKEM768 to a REALITY server that requires it', function (int $sort, string $start) {
    $private = rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '=');
    $public = rtrim(strtr(base64_encode(sodium_crypto_scalarmult_base(str_repeat("\x11", 32))), '+/', '-_'), '=');
    nodeApiNode($sort, [
        'offset_port_node' => 443,
        'enable_vless' => '1',
        'enable_reality' => true,
        'reality_x25519mlkem768' => true,
        'reality-opts' => ['server_names' => ['cover.example.com'], 'private_key' => $private, 'short_ids' => ['ab']],
    ], ['name' => 'HK']);

    expect(Subscribe::getContent($this->user, 'loon'))->toBe("HK = {$start}sni=cover.example.com,public-key=\"{$public}\","
        . "short-id=ab,tls-profile=safari-ios-26,udp=true\r\n");
})->with([
    'VLESS' => [11, 'VLESS,node.example.com,443,"7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34",transport=tcp,over-tls=true,'],
    'AnyTLS' => [16, 'AnyTLS,node.example.com,443,"7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34",'],
]);

it('leaves out a node whose obfuscation password the client cannot read', function (string $format, string $password, bool $is_given) {
    nodeApiNode(15, ['hysteria2' => ['finalmask' => ['udp' => [
        ['type' => 'salamander', 'settings' => ['password' => $password]],
    ]]]], ['name' => 'HK']);
    $content = Subscribe::getContent($this->user, $format);

    expect(str_contains($format === 'loon' ? $content : (string) base64_decode($content), 'HK'))->toBe($is_given);
})->with([
    ['loon', 'se"cret', false],
    ['loon', 'se,cret', true],
    ['quantumultx', 'se,cret', false],
    ['quantumultx', 'se"cret', true],
]);

it('writes for Loon what a Shadowsocks node of many ports has', function (string $method, array $config, ?string $options) {
    $this->user->update(['port' => 10001, 'method' => $method]);
    nodeApiNode(0, $config, ['name' => 'HK']);

    expect(Subscribe::getContent($this->user, 'loon'))
        ->toBe($options === null ? '' : "HK = Shadowsocks,node.example.com,10001,{$method},\"password\",{$options}\r\n");
})->with([
    ['chacha20-ietf-poly1305', [], 'udp=true'],
    [
        'aes-256-gcm',
        ['plugin' => 'obfs', 'plugin_option' => ['mode' => 'http', 'host' => 'www.example.com']],
        'obfs-name=http,obfs-host=www.example.com,udp=true',
    ],
    ['aes-256-gcm', ['plugin' => 'v2ray-plugin', 'plugin_option' => ['mode' => 'websocket']], null],
    ['2022-blake3-chacha20-poly1305', [], null],
    ['none', [], null],
]);

it('gives Loon a node of each line, with the address in brackets for Mieru only', function () {
    foreach ([14 => 'HK, #1', 17 => 'JP = 2'] as $sort => $name) {
        nodeApiNode($sort, ['offset_port_node' => 443, 'host' => 'sni.example.com'], ['name' => $name, 'server' => '2001:db8::1']);
    }

    expect(Subscribe::getContent($this->user, 'loon'))
        ->toBe("HK， ＃1 = Trojan,2001:db8::1,443,\"{$this->user->uuid}\",sni=sni.example.com,udp=true\r\n"
            . "JP ＝ 2 = Mieru,[2001:db8::1],443,\"{$this->user->uuid}\",\"{$this->user->uuid}\",udp=true\r\n");
});

it('gives a profile that loads when there is no node for it', function () {
    nodeApiNode(17, [], ['name' => 'Mieru']);

    expect(($this->profile)('surge')['groups']['♻️ 自动选择'])->toBe(['REJECT']);
});

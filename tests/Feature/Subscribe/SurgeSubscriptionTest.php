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
});

it('writes a node the way each client reads it', function (int $sort, array $config, ?string $surge, ?string $surfboard, ?string $quantumultx) {
    nodeApiNode($sort, ['offset_port_user' => '8443'] + $config, ['name' => 'HK']);

    expect(($this->profile)('surge')['proxies'])->toBe($surge === null ? [] : ['HK' => $surge])
        ->and(($this->profile)('surfboard')['proxies'])->toBe($surfboard === null ? [] : ['HK' => $surfboard])
        ->and(($this->links)())->toBe([(string) $quantumultx]);
})->with(function () {
    $uuid = '7d2f6c1e-3b0a-4c55-9a51-2f1d8c0e6b34';
    $key = base64_encode(substr(hash('sha3-256', 'password'), 0, 16));
    $private = rtrim(strtr(base64_encode(str_repeat("\x11", 32)), '+/', '-_'), '=');
    $public = rtrim(strtr(base64_encode(sodium_crypto_scalarmult_base(str_repeat("\x11", 32))), '+/', '-_'), '=');
    $address = 'node.example.com, 8443';
    $tls = ['security' => 'tls', 'host' => 'sni.example.com'];
    $reality = [
        'enable_vless' => '1',
        'enable_reality' => true,
        'flow' => 'xtls-rprx-vision',
        'reality-opts' => ['server_names' => ['cover.example.com'], 'private_key' => $private, 'short_ids' => ['0123456789abcdef']],
    ];

    return [
        'Shadowsocks' => [
            1,
            ['method' => 'aes-128-gcm'],
            "ss, {$address}, encrypt-method=aes-128-gcm, password={$uuid}, udp-relay=true",
            "ss, {$address}, encrypt-method=aes-128-gcm, password={$uuid}, udp-relay=true",
            "shadowsocks=node.example.com:8443, method=aes-128-gcm, password={$uuid}, udp-relay=true, tag=HK",
        ],
        'Shadowsocks 2022' => [
            1,
            ['method' => '2022-blake3-aes-128-gcm', 'server_key' => 'c2VydmVyc2VydmVyc2VydA=='],
            "ss, {$address}, encrypt-method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true",
            "ss, {$address}, encrypt-method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true",
            "shadowsocks=node.example.com:8443, method=2022-blake3-aes-128-gcm, password=c2VydmVyc2VydmVyc2VydA==:{$key}, udp-relay=true, tag=HK",
        ],
        'VMess' => [
            11,
            ['network' => 'tcp'],
            "vmess, {$address}, username={$uuid}, vmess-aead=true, udp-relay=true",
            "vmess, {$address}, username={$uuid}, vmess-aead=true, udp-relay=true",
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, udp-relay=true, tag=HK",
        ],
        'VMess over TLS' => [
            11,
            ['network' => 'tcp', 'allow_insecure' => true] + $tls,
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, skip-cert-verify=true, udp-relay=true",
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, skip-cert-verify=true, udp-relay=true",
            "vmess=node.example.com:8443, method=chacha20-poly1305, password={$uuid}, obfs=over-tls, obfs-host=sni.example.com, "
                . 'tls-verification=false, udp-relay=true, tag=HK',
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
        ],
        'VMess over gRPC' => [11, ['network' => 'grpc', 'servicename' => 'x'] + $tls, null, null, null],
        'VMess over HTTPUpgrade' => [
            11,
            ['network' => 'httpupgrade', 'path' => '/up'] + $tls,
            "vmess, {$address}, username={$uuid}, vmess-aead=true, tls=true, sni=sni.example.com, ws=true, ws-http-upgrade=true, ws-path=/up, "
                . 'ws-headers=Host:sni.example.com, udp-relay=true',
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
        ],
        'VLESS over XHTTP' => [
            11,
            ['enable_vless' => '1', 'network' => 'xhttp', 'path' => '/x'] + $tls,
            "vless, {$address}, username={$uuid}, tls=true, sni=sni.example.com, xhttp=true, xhttp-path=/x, xhttp-host=sni.example.com, "
                . 'xhttp-mode=auto, udp-relay=true',
            null,
            null,
        ],
        'Trojan' => [
            14,
            ['host' => 'sni.example.com'],
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, udp-relay=true",
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, udp-relay=true",
            "trojan=node.example.com:8443, password={$uuid}, over-tls=true, tls-host=sni.example.com, tls-verification=true, udp-relay=true, tag=HK",
        ],
        'Trojan over WebSocket' => [
            14,
            ['host' => 'sni.example.com', 'network' => 'ws', 'path' => '/ws,1'],
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, ws=true, ws-path=\"/ws,1\", ws-headers=Host:sni.example.com, udp-relay=true",
            "trojan, {$address}, password={$uuid}, sni=sni.example.com, ws=true, ws-path=\"/ws,1\", ws-headers=Host:sni.example.com, udp-relay=true",
            "trojan=node.example.com:8443, password={$uuid}, obfs=wss, obfs-host=sni.example.com, obfs-uri=/ws,1, tls-verification=true, "
                . 'udp-relay=true, tag=HK',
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
            null,
        ],
        'AnyTLS' => [
            16,
            ['host' => 'sni.example.com'],
            "anytls, {$address}, password={$uuid}, sni=sni.example.com",
            "anytls, {$address}, {$uuid}, sni=sni.example.com",
            "anytls=node.example.com:8443, password={$uuid}, over-tls=true, tls-host=sni.example.com, tls-verification=true, udp-relay=true, tag=HK",
        ],
        'TUIC' => [
            2,
            ['host' => 'sni.example.com'],
            "tuic-v5, {$address}, uuid={$uuid}, password=password, sni=sni.example.com",
            null,
            null,
        ],
        'TUIC with the UUID for a password' => [
            2,
            ['host' => 'sni.example.com', 'user_key' => 'uuid', 'allow_insecure' => true],
            "tuic-v5, {$address}, uuid={$uuid}, password={$uuid}, sni=sni.example.com, skip-cert-verify=true",
            null,
            null,
        ],
        'Mieru' => [17, [], null, null, null],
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

it('gives a profile that loads when there is no node for it', function () {
    nodeApiNode(17, [], ['name' => 'Mieru']);

    expect(($this->profile)('surge')['groups']['♻️ 自动选择'])->toBe(['REJECT']);
});

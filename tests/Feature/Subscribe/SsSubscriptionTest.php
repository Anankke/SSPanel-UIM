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
use App\Services\Subscribe;

/** Standard Base64 of "aes-256-gcm:" . SS_SUB_PASSWD contains both "/" and "+", so the URL-safe alphabet is exercised. */
const SS_SUB_PASSWD = '?>?~~~fixedPasswd01';
const SS_SUB_USERINFO = 'YWVzLTI1Ni1nY206Pz4_fn5-Zml4ZWRQYXNzd2QwMQ';

function ssSubCreateUser(): User
{
    $suffix = bin2hex(random_bytes(6));
    $user = new User();
    $user->email = "sssub{$suffix}@example.invalid";
    $user->user_name = "sssub{$suffix}";
    $user->pass = quickPasswordHash('password');
    $user->api_token = bin2hex(random_bytes(32));
    $user->port = random_int(20000, 60000);
    $user->passwd = SS_SUB_PASSWD;
    $user->uuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
    $user->method = 'aes-256-gcm';
    $user->transfer_enable = 1099511627776;
    $user->u = 0;
    $user->d = 0;
    $user->node_iplimit = 0;
    $user->node_speedlimit = 0;
    $user->node_group = 0;
    $user->class = 0;
    $user->is_banned = 0;
    $user->class_expire = date('Y-m-d H:i:s', strtotime('+1 year'));
    $user->save();

    return $user;
}

function ssSubCreateNode(string $name, string $server, string $customConfig, int $sort = 0): Node
{
    $node = new Node();
    $node->name = $name;
    $node->server = $server;
    $node->password = bin2hex(random_bytes(32));
    $node->type = 1;
    $node->sort = $sort;
    $node->node_class = 0;
    $node->node_group = 0;
    $node->custom_config = $customConfig;
    $node->save();

    return $node;
}

/** Returns the subscription line whose fragment is the percent-encoded node name. */
function ssSubLine(string $content, string $name): string
{
    foreach (array_filter(explode(PHP_EOL, $content)) as $line) {
        if (str_ends_with($line, '#' . rawurlencode($name))) {
            return $line;
        }
    }

    throw new RuntimeException("No link named {$name} in the subscription.");
}

beforeEach(function () {
    $this->ssNodes = [];
    $this->ssUser = ssSubCreateUser();
    $suffix = bin2hex(random_bytes(4));
    $this->ssPlain = 'SS 节点 #1-' . $suffix;
    $this->ssObfs = 'ss-obfs-' . $suffix;
    $this->ssPluginOnly = 'ss-plugin-only-' . $suffix;
    $this->ssIpv6 = 'ss-ipv6-' . $suffix;
    $this->ssVmess = 'ss-vmess-' . $suffix;

    $this->ssNodes[] = ssSubCreateNode($this->ssPlain, 'ss.example.com', '{}');
    $this->ssNodes[] = ssSubCreateNode(
        $this->ssObfs,
        'obfs.example.com',
        '{"plugin":"obfs-local","plugin_option":"obfs=http;obfs-host=www.example.com"}'
    );
    $this->ssNodes[] = ssSubCreateNode($this->ssPluginOnly, 'plugin.example.com', '{"plugin":"v2ray-plugin"}');
    $this->ssNodes[] = ssSubCreateNode($this->ssIpv6, '2001:db8::1', '{}');
    $this->ssNodes[] = ssSubCreateNode(
        $this->ssVmess,
        'vmess.example.com',
        '{"offset_port_node":"443","network":"ws","security":"tls","host":"vmess.example.com"}',
        11
    );

    $this->ssConfigRow = Config::where('item', 'enable_ss_sub')->first();
    $this->ssConfigCreated = false;
    $this->ssConfigOriginal = null;
    if ($this->ssConfigRow === null) {
        $row = new Config();
        $row->item = 'enable_ss_sub';
        $row->value = '1';
        $row->class = 'subscribe';
        $row->is_public = 1;
        $row->type = 'bool';
        $row->default = '1';
        $row->mark = 'SS 订阅开关';
        $row->save();
        $this->ssConfigRow = $row;
        $this->ssConfigCreated = true;
    } else {
        $this->ssConfigOriginal = $this->ssConfigRow->value;
        $this->ssConfigRow->value = '1';
        $this->ssConfigRow->save();
    }
});

afterEach(function () {
    foreach ($this->ssNodes as $node) {
        $node->delete();
    }
    $this->ssUser->delete();

    if ($this->ssConfigCreated) {
        $this->ssConfigRow->delete();
    } else {
        $this->ssConfigRow->value = $this->ssConfigOriginal;
        $this->ssConfigRow->save();
    }
});

describe('SS subscription output', function () {
    it('renders ss:// URIs with an unpadded URL-safe Base64 body and a percent-encoded tag', function () {
        $content = Subscribe::getContent($this->ssUser, 'ss');
        $port = $this->ssUser->port;

        $line = ssSubLine($content, $this->ssPlain);
        $body = substr($line, strlen('ss://'), -strlen('#' . rawurlencode($this->ssPlain)));

        expect($line)->toStartWith('ss://')
            ->and($line)->toEndWith('#SS%20%E8%8A%82%E7%82%B9%20%231-' . substr($this->ssPlain, -8))
            ->and($body)->toMatch('/^[A-Za-z0-9_-]+$/')
            ->and(base64_decode(strtr($body, '-_', '+/'), true))
            ->toBe('aes-256-gcm:' . SS_SUB_PASSWD . '@ss.example.com:' . $port);

        expect($content)->not->toContain($this->ssVmess)
            ->and(count(array_filter(explode(PHP_EOL, trim($content)), static fn ($l) => ! str_starts_with($l, 'ss://'))))->toBe(0);
    });

    it('renders SIP002 ss:// URIs', function () {
        $content = Subscribe::getContent($this->ssUser, 'sip002');
        $port = $this->ssUser->port;

        expect(ssSubLine($content, $this->ssPlain))
            ->toBe('ss://' . SS_SUB_USERINFO . '@ss.example.com:' . $port . '#' . rawurlencode($this->ssPlain))
            ->and(ssSubLine($content, $this->ssObfs))
            ->toBe('ss://' . SS_SUB_USERINFO . '@obfs.example.com:' . $port
                . '/?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Dwww.example.com#' . $this->ssObfs)
            ->and(ssSubLine($content, $this->ssPluginOnly))
            ->toBe('ss://' . SS_SUB_USERINFO . '@plugin.example.com:' . $port . '/?plugin=v2ray-plugin#' . $this->ssPluginOnly)
            ->and(ssSubLine($content, $this->ssIpv6))
            ->toBe('ss://' . SS_SUB_USERINFO . '@[2001:db8::1]:' . $port . '#' . $this->ssIpv6);

        $parts = parse_url(ssSubLine($content, $this->ssObfs));
        parse_str($parts['query'], $query);
        expect($parts)->toMatchArray(['scheme' => 'ss', 'host' => 'obfs.example.com', 'port' => $port, 'path' => '/'])
            ->and(base64_decode(strtr($parts['user'], '-_', '+/'), true))->toBe('aes-256-gcm:' . SS_SUB_PASSWD)
            ->and($query)->toBe(['plugin' => 'obfs-local;obfs=http;obfs-host=www.example.com']);

        expect($content)->not->toContain($this->ssVmess);
    });

    it('gives each client simple-obfs in its own way, however the node writes it', function (string $config) {
        $name = 'obfs-either-' . substr($this->ssPlain, -8);
        $this->ssNodes[] = ssSubCreateNode($name, 'either.example.com', $config);
        $port = $this->ssUser->port;
        $get = fn (string $format): string => Subscribe::getContent($this->ssUser, $format);
        $named = static fn (array $nodes, string $key): array => array_column($nodes, null, $key)[$name];
        $line = static fn (string $text): string => array_values(preg_grep('/' . $name . '/', preg_split('/\R/', $text)))[0];
        $surge = "{$name} = ss, either.example.com, {$port}, encrypt-method=aes-256-gcm, password=" . SS_SUB_PASSWD
            . ', obfs=http, obfs-host=www.example.com, udp-relay=true';
        $env = $_ENV;

        try {
            expect($named(yaml_parse($get('clash'))['proxies'], 'name'))
                ->toMatchArray(['plugin' => 'obfs', 'plugin-opts' => ['mode' => 'http', 'host' => 'www.example.com']])
                ->and(ssSubLine($get('sip002'), $name))->toBe('ss://' . SS_SUB_USERINFO . "@either.example.com:{$port}"
                    . "/?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Dwww.example.com#{$name}")
                ->and($named(json_decode($get('sip008'), true)['servers'], 'remarks'))
                ->toMatchArray(['plugin' => 'obfs-local', 'plugin_opts' => 'obfs=http;obfs-host=www.example.com'])
                ->and($line($get('surge')))->toBe($surge)
                ->and($line($get('surfboard')))->toBe($surge)
                ->and($line(base64_decode($get('quantumultx'))))->toBe("shadowsocks=either.example.com:{$port}, method=aes-256-gcm, password="
                    . SS_SUB_PASSWD . ", obfs=http, obfs-host=www.example.com, udp-relay=true, tag={$name}")
                ->and($line($get('loon')))->toBe("{$name} = Shadowsocks,either.example.com,{$port},aes-256-gcm,\"" . SS_SUB_PASSWD
                    . '",obfs-name=http,obfs-host=www.example.com,udp=true');
        } finally {
            $_ENV = $env;
        }
    })->with([
        '{"plugin":"obfs","plugin_option":{"mode":"http","host":"www.example.com"}}',
        '{"plugin":"obfs-local","plugin_option":{"mode":"http","host":"www.example.com"}}',
        '{"plugin":"obfs","plugin_option":"obfs=http;obfs-host=www.example.com"}',
        '{"plugin":"obfs-local","plugin_option":"obfs=http;obfs-host=www.example.com"}',
    ]);

    it('gives a node with a plugin to the clients that can use it', function (string $config, ?array $clash, ?array $sip003, ?array $sing_box = null) {
        $name = 'plugin-' . substr($this->ssPlain, -8);
        $this->ssNodes[] = ssSubCreateNode($name, 'either.example.com', $config);
        $env = $_ENV;
        $read = function (string $format, string $list, string $key) use ($name): ?array {
            $content = Subscribe::getContent($this->ssUser, $format);

            return array_column(($format === 'clash' ? yaml_parse($content) : json_decode($content, true))[$list], null, $key)[$name] ?? null;
        };

        try {
            [$in_clash, $in_sing_box, $in_sip008, $in_v2ray] = [
                $read('clash', 'proxies', 'name'),
                $read('singbox', 'outbounds', 'tag'),
                $read('sip008', 'servers', 'remarks'),
                $read('v2rayjson', 'outbounds', 'tag'),
            ];
        } finally {
            $_ENV = $env;
        }

        $link = '/?plugin=' . rawurlencode(implode(';', array_filter($sip003 ?? []))) . "#{$name}";
        $links = Subscribe::getContent($this->ssUser, 'sip002');

        expect($in_clash === null ? null : [$in_clash['plugin'], $in_clash['plugin-opts']])->toBe($clash)
            ->and($in_sip008 === null ? null : [$in_sip008['plugin'], $in_sip008['plugin_opts']])->toBe($sip003)
            ->and(str_contains($links, "#{$name}"))->toBe($sip003 !== null)
            ->and(str_contains($links, $link))->toBe($sip003 !== null)
            ->and($in_sing_box === null ? null : [$in_sing_box['plugin'], $in_sing_box['plugin_opts']])->toBe($sing_box)
            ->and($in_v2ray)->toBeNull()
            ->and(Subscribe::getContent($this->ssUser, 'ss'))->not->toContain($name);
    })->with(function () {
        $clash = ['mode' => 'websocket', 'tls' => true, 'host' => 'cdn.example.com', 'path' => '/ws', 'mux' => false];
        $obfs = ['obfs-local', 'obfs=tls;obfs-host=www.example.com'];
        $certificate = 'MIIBDTCBwKADAgECAhRCtJu8OaDBxk+pCNL+Kv+77vzt1DAFBgMrZXAwDDEKMAgGA1UEAwwBYTAgFw0yNjEyMjkxNzQ5MTZaGA8yMTI2MTIwNTE3NDkxNlowDDEKMAgGA1UEAwwBYTAqMAUGAytlcAMhAPAryCiQ4+u9ELnYQUVlrayHtirHCKJXckQKrvcP2OJAozIwMDAdBgNVHQ4EFgQUO3IJ1+prhadTr7KZyHVlTP83HA0wDwYDVR0TAQH/BAUwAwEB/zAFBgMrZXADQQDVEDod/jBrAyBt8Uhnez+4RaAxv1BiBAZsheXnOkktLkEyl0+GhIL/da+PO/PTF0SINKgnBG40ybcSDDOVnv8A';
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($certificate, 64, "\n") . "-----END CERTIFICATE-----\n";
        $described = "Bag Attributes\n    friendlyName: a\nsubject=CN = a\n" . $pem;
        $second = "-----BEGIN CERTIFICATE-----\nMII\n-----END CERTIFICATE-----\n" . $pem;
        $pinned = ['v2ray-plugin', 'tls;host=a;certRaw=' . str_replace('=', '\=', $certificate)];

        return [
            'v2ray-plugin without options' => [
                '{"plugin":"v2ray-plugin"}', ['v2ray-plugin', ['mode' => 'websocket']], ['v2ray-plugin', ''], ['v2ray-plugin', ''],
            ],
            'v2ray-plugin in SIP003' => [
                '{"plugin":"v2ray-plugin","plugin_option":"tls;host=cdn.example.com;path=/a\\\\=b;mux=0"}',
                ['v2ray-plugin', ['tls' => true, 'host' => 'cdn.example.com', 'path' => '/a=b', 'mux' => false, 'mode' => 'websocket']],
                ['v2ray-plugin', 'tls;host=cdn.example.com;path=/a\=b;mux=0'],
                ['v2ray-plugin', 'tls;host=cdn.example.com;path=/a\=b;mux=0'],
            ],
            'v2ray-plugin as Clash has it' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => $clash]),
                ['v2ray-plugin', $clash],
                ['v2ray-plugin', 'tls;host=cdn.example.com;path=/ws;mux=0'],
                ['v2ray-plugin', 'tls;host=cdn.example.com;path=/ws;mux=0'],
            ],
            'v2ray-plugin over QUIC' => [
                '{"plugin":"v2ray-plugin","plugin_option":{"mode":"quic","host":"a"}}',
                null, ['v2ray-plugin', 'mode=quic;host=a'],
            ],
            'v2ray-plugin over QUIC with TLS' => [
                '{"plugin":"v2ray-plugin","plugin_option":"mode=quic;tls;host=a"}',
                null, ['v2ray-plugin', 'mode=quic;tls;host=a'], ['v2ray-plugin', 'mode=quic;tls;host=a'],
            ],
            'v2ray-plugin in a mode that sing-box does not know' => [
                '{"plugin":"v2ray-plugin","plugin_option":"mode=hysteria2;tls;host=a"}',
                null, ['v2ray-plugin', 'mode=hysteria2;tls;host=a'],
            ],
            'v2ray-plugin with a mux that is not a number' => [
                '{"plugin":"v2ray-plugin","plugin_option":"mux=true"}', ['v2ray-plugin', ['mode' => 'websocket']], ['v2ray-plugin', 'mux=true'],
            ],
            'v2ray-plugin with a certificate' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => $pinned[1]]), null, $pinned, $pinned,
            ],
            'v2ray-plugin with a certificate, as Clash has it' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => ['tls' => true, 'host' => 'a', 'certRaw' => $certificate]]),
                null, $pinned, $pinned,
            ],
            'v2ray-plugin with a certificate in lines' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw=\n" . chunk_split($certificate, 64, "\n")]),
                null, ['v2ray-plugin', "tls;certRaw=\n" . chunk_split($certificate, 64, "\n")], ['v2ray-plugin', "tls;certRaw=\n" . chunk_split($certificate, 64, "\n")],
            ],
            'v2ray-plugin with a whole PEM file' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw={$pem}"]),
                null, ['v2ray-plugin', "tls;certRaw={$pem}"], ['v2ray-plugin', "tls;certRaw={$pem}"],
            ],
            'v2ray-plugin with a chain of certificates' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw={$pem}{$pem}"]),
                null, ['v2ray-plugin', "tls;certRaw={$pem}{$pem}"], ['v2ray-plugin', "tls;certRaw={$pem}{$pem}"],
            ],
            'v2ray-plugin with a PEM file that says what is in it' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw={$described}"]),
                null, ['v2ray-plugin', "tls;certRaw={$described}"], ['v2ray-plugin', "tls;certRaw={$described}"],
            ],
            'v2ray-plugin with a certificate after one that cannot be read' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw={$second}"]),
                null, ['v2ray-plugin', "tls;certRaw={$second}"], ['v2ray-plugin', "tls;certRaw={$second}"],
            ],
            'v2ray-plugin with certificates without the lines between them' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => "tls;certRaw={$certificate}{$certificate}"]),
                null, ['v2ray-plugin', "tls;certRaw={$certificate}{$certificate}"],
            ],
            'v2ray-plugin with more behind the end of a PEM file' => [
                json_encode(['plugin' => 'v2ray-plugin', 'plugin_option' => 'tls;certRaw=' . rtrim($pem) . ',']),
                null, ['v2ray-plugin', 'tls;certRaw=' . rtrim($pem) . ','],
            ],
            'v2ray-plugin with an empty option' => [
                '{"plugin":"v2ray-plugin","plugin_option":"tls;;host=a;"}',
                ['v2ray-plugin', ['tls' => true, 'host' => 'a', 'mode' => 'websocket']], ['v2ray-plugin', 'tls;;host=a;'], ['v2ray-plugin', 'tls;host=a'],
            ],
            'simple-obfs with an empty option' => [
                '{"plugin":"obfs-local","plugin_option":";obfs=http;;obfs-host=a"}',
                ['obfs', ['mode' => 'http', 'host' => 'a']], ['obfs-local', ';obfs=http;;obfs-host=a'], ['obfs-local', 'obfs=http;obfs-host=a'],
            ],
            'v2ray-plugin with something else for a certificate' => [
                '{"plugin":"v2ray-plugin","plugin_option":"tls;certRaw=MII"}', null, ['v2ray-plugin', 'tls;certRaw=MII'],
            ],
            'v2ray-plugin with the path of a certificate' => [
                '{"plugin":"v2ray-plugin","plugin_option":"tls;host=a;cert=/a.pem"}', null, ['v2ray-plugin', 'tls;host=a;cert=/a.pem'],
            ],
            'v2ray-plugin with the path of a certificate, as Clash has it' => [
                '{"plugin":"v2ray-plugin","plugin_option":{"tls":true,"host":"a","cert":"/a.pem"}}',
                null, ['v2ray-plugin', 'tls;host=a;cert=/a.pem'],
            ],
            'simple-obfs by the name of its server' => [
                '{"plugin":"obfs-server","plugin_option":"obfs=tls;obfs-host=www.example.com"}',
                ['obfs', ['mode' => 'tls', 'host' => 'www.example.com']], $obfs, $obfs,
            ],
            'simple-obfs by its own name' => [
                '{"plugin":"simple-obfs","plugin_option":{"mode":"tls","host":"www.example.com"}}',
                ['obfs', ['mode' => 'tls', 'host' => 'www.example.com']], $obfs, $obfs,
            ],
            'simple-obfs without a mode' => ['{"plugin":"obfs-local"}', null, null],
            'simple-obfs without a mode, as Clash has it' => ['{"plugin":"obfs","plugin_option":{"host":"a"}}', null, null],
            'shadow-tls in SIP003' => ['{"plugin":"shadow-tls","plugin_option":"host=a"}', null, ['shadow-tls', 'host=a']],
            'gost-plugin as Clash has it' => [
                '{"plugin":"gost-plugin","plugin_option":{"mode":"websocket"}}', ['gost-plugin', ['mode' => 'websocket']], null,
            ],
            'jls as Clash has it' => [
                '{"plugin":"jls","plugin_option":{"host":"a","username":"b","password":"c"}}',
                ['jls', ['host' => 'a', 'username' => 'b', 'password' => 'c']], null,
            ],
            'one that Clash does not know' => ['{"plugin":"xray-plugin","plugin_option":"tls"}', null, ['xray-plugin', 'tls']],
        ];
    });

    it('takes a plugin that is empty or no name for none', function (string $config, int $sort = 0) {
        $name = 'plugin-' . substr($this->ssPlain, -8);
        $env = $_ENV;
        $formats = ['clash', 'singbox', 'sip002', 'sip008', 'ss', 'v2rayjson', 'surge', 'surfboard', 'quantumultx', 'loon'];
        $this->ssNodes[] = $node = ssSubCreateNode($name, 'either.example.com', '{"method":"aes-128-gcm"}', $sort);
        $get = fn (string $format): string => Subscribe::getContent($this->ssUser, $format);

        try {
            $without = array_map($get, $formats);
            $node->custom_config = $config;
            $node->save();

            expect(array_map($get, $formats))->toBe($without)->and($without[0])->toContain($name);
        } finally {
            $_ENV = $env;
        }
    })->with([
        ['{"plugin":"","plugin_option":""}'],
        ['{"plugin":"","plugin_option":"obfs=http"}'],
        ['{"plugin":"","plugin_option":{"mode":"http"}}'],
        ['{"plugin":false}'],
        ['{"plugin":["obfs-local"],"plugin_option":"obfs=http"}'],
        'of a single-port node' => ['{"method":"aes-128-gcm","plugin":false}', 1],
    ]);

    it('gives the plugin of a single-port node to the formats that have one', function () {
        $name = 'plugin-' . substr($this->ssPlain, -8);
        $config = '{"method":"aes-128-gcm","plugin":"obfs-local","plugin_option":"obfs=http;obfs-host=a"}';
        $this->ssNodes[] = ssSubCreateNode($name, 'single.example.com', $config, 1);
        $get = fn (string $format): string => Subscribe::getContent($this->ssUser, $format);
        $link = "@single.example.com:443/?plugin=obfs-local%3Bobfs%3Dhttp%3Bobfs-host%3Da#{$name}";

        expect(ssSubLine($get('sip002'), $name))->toEndWith($link)
            ->and(ssSubLine((string) base64_decode($get('links')), $name))->toEndWith($link)
            ->and(array_column(json_decode($get('sip008'), true)['servers'], null, 'remarks')[$name])
            ->toMatchArray(['plugin' => 'obfs-local', 'plugin_opts' => 'obfs=http;obfs-host=a']);
    });

    it('lists each Shadowsocks node once and no other node in SIP008', function () {
        $servers = json_decode(Subscribe::getContent($this->ssUser, 'sip008'), true)['servers'];
        $counts = array_count_values(array_column($servers, 'remarks'));

        expect($counts[$this->ssPlain])->toBe(1)
            ->and($counts[$this->ssObfs])->toBe(1)
            ->and($counts[$this->ssPluginOnly])->toBe(1)
            ->and($counts[$this->ssIpv6])->toBe(1)
            ->and($counts)->not->toHaveKey($this->ssVmess);
    });

    it('gives a single-port node to every format, once in each', function () {
        $name = 'ss-single-' . substr($this->ssPlain, -8);
        $this->ssNodes[] = ssSubCreateNode($name, 'single.example.com', '{"offset_port_node":"8388","method":"aes-128-gcm"}', 1);
        $uuid = $this->ssUser->uuid;
        $get = fn (string $format): string => Subscribe::getContent($this->ssUser, $format);
        $named = static fn (array $nodes, string $key): array => array_values(array_filter($nodes, static fn (array $node): bool => ($node[$key] ?? '') === $name));
        $link = 'ss://' . rtrim(strtr(base64_encode("aes-128-gcm:$uuid"), '+/', '-_'), '=') . "@single.example.com:8388#$name";
        $env = $_ENV;

        try {
            expect(ssSubLine($get('sip002'), $name))->toBe($link)
                ->and(array_count_values(explode(PHP_EOL, base64_decode($get('links'))))[$link])->toBe(1)
                ->and(ssSubLine($get('ss'), $name))
                ->toBe('ss://' . rtrim(strtr(base64_encode("aes-128-gcm:$uuid@single.example.com:8388"), '+/', '-_'), '=') . "#$name")
                ->and($named(json_decode($get('sip008'), true)['servers'], 'remarks')[0])
                ->toMatchArray(['server_port' => 8388, 'password' => $uuid, 'method' => 'aes-128-gcm'])
                ->and($named(yaml_parse($get('clash'))['proxies'], 'name')[0])
                ->toMatchArray(['type' => 'ss', 'port' => 8388, 'password' => $uuid, 'cipher' => 'aes-128-gcm'])
                ->and($named(json_decode($get('singbox'), true)['outbounds'], 'tag')[0])
                ->toMatchArray(['type' => 'shadowsocks', 'server_port' => 8388, 'password' => $uuid, 'method' => 'aes-128-gcm'])
                ->and($named(json_decode($get('v2rayjson'), true)['outbounds'], 'tag')[0])
                ->toMatchArray(['protocol' => 'shadowsocks', 'settings' => [
                    'address' => 'single.example.com', 'port' => 8388, 'method' => 'aes-128-gcm', 'password' => $uuid,
                ]]);
        } finally {
            $_ENV = $env;
        }
    });

    it('does not start SIP008 with an empty server when the first node is not Shadowsocks', function () {
        $this->ssNodes[] = ssSubCreateNode('0-trojan-' . substr($this->ssPlain, -8), 'trojan.example.com', '{}', 14);

        $servers = json_decode(Subscribe::getContent($this->ssUser, 'sip008'), true)['servers'];

        expect($servers)->not->toContain(null);
    });
});

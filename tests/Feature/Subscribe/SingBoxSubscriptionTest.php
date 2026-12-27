<?php

declare(strict_types=1);

use App\Models\Link;
use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Subscribe\SingBoxTemplate;

beforeEach(function () {
    $this->env = $_ENV;
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->server = $_SERVER;
    $this->template = (static function (): array {
        unset($_ENV['SingBox_Config']);
        $_SERVER['HTTP_USER_AGENT'] = 'SFM (sing-box 1.14.0; language zh_CN)';

        return AppProfile::get('SingBox_Config');
    })();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $this->user = nodeApiUser();
    $this->anytls = nodeApiNode(16, ['offset_port_node' => 443])->name;
    $this->trojan = nodeApiNode(14, ['offset_port_node' => 443])->name;
    $this->hopping = nodeApiNode(15, [
        'offset_port_node' => 443,
        'portHopping' => ['enabled' => true, 'ports' => '1000-2000', 'interval' => 30],
        'hysteria2' => ['version' => 2],
    ])->name;
    $this->token = bin2hex(random_bytes(8));
    $link = new Link();
    $link->userid = $this->user->id;
    $link->token = $this->token;
    $link->save();
    $this->profile = function (string $client, string $path = '/singbox', ?Closure $change = null): array {
        unset($_ENV['SingBox_Config']);
        $_SERVER['HTTP_USER_AGENT'] = $client;
        parse_str((string) parse_url($path, PHP_URL_QUERY), $_GET);
        AppProfile::get('SingBox_Config');
        $change === null || $change();

        return json_decode((string) $this->get('/sub/' . $this->token . $path, ['User-Agent' => $client])->getBody(), true);
    };
    $this->nodes = static fn (array $profile): array => array_column(array_slice($profile['outbounds'], 3), 'tag');
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
    $_GET = [];
});

it('gives TUIC the protocol that its servers ask for', function () {
    $name = nodeApiNode(2, ['offset_port_node' => 443, 'host' => 'sni.example.com'])->name;

    expect(array_column(($this->profile)('SFM (sing-box 1.14.0; language zh_CN)')['outbounds'], null, 'tag')[$name]['tls'])
        ->toBe(['enabled' => true, 'server_name' => 'sni.example.com', 'alpn' => ['h3']]);
});

it('gives sing-box 1.14 and later the template as it is', function (string $client, string $path = '/singbox') {
    $profile = ($this->profile)($client, $path);

    expect($profile['dns'])->toEqual($this->template['dns'])
        ->and($profile['route']['rule_set'])->toEqual($this->template['route']['rule_set'])
        ->and(($this->nodes)($profile))->toEqualCanonicalizing([$this->anytls, $this->trojan, $this->hopping]);
})->with([
    ['SFA (sing-box 1.14.11; language zh_Hans_CN)'],
    ['SFT (sing-box 1.15.0-beta.6; language zh_CN)', ''],
    ['Karing/1.2.29.3212 platform/linux;mihomo/1.19.28;sing-box 1.14.0'],
    ['serenity/1.2.0 (sing-box 1.14.0; Clash compatible)', ''],
    ['Mozilla/5.0', '?flag=sing-box/1.14.0'],
    ['SFA/1.12.0 (1; sing-box 1.12.0)', '/singbox?flag=sing-box%201.14.0'],
]);

it('gives sing-box 1.12 and 1.13 what they read', function (string $client, string $path = '/singbox') {
    $profile = ($this->profile)($client, $path);
    $rules = $profile['dns']['rules'];

    expect(json_encode($profile))->not->toContain('evaluate')->not->toContain('match_response')->not->toContain('http_client')
        ->and($rules)->toContain([
            'rule_set' => ['geoip-cn'],
            'action' => 'route',
            'server' => $_ENV['dns_select'],
            'disable_cache' => true,
            'client_subnet' => '111.222.0.0',
        ])
        ->and($rules)->toContain(['query_type' => ['A', 'AAAA'], 'action' => 'route', 'server' => 'fakeip', 'disable_cache' => true])
        ->and(array_unique(array_column($profile['route']['rule_set'], 'download_detour')))->toBe(['select'])
        ->and($profile['dns']['servers'])->toEqual($this->template['dns']['servers'])
        ->and(($this->nodes)($profile))->toEqualCanonicalizing([$this->anytls, $this->trojan, $this->hopping]);
})->with([
    ['SFA/1.12.0 (587; sing-box 1.12.0)'],
    ['SFI/1.13.2 (Build 3; sing-box 1.13.2; language zh-Hans_CN)', ''],
    ['SFM/1.12.25 (Build 1; sing-box 1.12.25; language zh-Hans)', '?flag=sing-box'],
    ['husi/1.0 (sing-box 1.13.0-rc.2)'],
    ['sing-box 1.12.19-neko-1', ''],
]);

it('gives a client that does not tell its version what 1.12, 1.13 and 1.14 all start with', function (string $client, string $path = '/singbox') {
    $profile = ($this->profile)($client, $path);
    $rules = $profile['dns']['rules'];

    expect(json_encode($rules))->not->toContain('evaluate')->not->toContain('match_response')->not->toContain('geoip-cn')
        ->and($profile['route']['rule_set'][0])->not->toHaveKey('http_client')
        ->and(($this->nodes)($profile))->toEqualCanonicalizing([$this->anytls, $this->trojan, $this->hopping]);
})->with([
    ['curl/8.5.0'],
    ['sing-box', ''],
    ['GUI.for.SingBox/v1.30.0', ''],
    ['HiddifyNext/4.1.1 (android) like ClashMeta v2ray sing-box', ''],
    ['NekoBox/Android/1.4.1 (Prefer ClashMeta Format)'],
    ['serenity/1.2.0 (sing-box unknown; Clash compatible)', ''],
]);

it('gives sing-box 1.11 its DNS format and no AnyTLS', function () {
    $profile = ($this->profile)('SFI/1.11.4 (Build 1; sing-box 1.11.4; language zh-Hans_CN)');
    $servers = array_column($profile['dns']['servers'], null, 'tag');

    expect($servers['local'])->toBe(['tag' => 'local', 'address' => 'local', 'detour' => 'direct'])
        ->and($servers['alidns'])->toBe(['tag' => 'alidns', 'address' => 'quic://223.6.6.6:853', 'detour' => 'direct'])
        ->and($servers['google'])->toBe(['tag' => 'google', 'address' => 'tls://8.8.8.8:853', 'detour' => 'select'])
        ->and($profile['dns']['fakeip']['enabled'])->toBeTrue()
        ->and($profile['dns']['rules'][0])->toBe(['outbound' => ['any'], 'server' => 'local'])
        ->and(json_encode($profile))->not->toContain('predefined')
        ->and($profile['route'])->not->toHaveKey('default_domain_resolver')
        ->and($profile['outbounds'][0]['outbounds'])->not->toContain($this->anytls)
        ->and(($this->nodes)($profile))->toEqualCanonicalizing([$this->trojan, $this->hopping]);
});

it('gives Hiddify up to 2.5.7 the nodes that its sing-box 1.8 reads', function () {
    $profile = ($this->profile)('HiddifyNext/2.5.7 (android) like ClashMeta v2ray sing-box', '');
    $nodes = array_column($profile['outbounds'], null, 'tag');

    expect($nodes)->not->toHaveKey($this->anytls)
        ->and($nodes[$this->hopping]['server_port'])->toBe(443)
        ->and($nodes[$this->hopping])->not->toHaveKeys(['server_ports', 'hop_interval']);
});

it('has the changes of the site in what every version gets', function (string $client) {
    $change = static function (): void {
        $_ENV['SingBox_Config']['log']['level'] = 'info';
        $_ENV['SingBox_Config']['route']['rules'][] = ['domain' => ['example.com'], 'outbound' => 'direct'];
    };
    $expected = ($this->profile)($client);
    $expected['log']['level'] = 'info';
    $expected['route']['rules'][] = ['domain' => ['example.com'], 'outbound' => 'direct'];

    expect(($this->profile)($client, '/singbox', $change))->toBe($expected);
})->with($clients = ['SFI/1.11.4 (Build 1; sing-box 1.11.4)', 'SFA/1.12.0 (1; sing-box 1.12.0)', 'curl/8.5.0', 'SFA (sing-box 1.14.11; language zh_CN)']);

it('gives every version the template of the site as it is if it has its own', function (string $client) {
    $own = [
        'dns' => ['rules' => [['action' => 'evaluate', 'server' => 'mine'], ['match_response' => true, 'server' => 'mine']]],
        'outbounds' => [['tag' => 'a', 'type' => 'selector', 'outbounds' => []], ['tag' => 'b', 'type' => 'urltest', 'outbounds' => []]],
        'route' => ['rule_set' => [['tag' => 'mine', 'http_client' => ['detour' => 'a']]]],
    ];
    $profile = ($this->profile)($client, '/singbox', static function () use ($own): void {
        $_ENV['SingBox_Config'] = $own;
    });

    expect($profile['dns'])->toBe($own['dns'])
        ->and($profile['route'])->toBe($own['route'])
        ->and($profile['outbounds'][0]['tag'])->toBe('a')
        ->and($profile)->toHaveCount(4);
})->with($clients);

it('converts a copy of the template that the site has changed', function (string $client, ?string $detour) {
    $_SERVER['HTTP_USER_AGENT'] = $client;
    $own = $this->template;
    $own['route']['rule_set'][] = $remote = ['tag' => 'mine', 'type' => 'remote', 'format' => 'binary', 'url' => 'https://example.com/mine.srs'];
    $own['route']['rule_set'][] = $inline = ['tag' => 'inline', 'type' => 'inline', 'rules' => [['domain' => ['example.com']]]];
    $own['route']['rule_set'][] = $old = ['tag' => 'old', 'download_detour' => 'direct'] + $remote;
    $is_fake = static fn (array $item): bool => in_array('fakeip', [$item['type'] ?? '', $item['server'] ?? ''], true);
    $own['dns']['servers'] = array_values(array_filter($own['dns']['servers'], static fn (array $server): bool => ! $is_fake($server)));
    $own['dns']['rules'] = array_values(array_filter($own['dns']['rules'], static fn (array $rule): bool => ! $is_fake($rule)));

    $converted = SingBoxTemplate::forClient($own);

    expect(array_slice($converted['route']['rule_set'], -3))->toBe([$remote, $inline, $old])
        ->and($converted['route']['rule_set'][0]['download_detour'] ?? null)->toBe($detour)
        ->and(json_encode($converted['dns']))->not->toContain('fakeip')
        ->and(SingBoxTemplate::forClient(['log' => []]))->toBe(['log' => []]);
})->with([
    ['SFI/1.11.4 (Build 1; sing-box 1.11.4)', 'select'],
    ['SFA/1.12.0 (1; sing-box 1.12.0)', 'select'],
    ['SFA/1.13.0 (1; sing-box 1.13.0)', 'select'],
    ['curl/8.5.0', 'select'],
    ['SFA (sing-box 1.14.11; language zh_CN)', null],
]);

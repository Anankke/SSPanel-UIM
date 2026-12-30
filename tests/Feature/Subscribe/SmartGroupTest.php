<?php

declare(strict_types=1);

use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Subscribe;

const FLCLASH = 'FlClash/v0.9.7 clash-verge Platform/android';
const MIHOMO = 'clash-verge/v2.6.0';

beforeEach(function () {
    $this->env = $_ENV;
    $this->server = $_SERVER;
    DB::connection()->beginTransaction();
    importTestSettings();
    AppProfile::get('Clash_Config');
    DB::table('node')->delete();
    $this->user = nodeApiUser();
    $this->lines = function (string $template, string $format = 'surge'): string {
        foreach (['local', 'config'] as $directory) {
            if (is_file(BASE_PATH . "/{$directory}/{$format}.conf")) {
                $this->markTestSkipped('the site has a template of its own');
            }
        }

        $file = BASE_PATH . "/config/{$format}.conf";
        file_put_contents($file, "[Proxy]\nHome = direct\nMine = socks5, 192.0.2.9, 1080\nLan = direct // a\nWan = direct # a\nNo = reject ; a\n"
            . "[Proxy Group]\n{$template}\n[Rule]");

        try {
            return explode("\n[Rule]", explode("[Proxy Group]\n", Subscribe::getContent($this->user, $format))[1])[0];
        } finally {
            unlink($file);
        }
    };
    $this->groups = function (string $client, string $format = 'clash'): array {
        $_SERVER['HTTP_USER_AGENT'] = $client;

        return yaml_parse(Subscribe::getContent($this->user, $format))['proxy-groups'];
    };
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
    $_GET = [];
});

it('gives a Clash client a smart group only from the version that has it', function (string $client, string $type) {
    nodeApiNode(14, [], ['name' => 'HK']);
    $_ENV['Clash_Group_Indexes'] = [];
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [
        ['name' => 'auto', 'type' => 'smart', 'interval' => 300, 'proxies' => ['{nodes}'], 'tolerance' => 20],
    ]];

    expect(($this->groups)($client))->toBe([
        ['name' => 'auto', 'type' => $type, 'interval' => 300, 'proxies' => ['HK'], 'tolerance' => 20],
    ]);
})->with([
    ['FlClash/v0.9.5 clash-verge Platform/android', 'url-test'],
    ['FlClash/v0.9.5-rs.2 clash-verge Platform/windows', 'url-test'],
    ['FlClash/v0.9.6 clash-verge Platform/windows', 'smart'],
    [FLCLASH, 'smart'],
    ['FlClash/v0.10.0 clash-verge Platform/macos', 'smart'],
    ['FlClash', 'url-test'],
    ['Stash/5.0.0 Clash/1.11.0', 'url-test'],
    ['Stash/5.1 Clash/1.11.0', 'smart'],
    ['Stash/5.1.0 Clash/1.11.0', 'smart'],
    ['StashCore/5.1.0 Stash/5.1.0 Clash/1.11.0', 'smart'],
    ['StashCore/5.0.0 Stash/5.0.0 Clash/1.11.0', 'url-test'],
    [MIHOMO, 'url-test'],
    ['mihomo/1.19.36', 'url-test'],
    ['ClashMetaForAndroid/2.12.33 Bettbox/v1.20.5', 'url-test'],
    ['FlClash/ClashMetaForAndroid/2.11.33.Bettbox', 'url-test'],
    ['clash-verge/v2.5.10 clash.meta/1.19.33 Stash/5.1.0 FlClash/v0.9.6', 'url-test'],
    ['', 'url-test'],
]);

it('puts only nodes into a smart group', function (array $group, array $smart, array $url_test, array $indexes = []) {
    nodeApiNode(14, [], ['name' => 'HK 1']);
    nodeApiNode(14, [], ['name' => 'JP 1']);
    $_ENV['Clash_Config'] = ['proxies' => [['name' => 'own', 'type' => 'socks5'], ['name' => 'lan', 'type' => 'direct']]];
    $_ENV['Clash_Group_Indexes'] = $indexes;
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [
        ['type' => 'smart', 'name' => 'auto'] + $group,
        ['name' => 'other', 'type' => 'select', 'proxies' => ['auto', 'DIRECT', '{nodes}']],
    ]];
    $other = ['name' => 'other', 'type' => 'select', 'proxies' => ['auto', 'DIRECT', 'HK 1', 'JP 1']];

    expect(($this->groups)(FLCLASH))->toBe([['type' => 'smart', 'name' => 'auto'] + $smart, $other])
        ->and(($this->groups)(MIHOMO))->toBe([['type' => 'url-test', 'name' => 'auto'] + $url_test, $other]);
})->with([
    'all' => [
        ['proxies' => ['DIRECT', 'other', 'own', 'lan', '{nodes}', 'REJECT']],
        ['proxies' => ['own', 'HK 1', 'JP 1']],
        ['proxies' => ['DIRECT', 'other', 'own', 'lan', 'HK 1', 'JP 1', 'REJECT']],
    ],
    'by name' => [
        ['proxies' => ['other', '{nodes:/hk/i}'], 'interval' => 300],
        ['proxies' => ['HK 1'], 'interval' => 300],
        ['proxies' => ['other', 'HK 1'], 'interval' => 300],
    ],
    'by index' => [
        ['proxies' => ['DIRECT', 'own']],
        ['proxies' => ['own', 'HK 1', 'JP 1']],
        ['proxies' => ['DIRECT', 'own', 'HK 1', 'JP 1']],
        [0],
    ],
    'fixed' => [['proxies' => ['own', 'DIRECT']], ['proxies' => ['own']], ['proxies' => ['own', 'DIRECT']]],
    'of a provider' => [['use' => ['mine']], ['use' => ['mine']], ['use' => ['mine']]],
    'of a provider too' => [
        ['use' => ['mine'], 'proxies' => ['DIRECT', '{nodes:/US/}']],
        ['use' => ['mine'], 'proxies' => []],
        ['use' => ['mine'], 'proxies' => ['DIRECT']],
    ],
    'whatever there is' => [['include-all' => true, 'filter' => 'HK'], ['include-all' => true, 'filter' => 'HK'], ['include-all' => true, 'filter' => 'HK']],
]);

it('gives every client the same group where there is no node for a smart one', function (array $members, array $indexes, array $expected) {
    $_ENV['Clash_Group_Indexes'] = $indexes;
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [['name' => 'auto', 'type' => 'smart', 'proxies' => $members]]];
    $group = [['name' => 'auto', 'type' => 'url-test', 'proxies' => $expected]];

    expect(($this->groups)(FLCLASH))->toBe($group)
        ->and(($this->groups)(MIHOMO))->toBe($group);
})->with([
    'all' => [['{nodes}'], [], ['REJECT']],
    'by name' => [['{nodes:/HK/}'], [], ['REJECT']],
    'by index' => [[], [0], ['REJECT']],
    'with another member' => [['DIRECT', '{nodes}'], [], ['DIRECT']],
]);

it('gives Stash a smart group of its own template', function () {
    nodeApiNode(14, [], ['name' => 'HK']);
    $_ENV['Stash_Config'] = $_ENV['Stash_Group_Indexes'] = [];
    $_ENV['Stash_Group_Config'] = ['proxy-groups' => [['name' => 'auto', 'type' => 'smart', 'proxies' => ['DIRECT', '{nodes}']]]];

    expect(($this->groups)('Stash/5.1.0 Clash/1.11.0', 'stash')[0])->toBe(['name' => 'auto', 'type' => 'smart', 'proxies' => ['HK']])
        ->and(($this->groups)('Stash/5.0.0 Clash/1.11.0', 'stash')[0])->toBe(['name' => 'auto', 'type' => 'url-test', 'proxies' => ['DIRECT', 'HK']]);
});

it('gives Surge a smart group from the version that has it', function (array $sorts, string $expected) {
    foreach ($sorts as $name => $sort) {
        nodeApiNode($sort, $sort === 15 ? ['hysteria2' => ['version' => 2]] : [], ['name' => $name]);
    }

    expect(($this->lines)('Auto = smart, $proxy_group, url=http://example.com/, interval=300'))->toBe($expected);
})->with([
    'nodes for all' => [
        ['HK' => 14, 'JP' => 14],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=22 Auto = smart, HK, JP, url=http://example.com/, interval=300
            Auto = url-test, HK, JP, url=http://example.com/, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'some for that version' => [
        ['HK' => 14, 'JP' => 15],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=22 Auto = smart, HK, JP, url=http://example.com/, interval=300
            Auto = url-test, HK, url=http://example.com/, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'some for a later one' => [
        ['HK' => 14, 'JP' => 2],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=6012000 Auto = smart, HK, JP, url=http://example.com/, interval=300
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" Auto = smart, HK, url=http://example.com/, interval=300
            Auto = url-test, HK, url=http://example.com/, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'only for a later one' => [
        ['JP' => 2],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=6012000 Auto = smart, JP, url=http://example.com/, interval=300
            Auto = url-test, REJECT, url=http://example.com/, interval=300 //!REQUIREMENT CORE_VERSION<6012000
            CONF,
    ],
    'none' => [[], 'Auto = url-test, REJECT, url=http://example.com/, interval=300'],
]);

it('puts only nodes into a smart group of Surge', function (string $template, string $smart, string $url_test) {
    nodeApiNode(14, [], ['name' => 'HK']);
    $others = "Sub = select, HK, DIRECT\n#!REQUIREMENT CORE_VERSION>=22 New = select, HK\n";

    expect(($this->lines)($others . $template))
        ->toBe("{$others}#!REQUIREMENT CORE_VERSION>=22 {$smart}\n{$url_test} //!REQUIREMENT CORE_VERSION<22");
})->with([
    'nodes and others' => [
        'Auto = smart, DIRECT, Sub, New, "Sub", Home, Mine, $proxy_group, REJECT-DROP, no-alert=true',
        'Auto = smart, Mine, HK, no-alert=true',
        'Auto = url-test, DIRECT, Sub, New, "Sub", Home, Mine, HK, REJECT-DROP, no-alert=true',
    ],
    'other names of built-in policies' => ['Auto = smart, Lan, Wan, No, Mine', 'Auto = smart, Mine', 'Auto = url-test, Lan, Wan, No, Mine'],
    'only its own' => ['Auto=smart,Mine,DIRECT', 'Auto=smart,Mine', 'Auto=url-test,Mine,DIRECT'],
    'commas in a parameter' => [
        'Auto = smart, $proxy_group, policy-priority="HK, 1:0.9;Sub:1.3", DIRECT',
        'Auto = smart, HK, policy-priority="HK, 1:0.9;Sub:1.3"',
        'Auto = url-test, HK, policy-priority="HK, 1:0.9;Sub:1.3", DIRECT',
    ],
    'a comment' => ['Auto = smart, $proxy_group // mine', 'Auto = smart, HK', 'Auto = url-test, HK'],
    'of a list' => [
        'Auto = smart, DIRECT, policy-path=https://example.com/x',
        'Auto = smart, policy-path=https://example.com/x',
        'Auto = url-test, DIRECT, policy-path=https://example.com/x',
    ],
    'a long line' => [
        'Auto = smart, DIRECT' . str_repeat(', Mine', 5000) . ' // mine',
        'Auto = smart' . str_repeat(', Mine', 5000),
        'Auto = url-test, DIRECT' . str_repeat(', Mine', 5000),
    ],
    'a long parameter' => [
        'Auto = smart, DIRECT, include-all-proxies=1, policy-regex-filter=' . str_repeat('(a|b)', 8000) . ' // mine',
        'Auto = smart, include-all-proxies=1, policy-regex-filter=' . str_repeat('(a|b)', 8000),
        'Auto = url-test, DIRECT, include-all-proxies=1, policy-regex-filter=' . str_repeat('(a|b)', 8000),
    ],
    'of all' => ['Auto = smart, include-all-proxies=1', 'Auto = smart, include-all-proxies=1', 'Auto = url-test, include-all-proxies=1'],
    'of another group' => ['Auto = smart, include-other-group=Sub', 'Auto = smart, include-other-group=Sub', 'Auto = url-test, include-other-group=Sub'],
]);

it('has one requirement on a line that comes with its own', function (string $template, string $expected) {
    nodeApiNode(14, [], ['name' => 'HK']);
    nodeApiNode(15, ['hysteria2' => ['version' => 2]], ['name' => 'JP']);
    nodeApiNode(2, [], ['name' => 'US']);

    expect(($this->lines)($template))->toBe($expected);
})->with([
    'before and after it' => [
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=22 Auto = smart, $proxy_group
            Auto = url-test, $proxy_group //!REQUIREMENT CORE_VERSION<22
            CONF,
        <<<'CONF'
            #!REQUIREMENT "(CORE_VERSION>=22) AND CORE_VERSION>=6012000" Auto = smart, HK, JP, US
            #!REQUIREMENT "(CORE_VERSION>=22) AND CORE_VERSION>=22 AND CORE_VERSION<6012000" Auto = smart, HK, JP
            #!REQUIREMENT "(CORE_VERSION>=22) AND CORE_VERSION<22" Auto = smart, HK
            #!REQUIREMENT "(CORE_VERSION<22) AND CORE_VERSION>=6012000" Auto = url-test, HK, JP, US
            #!REQUIREMENT "(CORE_VERSION<22) AND CORE_VERSION>=22 AND CORE_VERSION<6012000" Auto = url-test, HK, JP
            Auto = url-test, HK //!REQUIREMENT "(CORE_VERSION<22) AND CORE_VERSION<22"
            CONF,
    ],
    'for a system' => [
        'Phone = select, $proxy_group #!IOS-ONLY',
        <<<'CONF'
            #!REQUIREMENT "(SYSTEM=='iOS') AND CORE_VERSION>=6012000" Phone = select, HK, JP, US
            #!REQUIREMENT "(SYSTEM=='iOS') AND CORE_VERSION>=22 AND CORE_VERSION<6012000" Phone = select, HK, JP
            Phone = select, HK //!REQUIREMENT "(SYSTEM=='iOS') AND CORE_VERSION<22"
            CONF,
    ],
    'two of them' => [
        "#!REQUIREMENT \"CORE_VERSION>=22 AND SYSTEM=='macOS'\" All = select, \$proxy_group",
        <<<'CONF'
            #!REQUIREMENT "(CORE_VERSION>=22 AND SYSTEM=='macOS') AND CORE_VERSION>=6012000" All = select, HK, JP, US
            #!REQUIREMENT "(CORE_VERSION>=22 AND SYSTEM=='macOS') AND CORE_VERSION>=22 AND CORE_VERSION<6012000" All = select, HK, JP
            #!REQUIREMENT "(CORE_VERSION>=22 AND SYSTEM=='macOS') AND CORE_VERSION<22" All = select, HK
            CONF,
    ],
    'a comment' => [
        'All = select, $proxy_group // all',
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=6012000 All = select, HK, JP, US
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" All = select, HK, JP
            All = select, HK //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'no nodes on it' => ['Auto = smart, Mine #!IOS-ONLY', 'Auto = smart, Mine #!IOS-ONLY'],
]);

it('puts only nodes into a smart group with a requirement', function (string $template, string $expected) {
    expect(($this->lines)($template))->toBe($expected);
})->with([
    ['#!REQUIREMENT CORE_VERSION>=22 Auto = smart, $proxy_group', '#!REQUIREMENT CORE_VERSION>=22 Auto = url-test, REJECT'],
    ['#!REQUIREMENT CORE_VERSION>=22 Auto = smart, DIRECT, Mine', '#!REQUIREMENT CORE_VERSION>=22 Auto = smart, Mine'],
    ['Auto = smart, Mine, Home #!MACOS-ONLY', 'Auto = smart, Mine #!MACOS-ONLY'],
]);

it('gives Surge for iOS a smart group only where it is unlocked', function (string $client, ?string $unlocked, bool $is_smart) {
    nodeApiNode(14, [], ['name' => 'HK']);
    nodeApiNode(15, ['hysteria2' => ['version' => 2]], ['name' => 'JP']);
    $_SERVER['HTTP_USER_AGENT'] = $client;

    if ($unlocked !== null) {
        $_SERVER['HTTP_X_SURGE_UNLOCKED_FEATURES'] = $unlocked;
    }

    $type = $is_smart ? 'smart' : 'url-test';

    expect(($this->lines)("Auto = smart, \$proxy_group\nPhone = smart, Mine #!IOS-ONLY"))->toBe(<<<CONF
        #!REQUIREMENT CORE_VERSION>=22 Auto = {$type}, HK, JP
        Auto = url-test, HK //!REQUIREMENT CORE_VERSION<22
        Phone = {$type}, Mine #!IOS-ONLY
        CONF);
})->with([
    ['Surge iOS/4037 SurgeCore/6012000', 'proxy-chain, smart-group, load-balance', true],
    ['Surge iOS/4037 SurgeCore/6012000', 'proxy-chain, load-balance', false],
    ['Surge iOS/4037 SurgeCore/6012000', null, false],
    ['Surge iOS/3400', null, false],
    ['Surge Mac/12840 SurgeCore/6012000', null, true],
    ['Mozilla/5.0', null, true],
]);

it('leaves other lines of a Surge template as they are', function (string $template) {
    expect(($this->lines)($template))->toBe($template);
})->with([
    "#!REQUIREMENT CORE_VERSION>=22 Auto = smart, Mine\nAuto = url-test, Mine //!REQUIREMENT CORE_VERSION<22",
    'Auto = smart, Mine #!IOS-ONLY',
    '# Auto = smart, Mine',
    'smart = select, Mine, smart',
]);

it('gives Surfboard no smart group', function () {
    nodeApiNode(14, [], ['name' => 'HK']);

    expect(($this->lines)('Auto = smart, $proxy_group, DIRECT, interval=300', 'surfboard'))->toBe('Auto = url-test, HK, DIRECT, interval=300');
});

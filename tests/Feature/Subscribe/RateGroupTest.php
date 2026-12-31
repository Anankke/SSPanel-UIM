<?php

declare(strict_types=1);

use App\Services\AppProfile;
use App\Services\DB;
use App\Services\DynamicRate;
use App\Services\Subscribe;

const NOON_PEAK = [
    'traffic_rate' => 1,
    'is_dynamic_rate' => 1,
    'dynamic_rate_type' => DynamicRate::RANGES,
    'dynamic_rate_config' => '{"ranges":[{"start":"12:10","end":"12:20","rate":9}]}',
];

beforeEach(function () {
    $this->env = $_ENV;
    $this->server = $_SERVER;
    DB::connection()->beginTransaction();
    importTestSettings();
    AppProfile::get('Clash_Config');
    DB::table('node')->delete();
    $this->user = nodeApiUser();
    $this->addNodes = function (array $nodes): void {
        foreach ($nodes as [$name, $node]) {
            $node = is_array($node) ? $node : ['traffic_rate' => $node];
            $sort = $node['sort'] ?? 14;
            nodeApiNode($sort, $sort === 15 ? ['hysteria2' => ['version' => 2]] : [], ['name' => $name] + $node);
        }
    };
    $this->clash = function (array $groups, string $client = 'clash-verge/v2.6.0'): array {
        $_SERVER['HTTP_USER_AGENT'] = $client;
        $_ENV['Clash_Group_Indexes'] = [];
        $_ENV['Clash_Group_Config'] = ['proxy-groups' => $groups];

        return yaml_parse(Subscribe::getContent($this->user, 'clash'))['proxy-groups'];
    };
    $this->singBox = function (array $groups): array {
        $_ENV['SingBox_Config'] = ['outbounds' => array_map(
            static fn (string $tag, array $members): array => ['type' => 'urltest', 'tag' => $tag, 'outbounds' => $members],
            array_keys($groups),
            $groups
        )];

        return json_decode(Subscribe::getContent($this->user, 'singbox'), true)['outbounds'];
    };
    $this->lines = function (string $template, string $format = 'surge'): string {
        foreach (['local', 'config'] as $directory) {
            if (is_file(BASE_PATH . "/{$directory}/{$format}.conf")) {
                $this->markTestSkipped('the site has a template of its own');
            }
        }

        $file = BASE_PATH . "/config/{$format}.conf";
        file_put_contents($file, "[Proxy]\nMine = socks5, 192.0.2.9, 1080\n[Proxy Group]\n{$template}\n[Rule]");

        try {
            return explode("\n[Rule]", explode("[Proxy Group]\n", Subscribe::getContent($this->user, $format))[1])[0];
        } finally {
            unlink($file);
        }
    };
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
    $_GET = [];
});

it('puts only the nodes that never cost more into a group by rate', function () {
    ($this->addNodes)([['HK', 1], ['JP', 3], ['KR', 3.5], ['SG', 9], ['US', NOON_PEAK]]);
    $groups = ['low' => ['{nodes:<=3x}'], 'same' => ['{nodes:<=3}'], 'more' => ['{nodes:<=3.5x}'], 'all' => ['{nodes}']];
    $expected = ['low' => ['HK', 'JP'], 'same' => ['HK', 'JP'], 'more' => ['HK', 'JP', 'KR'], 'all' => ['HK', 'JP', 'KR', 'SG', 'US']];
    $clash = array_map(
        static fn (string $name, array $members): array => ['name' => $name, 'type' => 'url-test', 'proxies' => $members],
        array_keys($groups),
        $groups
    );
    $surge = "low = url-test, {nodes:<=3x}, interval=300\nsame = url-test, {nodes:<=3}, interval=300\nmore = url-test, {nodes:<=3.5x}, interval=300\nall = url-test, {nodes}, interval=300";
    $surge_expected = "low = url-test, HK, JP, interval=300\nsame = url-test, HK, JP, interval=300\nmore = url-test, HK, JP, KR, interval=300\nall = url-test, HK, JP, KR, SG, US, interval=300";
    $sing_box = ($this->singBox)($groups);

    expect(array_column(($this->clash)($clash), 'proxies', 'name'))->toBe($expected)
        ->and(array_column($sing_box, 'outbounds', 'tag'))->toBe($expected)
        ->and(array_column($sing_box, 'type'))->not->toContain('block')
        ->and(($this->lines)($surge))->toBe($surge_expected)
        ->and(($this->lines)($surge, 'surfboard'))->toBe($surge_expected);
});

it('gives a site a group of low rates beside one of all', function (array $nodes, string $type, array $low, array $sing_box_low, array $rest, array $all) {
    ($this->addNodes)($nodes);
    $without_9 = '{nodes:/^(?!.*HK 9)/i}';
    $clash = [
        ['name' => 'select', 'type' => 'select', 'proxies' => ['low', 'all', '{nodes}', 'DIRECT']],
        ['name' => 'low', 'type' => 'smart', 'proxies' => ['{nodes:<=3x}'], 'interval' => 300, 'lazy' => true],
        ['name' => 'all', 'type' => 'smart', 'proxies' => [$without_9], 'interval' => 300, 'lazy' => true],
    ];
    $clash_types = fn (string $client): array => array_column(($this->clash)($clash, $client), 'type');
    $clash_members = ['select' => ['low', 'all', ...$all, 'DIRECT'], 'low' => $low, 'all' => $rest];
    $sing_box = ($this->singBox)(['select' => ['low', 'all', '{nodes}'], 'low' => ['{nodes:<=3x}'], 'all' => [$without_9]]);
    $surge = static fn (string $type): string => 'select = select, low, all, $proxy_group, DIRECT' . "\n"
        . "low = {$type}, {nodes:<=3x}, url=http://example.com/, interval=300\nall = {$type}, {$without_9}, url=http://example.com/, interval=300";
    $lines = static fn (string $name, string $type, array $members): string => "{$name} = {$type}, " . implode(', ', $members) . ', url=http://example.com/, interval=300';
    $select = 'select = select, low, all, ' . implode(', ', $all) . ', DIRECT';
    $for_each_version = static fn (string $name, array $members): string => '#!REQUIREMENT CORE_VERSION>=22 ' . $lines($name, 'smart', $members) . "\n"
        . $lines($name, 'url-test', $members) . ' //!REQUIREMENT CORE_VERSION<22';

    foreach (['clash-verge/v2.6.0', 'FlClash/v0.9.7 clash-verge Platform/android'] as $client) {
        expect(array_column(($this->clash)($clash, $client), 'proxies', 'name'))->toBe($clash_members);
    }

    expect($clash_types('clash-verge/v2.6.0'))->toBe(['select', 'url-test', 'url-test'])
        ->and($clash_types('FlClash/v0.9.7 clash-verge Platform/android'))->toBe(['select', $type, 'smart'])
        ->and(array_column($sing_box, 'outbounds', 'tag'))->toBe([
            'select' => ['low', 'all', ...$all],
            'low' => $sing_box_low,
            'all' => $rest,
        ])
        ->and(array_column(array_filter($sing_box, static fn (array $outbound): bool => $outbound['type'] === 'block'), 'tag'))
        ->toBe($low === ['REJECT'] ? $sing_box_low : [])
        ->and(($this->lines)($surge('smart')))->toBe(implode("\n", [
            $select,
            $type === 'smart' ? $for_each_version('low', $low) : $lines('low', 'url-test', $low),
            $for_each_version('all', $rest),
        ]))
        ->and(($this->lines)($surge('url-test'), 'surfboard'))
        ->toBe(implode("\n", [$select, $lines('low', 'url-test', $low), $lines('all', 'url-test', $rest)]));
})->with([
    'with nodes of both' => [
        [['HK 1', 3], ['HK 9', 4], ['JP 1', 9]],
        'smart',
        ['HK 1'],
        ['HK 1'],
        ['HK 1', 'JP 1'],
        ['HK 1', 'HK 9', 'JP 1'],
    ],
    'with none of low rate' => [
        [['HK 9', 5], ['JP 1', 9]],
        'url-test',
        ['REJECT'],
        ['没有 3x 以内的节点'],
        ['JP 1'],
        ['HK 9', 'JP 1'],
    ],
]);

it('gives sing-box one way out for each rate that no node has', function () {
    ($this->addNodes)([['HK', 9]]);
    $sing_box = ($this->singBox)(['low' => ['{nodes:<=3x}'], 'too' => ['{nodes:/US/}', '{nodes:<=3x}'], 'lower' => ['{nodes:<=0.5x}'], 'read from a file' => ["{nodes:<=3x}\r\n"], 'all' => ['low', '{nodes:<=3x}']]);

    expect(array_column($sing_box, 'outbounds', 'tag'))->toBe([
        'low' => ['没有 3x 以内的节点'],
        'too' => ['没有 3x 以内的节点'],
        'lower' => ['没有 0.5x 以内的节点'],
        'read from a file' => ['没有 3x 以内的节点'],
        'all' => ['low'],
    ])->and(array_slice($sing_box, 5, 2))->toBe([
        ['type' => 'block', 'tag' => '没有 3x 以内的节点'],
        ['type' => 'block', 'tag' => '没有 0.5x 以内的节点'],
    ]);
});

it('gives sing-box a way out for a group that no node is in', function () {
    ($this->addNodes)([['HK', 1]]);
    $sing_box = ($this->singBox)(['US' => ['{nodes:/US/}'], 'JP' => ['{nodes:/JP/}'], 'all' => ['US', '{nodes}']]);

    expect(array_column($sing_box, 'outbounds', 'tag'))->toBe(['US' => ['没有符合的节点'], 'JP' => ['没有符合的节点'], 'all' => ['US', 'HK']])
        ->and(array_slice($sing_box, 3, 1))->toBe([['type' => 'block', 'tag' => '没有符合的节点']]);

    DB::table('node')->delete();

    expect(array_column(($this->singBox)(['all' => ['{nodes}']]), null, 'tag'))->toBe([
        'all' => ['type' => 'urltest', 'tag' => 'all', 'outbounds' => ['没有符合的节点']],
        '没有符合的节点' => ['type' => 'block', 'tag' => '没有符合的节点'],
    ]);
});

it('splits a group of Surge by version only where its own nodes differ', function (array $nodes, string $expected) {
    ($this->addNodes)($nodes);

    expect(($this->lines)("Low = smart, {nodes:<=3x}, interval=300\nAll = smart, {nodes}, interval=300"))->toBe($expected);
})->with([
    'more low ones later' => [
        [['HK', 1], ['JP', ['sort' => 2, 'traffic_rate' => 2]], ['US', 9]],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=6012000 Low = smart, HK, JP, interval=300
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" Low = smart, HK, interval=300
            Low = url-test, HK, interval=300 //!REQUIREMENT CORE_VERSION<22
            #!REQUIREMENT CORE_VERSION>=6012000 All = smart, HK, JP, US, interval=300
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" All = smart, HK, US, interval=300
            All = url-test, HK, US, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'more high ones later' => [
        [['HK', 1], ['JP', ['sort' => 2, 'traffic_rate' => 9]]],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=22 Low = smart, HK, interval=300
            Low = url-test, HK, interval=300 //!REQUIREMENT CORE_VERSION<22
            #!REQUIREMENT CORE_VERSION>=6012000 All = smart, HK, JP, interval=300
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" All = smart, HK, interval=300
            All = url-test, HK, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
    'low ones only later' => [
        [['HK', 9], ['JP', ['sort' => 2, 'traffic_rate' => 1]]],
        <<<'CONF'
            #!REQUIREMENT CORE_VERSION>=6012000 Low = smart, JP, interval=300
            Low = url-test, REJECT, interval=300 //!REQUIREMENT CORE_VERSION<6012000
            #!REQUIREMENT CORE_VERSION>=6012000 All = smart, HK, JP, interval=300
            #!REQUIREMENT "CORE_VERSION>=22 AND CORE_VERSION<6012000" All = smart, HK, interval=300
            All = url-test, HK, interval=300 //!REQUIREMENT CORE_VERSION<22
            CONF,
    ],
]);

it('keeps the condition that a site has written on a group of Surge', function () {
    ($this->addNodes)([['HK', 1], ['US', 9]]);

    expect(($this->lines)('#!REQUIREMENT CORE_VERSION>=22 Low = smart, {nodes:<=3x}, interval=300'))
        ->toBe('#!REQUIREMENT CORE_VERSION>=22 Low = smart, HK, interval=300');
});

it('places nodes in a group of Surge like in one of Clash', function (string $template, string $expected) {
    ($this->addNodes)([['HK 1', 1], ['HK, 2', 9], ['JP {nodes}', 1]]);

    expect(($this->lines)($template, 'surfboard'))->toBe($expected);
})->with([
    'by name' => ['A = select, {nodes:/^(?!.*(?:HK 1|x{2,3}))(?=.*HK)/i}, DIRECT', 'A = select, HK， 2, DIRECT'],
    'with other delimiters' => ['A = select, {nodes:~hk "?1|//|#~i} // mine', 'A = select, HK 1 // mine'],
    'each once' => ['A = select, {nodes:/HK/}, DIRECT, {nodes:<=1x}, {nodes}', 'A = select, HK 1, HK， 2, DIRECT, JP {nodes}'],
    'none' => ['A = url-test, {nodes:/US/}, {nodes:<=0.5x}, interval=300', 'A = url-test, REJECT, interval=300'],
    'none beside others' => ['A = url-test, Mine, {nodes:/US/}, interval=300', 'A = url-test, Mine, interval=300'],
    'all of them after some' => ['A = select, {nodes:<=1x}, DIRECT, $proxy_group', 'A = select, HK 1, JP {nodes}, DIRECT, HK， 2'],
    'none beside all' => ['A = select, {nodes:<=0.5x}, $proxy_group', 'A = select, HK 1, HK， 2, JP {nodes}'],
    'in a comment' => ["# A = select, {nodes}\n; A = select, {nodes}\n // A = select, {nodes:<=3x}", "# A = select, {nodes}\n; A = select, {nodes}\n // A = select, {nodes:<=3x}"],
    'not as a member' => ['A = select, DIRECT, url=http://example.com/{nodes}', 'A = select, DIRECT, url=http://example.com/{nodes}'],
]);

it('puts nodes only into the groups of a Surge profile', function () {
    ($this->addNodes)([['HK', 1]]);

    expect(($this->lines)("A = select, {nodes}\n[Host]\nB = select, {nodes}\n\n[Proxy Group] // more\nC = select, {nodes}", 'surfboard'))
        ->toBe("A = select, HK\n[Host]\nB = select, {nodes}\n\n[Proxy Group] // more\nC = select, HK");
});

it('goes by the rate of the node that a relay leads to', function () {
    [$costly, $cheap, $hidden] = array_map(
        static fn (array $node): int => nodeApiNode(14, [], $node)->id,
        [['name' => 'Costly', 'traffic_rate' => 9], ['name' => 'Cheap', 'traffic_rate' => 1], ['name' => 'Hidden', 'type' => 0] + NOON_PEAK]
    );
    ($this->addNodes)([
        ['To cheap', ['traffic_rate' => 9, 'parent_id' => $cheap]],
        ['To costly', ['traffic_rate' => 1, 'parent_id' => $costly]],
        ['To hidden', ['traffic_rate' => 1, 'parent_id' => $hidden]],
    ]);

    expect(($this->clash)([['name' => 'low', 'type' => 'select', 'proxies' => ['{nodes:<=3x}']]])[0]['proxies'])->toBe(['Cheap', 'To cheap'])
        ->and(($this->singBox)(['low' => ['{nodes:<=3x}'], 'all' => ['{nodes}']])[0]['outbounds'])->toBe(['Cheap', 'To cheap'])
        ->and(($this->lines)('Low = select, {nodes:<=3x}'))->toBe('Low = select, Cheap, To cheap');
});

it('takes no node by a rate that it cannot read', function (string $member, array $expected, string $block) {
    ($this->addNodes)([['Free', 0], ['HK', 0.5], ['JP', 3], ['SG', 9]]);
    $none = $expected === [];
    $reject = $none ? ['REJECT'] : $expected;

    expect(($this->clash)([['name' => 'low', 'type' => 'select', 'proxies' => [$member]]])[0]['proxies'])->toBe($reject)
        ->and(($this->singBox)(['low' => [$member], 'all' => ['{nodes}']])[0]['outbounds'])->toBe($none ? [$block] : $expected)
        ->and(($this->lines)("Low = select, {$member}"))->toBe('Low = select, ' . implode(', ', $reject))
        ->and(($this->lines)("Low = select, {$member}", 'surfboard'))->toBe('Low = select, ' . implode(', ', $reject));
})->with([
    ['{nodes:<=.5x}', ['Free', 'HK'], ''],
    ['{nodes:<= 3x}', ['Free', 'HK', 'JP'], ''],
    ['{nodes:<=3X}', ['Free', 'HK', 'JP'], ''],
    ['{nodes: <=3x}', ['Free', 'HK', 'JP'], ''],
    ['{nodes:≤3x}', ['Free', 'HK', 'JP'], ''],
    ['{nodes:<=0x}', ['Free'], ''],
    ['{nodes:<3x}', [], '没有 0x 以内的节点'],
    ['{nodes:<=abc}', [], '没有 0x 以内的节点'],
    ['{nodes:<=}', [], '没有 0x 以内的节点'],
    ['{nodes:<=-3x}', [], '没有 0x 以内的节点'],
]);

it('does not mix up the rates when a client does not get a node', function () {
    ($this->addNodes)([['A', ['sort' => 3, 'traffic_rate' => 1]], ['B', 9], ['C', 1]]);

    expect(($this->clash)([['name' => 'low', 'type' => 'select', 'proxies' => ['{nodes:<=3x}']]])[0]['proxies'])->toBe(['C'])
        ->and(($this->singBox)(['low' => ['{nodes:<=3x}']])[0]['outbounds'])->toBe(['C'])
        ->and(($this->lines)('Low = select, {nodes:<=3x}'))->toBe('Low = select, C')
        ->and(($this->lines)('Low = select, {nodes:<=3x}', 'surfboard'))->toBe('Low = select, C');
});

it('looks only at the nodes that a client gets', function () {
    ($this->addNodes)([['HK', 1], ['HK', ['sort' => 2, 'traffic_rate' => 9]], ['US', 9]]);

    expect(($this->lines)('Low = select, {nodes:<=3x}', 'surfboard'))->toBe('Low = select, HK')
        ->and(($this->clash)([['name' => 'low', 'type' => 'select', 'proxies' => ['{nodes:<=3x}']]])[0]['proxies'])->toBe(['REJECT']);
});

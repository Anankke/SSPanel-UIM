<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Extension;
use App\Services\Subscribe;
use Illuminate\Support\Collection;

beforeEach(function () {
    $this->env = $_ENV;
    $this->server = $_SERVER;
    $this->site = new ReflectionProperty(Extension::class, 'site');
    $this->core = $this->site->getValue();
    DB::connection()->beginTransaction();
    importTestSettings();
    AppProfile::get('Clash_Config');
    DB::table('node')->delete();
    $this->user = nodeApiUser();
    nodeApiNode(14, [], ['name' => 'HK 1', 'display_order' => 1]);
    nodeApiNode(16, ['offset_port_node' => 443], ['name' => 'JP 1', 'display_order' => 2]);
    nodeApiNode(14, [], ['name' => 'HK 2', 'display_order' => 3]);

    foreach (['Clash', 'Stash'] as $template) {
        $_ENV[$template . '_Config'] = ['mode' => 'rule'];
        $_ENV[$template . '_Group_Indexes'] = [0];
        $_ENV[$template . '_Group_Config'] = [
            'proxy-groups' => [
                ['name' => $template, 'type' => 'select', 'proxies' => ['DIRECT']],
                ['name' => 'Direct', 'type' => 'select', 'proxies' => ['DIRECT']],
            ],
            'rules' => ['MATCH,' . $template],
        ];
    }
});

afterEach(function () {
    $this->site->setValue(null, $this->core);
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
});

it('lets a site change the groups of Clash by the nodes that the client can use', function (string $format, string $client, array $names) {
    $this->site->setValue(null, new class() extends Extension {
        public function clashGroups(array $config, User $user, Collection $nodes): array
        {
            [$first] = $config['proxy-groups'];

            return [
                'proxy-groups' => [
                    ['name' => 'Menu', 'type' => 'select', 'proxies' => [$first['name'], 'Same', 'None']],
                    ['name' => 'Same', 'type' => 'fallback', 'hidden' => true, 'proxies' => $nodes->pluck('name')->all()],
                    ['name' => 'None', 'type' => 'select', 'proxies' => ['{nodes:/no such node/}']],
                    ...$config['proxy-groups'],
                ],
                'rules' => ['DOMAIN,' . $user->id . '.example.com,Menu', ...$config['rules']],
            ];
        }
    });
    $_SERVER['HTTP_USER_AGENT'] = $client;
    $profile = yaml_parse(Subscribe::getContent($this->user, $format));
    $own = ucfirst($format);

    expect($profile['proxy-groups'])->toBe([
        ['name' => 'Menu', 'type' => 'select', 'proxies' => [$own, 'Same', 'None']],
        ['name' => 'Same', 'type' => 'fallback', 'hidden' => true, 'proxies' => $names],
        ['name' => 'None', 'type' => 'select', 'proxies' => ['REJECT']],
        ['name' => $own, 'type' => 'select', 'proxies' => ['DIRECT', ...$names]],
        ['name' => 'Direct', 'type' => 'select', 'proxies' => ['DIRECT']],
    ])->and($profile['rules'])->toBe(['DOMAIN,' . $this->user->id . '.example.com,Menu', 'MATCH,' . $own]);
})->with([
    'a client that knows all nodes' => ['clash', 'clash-verge/v2.6.0', ['HK 1', 'JP 1', 'HK 2']],
    'a client that does not' => ['clash', 'clash-verge/v2.1.2', ['HK 1', 'HK 2']],
    'the template for Stash' => ['stash', 'Stash/5.1.0 Clash/1.11.0', ['HK 1', 'JP 1', 'HK 2']],
]);

it('makes a profile that Clash reads of what a site takes out', function () {
    $this->site->setValue(null, new class() extends Extension {
        public function clashGroups(array $config, User $user, Collection $nodes): array
        {
            unset($config['proxy-groups'][1], $config['rules'][0]);

            return [
                'proxy-groups' => [
                    ...$config['proxy-groups'],
                    5 => ['name' => 'Some', 'type' => 'select', 'proxies' => array_filter(['', 'HK 1'])],
                    6 => ['name' => 'None', 'type' => 'select', 'proxies' => []],
                    7 => ['name' => 'Smart', 'type' => 'smart'],
                    8 => ['name' => 'Provider', 'type' => 'select', 'use' => [1 => 'mine']],
                ],
                'rules' => $config['rules'],
            ];
        }
    });
    $_ENV['Clash_Group_Config']['proxy-groups'][0]['proxies'] = [];
    $_ENV['Clash_Group_Config']['rules'][] = 'MATCH,DIRECT';
    $_SERVER['HTTP_USER_AGENT'] = 'FlClash/v0.9.7 clash-verge Platform/android';
    $profile = yaml_parse(Subscribe::getContent($this->user, 'clash'));

    expect($profile['proxy-groups'])->toBe([
        ['name' => 'Clash', 'type' => 'select', 'proxies' => ['HK 1', 'JP 1', 'HK 2']],
        ['name' => 'Some', 'type' => 'select', 'proxies' => ['HK 1']],
        ['name' => 'None', 'type' => 'select', 'proxies' => ['REJECT']],
        ['name' => 'Smart', 'type' => 'url-test', 'proxies' => ['REJECT']],
        ['name' => 'Provider', 'type' => 'select', 'use' => ['mine']],
    ])->and($profile['rules'])->toBe(['MATCH,DIRECT']);
});

it('puts nodes only where a template with odd indexes says so', function (array|string|null $indexes) {
    $_ENV['Stash_Group_Indexes'] = $indexes;
    $_ENV['Stash_Group_Config']['proxy-groups'] = [
        ['name' => 'All', 'type' => 'select', 'proxies' => ['{nodes}']],
        ['name' => 'Direct', 'type' => 'select', 'proxies' => ['DIRECT']],
    ];

    expect(array_column(yaml_parse(Subscribe::getContent($this->user, 'stash'))['proxy-groups'], 'proxies', 'name'))
        ->toBe(['All' => ['HK 1', 'JP 1', 'HK 2'], 'Direct' => ['DIRECT']]);
})->with([
    'none' => [null],
    'text' => ['0'],
    'a list of text' => [['0', '1']],
    'one that is not there' => [[7]],
]);

it('goes by the place of a group where the site changes nothing', function () {
    $_ENV['Clash_Group_Config']['proxy-groups'] = [
        ['name' => 'Clash', 'type' => 'select', 'proxies' => ['DIRECT']],
        ['name' => 'Clash', 'type' => 'select', 'proxies' => ['DIRECT']],
        ['type' => 'select', 'proxies' => []],
    ];
    $_ENV['Clash_Group_Indexes'] = [0, 2];
    $_SERVER['HTTP_USER_AGENT'] = 'clash-verge/v2.6.0';

    expect(yaml_parse(Subscribe::getContent($this->user, 'clash'))['proxy-groups'])->toBe([
        ['name' => 'Clash', 'type' => 'select', 'proxies' => ['DIRECT', 'HK 1', 'JP 1', 'HK 2']],
        ['name' => 'Clash', 'type' => 'select', 'proxies' => ['DIRECT']],
        ['type' => 'select', 'proxies' => ['HK 1', 'JP 1', 'HK 2']],
    ]);
});

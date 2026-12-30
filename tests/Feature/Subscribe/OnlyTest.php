<?php

declare(strict_types=1);

use App\Models\Link;
use App\Models\SubscribeLog;
use App\Services\AppProfile;
use App\Services\DB;
use App\Services\DynamicRate;
use App\Services\Subscribe\Base;
use App\Services\Subscribe\Only;

beforeEach(function () {
    AppProfile::get('Clash_Config');
    DB::connection()->beginTransaction();
    importTestSettings();
    siteSetting('subscribe_tags', 'native=Native, all_open = Full unlock，HK=Never,not ok=Never,none=Nowhere,broken');
    siteSetting('subscribe_log', true);
    siteSetting('notify_new_subscribe', false);
    $this->server = $_SERVER;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    DB::table('node')->delete();
    $this->user = nodeApiUser(['u' => 1, 'd' => 2, 'transfer_enable' => 100, 'class_expire' => '2030-01-02 03:04:05']);
    $link = new Link();
    $link->userid = $this->user->id;
    $link->token = $this->token = bin2hex(random_bytes(8));
    $link->save();
    $noon = ['is_dynamic_rate' => 1, 'dynamic_rate_type' => DynamicRate::RANGES, 'dynamic_rate_config' => '{"ranges":[{"start":"12:10","end":"12:20","rate":9}]}'];

    foreach ([
        'HK 1 Native' => [], 'HK 2 Native Full unlock' => ['traffic_rate' => 3], 'JP 1 Full unlock' => ['traffic_rate' => 3.5],
        'JP 2' => ['traffic_rate' => 9], 'US 1' => $noon, 'Somewhere' => ['traffic_rate' => 0.5],
    ] as $name => $attributes) {
        $landing = nodeApiNode(14, [], ['name' => $name, 'traffic_rate' => 1, ...$attributes]);
    }

    nodeApiNode(14, [], ['name' => 'SG 1', 'traffic_rate' => 9, 'parent_id' => $landing->id]);
    $this->names = fn (string $query): array => array_column(
        yaml_parse((string) $this->get('/sub/' . $this->token . '/clash?' . $query, ['User-Agent' => 'clash-verge/v2.6.0'])->getBody())['proxies'],
        'name'
    );
});

afterEach(function () {
    $_SERVER = $this->server;
    DB::connection()->rollBack();
});

it('gives the nodes that the link asks for', function (string $query, array $names) {
    expect(($this->names)($query))->toBe($names);
})->with([
    'by the highest rate they can have' => ['only=3x', ['HK 1 Native', 'HK 2 Native Full unlock', 'SG 1', 'Somewhere']],
    'by a rate with decimals' => ['only=3.5x', ['HK 1 Native', 'HK 2 Native Full unlock', 'JP 1 Full unlock', 'SG 1', 'Somewhere']],
    'by the lower of two rates' => ['only=9x-0.5x', ['SG 1', 'Somewhere']],
    'by region' => ['only=JP', ['JP 1 Full unlock', 'JP 2']],
    'by any of the regions' => ['only=US-JP', ['JP 1 Full unlock', 'JP 2', 'US 1']],
    'by a name without a region' => ['only=ZZ', ['Somewhere']],
    'by tag' => ['only=native', ['HK 1 Native', 'HK 2 Native Full unlock']],
    'by all of the tags' => ['only=native-all_open', ['HK 2 Native Full unlock']],
    'by region and rate and tag' => ['only=JP-HK-3x-all_open', ['HK 2 Native Full unlock']],
    'with a word twice' => ['only=JP-JP-3.5x-3.5x', ['JP 1 Full unlock']],
    'as a form sends it' => ['only%5B%5D=JP&only%5B%5D=&only%5B%5D=3.5x', ['JP 1 Full unlock']],
]);

it('gives all nodes to a link that asks for none', function (string $query) {
    expect(($this->names)($query))->toHaveCount(7);
})->with(['', 'only', 'only=', 'only%5B%5D=', 'other=HK']);

it('says that no node is what the link asks for', function (string $query, string $format = 'clash') {
    $response = $this->get('/sub/' . $this->token . '/' . $format . '?' . $query);

    expect($response->getStatusCode())->toBe(404)
        ->and((string) $response->getBody())->toBe('{"ret":0,"msg":"没有符合条件的节点，请到用户中心重新选"}')
        ->and($response->getHeaderLine('Subscription-Userinfo'))->toBe('upload=1; download=2; total=100; expire=' . strtotime('2030-01-02 03:04:05'))
        ->and($response->getHeaderLine('Cache-Control'))->toBe('private, no-store')
        ->and((new SubscribeLog())->where('user_id', $this->user->id)->count())->toBe(0);
})->with([
    'a region without nodes' => ['only=KR'],
    'a rate that is too low' => ['only=0.1x'],
    'a tag without nodes' => ['only=none'],
    'in another format' => ['only=KR', 'json'],
    'a word that is not known' => ['only=HK-other'],
    'small letters' => ['only=hk'],
    'a tag that looks like a region' => ['only=HK-HK2'],
    'a tag that is written wrong in the settings' => ['only=broken'],
    'a rate without a number' => ['only=x'],
    'a rate below zero' => ['only=HK--1x'],
    'a rate with nothing before the point' => ['only=.5x'],
    'a hyphen at the end' => ['only=HK-'],
    'a rate that is too long' => ['only=99999999999999999999x'],
    'only hyphens' => ['only=--'],
    'other characters' => ['only=HK%20%22%3E%3Cscript%3E%0A'],
    'no text' => ['only=%FF%00'],
    'a line break behind it' => ['only=HK%0A'],
    'a list in a list' => ['only%5B%5D%5B%5D=HK'],
    'a list with an unknown word' => ['only%5B%5D=HK&only%5Ba%5D=b'],
    'too much' => ['only=' . str_repeat('HK-', 300) . 'HK'],
]);

it('writes the same words in one order', function (mixed $value, string $query) {
    expect(Only::of($value)->query())->toBe($query)
        ->and(Only::of(substr($query, 6))->query())->toBe($query);
})->with([
    [null, ''],
    ['JP-3x', '?only=JP-3x'],
    ['3x-JP', '?only=JP-3x'],
    ['native-03.50x-JP-all_open-HK-JP', '?only=HK-JP-3.5x-all_open-native'],
    [['JP', '', '3x', 'HK'], '?only=HK-JP-3x'],
    ['HK-"', '?only=-'],
    ['0.3333x', '?only=0.3333x'],
    ['0.000010x', '?only=0.00001x'],
    ['100x', '?only=100x'],
    [[['HK']], '?only=-'],
    [7, '?only=-'],
]);

it('keeps what the link asks for in the links of a profile', function (string $format, array $links) {
    $content = (string) $this->get('/sub/' . $this->token . '/' . $format . '?only=3x-HK-HK')->getBody();
    preg_match_all('~https://test\.example\.com/sub/[^\s"]+~', stripslashes($content), $found);

    expect($found[0])->toBe(array_map(fn (string $link): string => 'https://test.example.com/sub/' . $this->token . $link, $links));
})->with([
    'Surge' => ['surge', ['/surge?only=HK-3x']],
    'Surfboard' => ['surfboard', ['/surfboard?only=HK-3x']],
    'JSON' => ['json', ['/singbox?only=HK-3x', '/clash?only=HK-3x', '/hysteria2?only=HK-3x']],
]);

it('says so too where the client can use none of the nodes', function (string $format, array $nodes, int $status, string $client = 'pest') {
    DB::table('node')->delete();
    nodeApiNode(14, [], ['name' => 'US 1']);
    nodeApiNode(1, ['method' => 'aes-128-gcm'], ['name' => 'US 2']);

    foreach ($nodes as $sort => $config) {
        nodeApiNode($sort, $config, ['name' => 'HK ' . $sort]);
    }

    $_SERVER['HTTP_USER_AGENT'] = $client;
    $get = fn (string $query): object => $this->get('/sub/' . $this->token . '/' . $format . $query, ['User-Agent' => $client]);

    expect($get('?only=HK')->getStatusCode())->toBe($status)
        ->and($get('')->getStatusCode())->toBe(200)
        ->and((new SubscribeLog())->where('user_id', $this->user->id)->count())->toBe($status === 404 ? 1 : 2);
})->with([
    'Loon' => ['loon', [2 => []], 404, 'Loon/1037'],
    'Loon with one' => ['loon', [2 => [], 14 => []], 200, 'Loon/1037'],
    'SIP008' => ['sip008', [14 => []], 404],
    'SIP008 with one' => ['sip008', [14 => [], 1 => ['method' => 'aes-128-gcm']], 200],
    'V2Ray in JSON' => ['v2rayjson', [2 => []], 404],
    'V2Ray in JSON with one' => ['v2rayjson', [14 => []], 200],
    'links' => ['trojan', [2 => []], 404],
    'JSON, which has no nodes' => ['json', [2 => []], 200],
    'Clash of an earlier version' => ['clash', [16 => ['offset_port_node' => 443]], 404, 'clash-verge/v2.1.2'],
    'Clash' => ['clash', [16 => ['offset_port_node' => 443]], 200, 'clash-verge/v2.6.0'],
    'sing-box' => ['singbox', [17 => ['offset_port_node' => 443]], 404],
    'sing-box with one' => ['singbox', [17 => ['offset_port_node' => 443], 14 => []], 200],
    'Surge' => ['surge', [17 => ['offset_port_node' => 443]], 404],
    'Surge with one' => ['surge', [2 => []], 200],
    'Surfboard' => ['surfboard', [2 => []], 404],
    'Surfboard with one' => ['surfboard', [14 => []], 200],
]);

it('takes the nodes that it leaves out from the groups and the rules of a template', function () {
    $env = $_ENV;
    $_ENV['Clash_Config'] = ['proxies' => [['name' => 'JP 2', 'type' => 'direct']]];
    $_ENV['Clash_Group_Indexes'] = [0];
    $_ENV['Clash_Group_Config'] = [
        'proxy-groups' => [
            ['name' => 'All', 'type' => 'select', 'proxies' => ['JP 1 Full unlock', 'DIRECT']],
            ['name' => 'Some', 'type' => 'select', 'proxies' => ['JP 1 Full unlock', 'SG 1', 'JP 2', 'US 1']],
            ['name' => 'None', 'type' => 'select', 'proxies' => ['JP 1 Full unlock']],
            ['name' => 'US 1', 'type' => 'select', 'proxies' => ['DIRECT']],
        ],
        'rules' => ['DOMAIN,example.com,JP 1 Full unlock', 'IP-CIDR,192.0.2.0/24,SG 1,no-resolve', 'MATCH,US 1'],
    ];
    $_ENV['SingBox_Config'] = [
        'outbounds' => [
            ['type' => 'selector', 'tag' => 'All', 'outbounds' => ['JP 2', '{nodes}'], 'default' => 'JP 2'],
            ['type' => 'selector', 'tag' => 'None', 'outbounds' => ['JP 2']],
            ['type' => 'selector', 'tag' => 'US 1', 'outbounds' => ['All', 'JP 2']],
        ],
        'route' => ['rules' => [['domain' => ['JP 2'], 'outbound' => 'JP 2'], ['outbound' => 'US 1']], 'final' => 'JP 2', 'rule_set' => [['tag' => 'JP 2', 'download_detour' => 'JP 2']]],
        'dns' => ['servers' => [['tag' => 'JP 2', 'detour' => 'JP 2'], ['tag' => 'own', 'detour' => 'US 1']], 'final' => 'JP 2'],
        'inbounds' => [['tag' => 'in', 'detour' => 'JP 2']],
    ];

    try {
        $clash = yaml_parse((string) $this->get('/sub/' . $this->token . '/clash?only=ZZ-SG', ['User-Agent' => 'clash-verge/v2.6.0'])->getBody());
        $sing_box = json_decode((string) $this->get('/sub/' . $this->token . '/singbox?only=ZZ-SG')->getBody(), true);
        $whole = yaml_parse((string) $this->get('/sub/' . $this->token . '/clash', ['User-Agent' => 'clash-verge/v2.6.0'])->getBody());
    } finally {
        $_ENV = $env;
    }

    expect(array_column($clash['proxy-groups'], 'proxies', 'name'))->toBe([
        'All' => ['DIRECT', 'SG 1', 'Somewhere'], 'Some' => ['SG 1', 'JP 2', 'US 1'], 'None' => ['REJECT'], 'US 1' => ['DIRECT'],
    ])->and($clash['rules'])->toBe(['DOMAIN,example.com,REJECT', 'IP-CIDR,192.0.2.0/24,SG 1,no-resolve', 'MATCH,US 1'])
        ->and($whole['proxy-groups'][2]['proxies'])->toBe(['JP 1 Full unlock'])
        ->and(array_slice($sing_box['outbounds'], 0, 4))->toBe([
            ['type' => 'selector', 'tag' => 'All', 'outbounds' => ['SG 1', 'Somewhere']],
            ['type' => 'selector', 'tag' => 'None', 'outbounds' => ['没有符合的节点']],
            ['type' => 'selector', 'tag' => 'US 1', 'outbounds' => ['All']],
            ['type' => 'block', 'tag' => '没有符合的节点'],
        ])
        ->and($sing_box['route'])->toBe([
            'rules' => [['domain' => ['JP 2'], 'outbound' => '没有符合的节点'], ['outbound' => 'US 1']], 'final' => '没有符合的节点',
            'rule_set' => [['tag' => 'JP 2', 'download_detour' => '没有符合的节点']],
        ])
        ->and($sing_box['dns'])->toBe([
            'servers' => [['tag' => 'JP 2', 'detour' => '没有符合的节点'], ['tag' => 'own', 'detour' => 'US 1']], 'final' => 'JP 2',
        ])
        ->and($sing_box['inbounds'])->toBe([['tag' => 'in', 'detour' => 'JP 2']]);
});

it('takes them from a template of Surge too', function (string $format) {
    foreach (['local', 'config'] as $directory) {
        if (is_file(BASE_PATH . "/{$directory}/{$format}.conf")) {
            $this->markTestSkipped('the site has a template of its own');
        }
    }

    $file = BASE_PATH . "/config/{$format}.conf";
    file_put_contents($file, <<<'CONF'
        [Proxy]
        US 1 = socks5, 192.0.2.9, 1080
        [Proxy Group]
        All = select, JP 2, $proxy_group, DIRECT
        Some = url-test, JP 2, HK 1 Native, HK 2 Native Full unlock, US 1, interval=300 // JP 2
        None = select, JP 2, HK 1 Native
        [Rule]
        DOMAIN,example.com,JP 2
        IP-CIDR,192.0.2.0/24,HK 1 Native,no-resolve
        FINAL,None
        CONF);

    try {
        $profile = (string) $this->get('/sub/' . $this->token . '/' . $format . '?only=ZZ')->getBody();
    } finally {
        unlink($file);
    }

    expect(explode("[Proxy Group]\n", $profile)[1])->toBe(<<<'CONF'
        All = select, Somewhere, DIRECT
        Some = url-test, US 1, interval=300 // JP 2
        None = select, REJECT
        [Rule]
        DOMAIN,example.com,REJECT
        IP-CIDR,192.0.2.0/24,REJECT,no-resolve
        FINAL,None
        CONF);
})->with(['surge', 'surfboard']);

it('rejects by a rule only where its policy is a node that is left out', function (string $rule, string $expected) {
    expect(Only::rejected($rule, ['CN', 'HK 1', 'no-resolve']))->toBe($expected);
})->with([
    ['GEOIP,CN,DIRECT', 'GEOIP,CN,DIRECT'],
    ['GEOIP,CN,CN', 'GEOIP,CN,REJECT'],
    ['IP-CIDR,192.0.2.0/24,HK 1,no-resolve', 'IP-CIDR,192.0.2.0/24,REJECT,no-resolve'],
    ['IP-CIDR,192.0.2.0/24,HK 10,no-resolve', 'IP-CIDR,192.0.2.0/24,HK 10,no-resolve'],
    ['MATCH,CN', 'MATCH,REJECT'],
    ['FINAL, "HK 1", dns-failed // HK 1', 'FINAL,REJECT, dns-failed // HK 1'],
    ['AND,((GEOIP,CN),(NETWORK,udp)),HK 1', 'AND,((GEOIP,CN),(NETWORK,udp)),REJECT'],
    ['AND,((GEOIP,CN,CN),(NETWORK,udp)),DIRECT', 'AND,((GEOIP,CN,CN),(NETWORK,udp)),DIRECT'],
    ['DOMAIN-REGEX,^a{1,2}$,HK 1', 'DOMAIN-REGEX,^a{1,2}$,REJECT'],
    ["DOMAIN,a.test,CN\nGEOIP,CN,DIRECT\nFINAL,CN", "DOMAIN,a.test,REJECT\nGEOIP,CN,DIRECT\nFINAL,REJECT"],
]);

it('gives a template with nodes of its own even where the client can use no other', function (string $format, string $variable, array $config, ?string $own) {
    $env = $_ENV;
    $_ENV[$variable] = $config;
    $_ENV['Clash_Group_Config'] = ['proxy-groups' => [['name' => 'All', 'type' => 'select', 'proxies' => ['{nodes}', 'DIRECT']]]];
    $_ENV['Clash_Group_Indexes'] = [];
    $_SERVER['HTTP_USER_AGENT'] = 'ClashX/1.118.0';
    DB::table('node')->where('name', 'JP 2')->update(['sort' => 17]);
    DB::table('node')->where('name', 'JP 1 Full unlock')->delete();

    try {
        $response = $this->get('/sub/' . $this->token . '/' . $format . '?only=JP');
    } finally {
        $_ENV = $env;
    }

    expect($response->getStatusCode())->toBe($own === null ? 404 : 200)
        ->and((string) $response->getBody())->toContain($own ?? '没有符合条件的节点');
})->with([
    ['clash', 'Clash_Config', ['proxies' => [['name' => 'Mine', 'type' => 'socks5']]], 'Mine'],
    ['clash', 'Clash_Config', ['proxy-providers' => ['mine' => ['type' => 'http']]], 'mine'],
    ['clash', 'Clash_Config', ['proxies' => [['name' => 'Direct', 'type' => 'direct']]], null],
    ['singbox', 'SingBox_Config', ['outbounds' => [['type' => 'selector', 'tag' => 'All'], ['type' => 'socks', 'tag' => 'Mine'], ['type' => 'direct', 'tag' => 'd']]], 'Mine'],
    ['singbox', 'SingBox_Config', ['outbounds' => [['type' => 'selector', 'tag' => 'All'], ['type' => 'direct', 'tag' => 'd']], 'endpoints' => [['tag' => 'Mine']]], 'Mine'],
    ['singbox', 'SingBox_Config', ['outbounds' => [['type' => 'selector', 'tag' => 'All'], ['type' => 'direct', 'tag' => 'd']]], null],
    ['v2rayjson', 'V2RayJson_Config', ['outbounds' => [['protocol' => 'socks', 'tag' => 'Mine']]], 'Mine'],
    ['v2rayjson', 'V2RayJson_Config', ['outbounds' => [['protocol' => 'freedom', 'tag' => 'Mine']]], null],
]);

it('gives a template of Surge with nodes of its own', function (string $template, int $status) {
    foreach (['local', 'config'] as $directory) {
        if (is_file(BASE_PATH . "/{$directory}/surfboard.conf")) {
            $this->markTestSkipped('the site has a template of its own');
        }
    }

    DB::table('node')->where('name', 'JP 2')->update(['sort' => 2]);
    DB::table('node')->where('name', 'JP 1 Full unlock')->delete();
    $file = BASE_PATH . '/config/surfboard.conf';
    file_put_contents($file, $template);

    try {
        $response = $this->get('/sub/' . $this->token . '/surfboard?only=JP');
    } finally {
        unlink($file);
    }

    expect($response->getStatusCode())->toBe($status);
})->with([
    'a proxy' => ["[General]\nname = x\n[Proxy]\nDirect = direct\n# comment\nMine = socks5, 192.0.2.9, 1080\n\$proxies\n[Proxy Group]\nA = select, \$proxy_group", 200],
    'a proxy after many comments' => ["[Proxy]\n" . str_repeat("# Mine = direct\n", 20000) . "Mine = socks5, 192.0.2.9, 1080\n[Proxy Group]\nA = select, \$proxy_group", 200],
    'a list elsewhere' => ["[Proxy]\n\$proxies\n[Proxy Group]\nA = select, policy-path=https://example.com/list", 200],
    'none' => ["[General]\nname = x\n[Proxy]\nDirect = direct\n# Mine = socks5, 192.0.2.9, 1080\n\$proxies\n[Proxy Group]\nA = select, \$proxy_group", 404],
]);

it('says so for V2Ray in JSON where the template has no outbounds', function () {
    $config = $_ENV['V2RayJson_Config'];
    unset($_ENV['V2RayJson_Config']['outbounds']);
    DB::table('node')->where('name', 'JP 2')->update(['sort' => 2]);

    try {
        $status = $this->get('/sub/' . $this->token . '/v2rayjson?only=9x-JP-all_open')->getStatusCode();
        $none = $this->get('/sub/' . $this->token . '/v2rayjson?only=JP-9x')->getStatusCode();
        DB::table('node')->where('name', 'JP 1 Full unlock')->delete();
        $unread = $this->get('/sub/' . $this->token . '/v2rayjson?only=JP')->getStatusCode();
    } finally {
        $_ENV['V2RayJson_Config'] = $config;
    }

    expect([$status, $none, $unread])->toBe([200, 200, 404]);
});

it('leaves a format of a site its own methods', function () {
    $format = new class() extends Base {
        public function getContent($user): string
        {
            return $this->link(1);
        }

        private function link(int $id): string
        {
            return 'link ' . $id;
        }
    };

    expect($format->getContent($this->user))->toBe('link 1');
});

it('takes it on the link of V2Board too', function () {
    siteSetting('enable_v2board_api', true);
    $profile = yaml_parse((string) $this->get('/api/v1/client/subscribe?token=' . $this->token . '&flag=clash&only=JP')->getBody());

    expect(array_column($profile['proxies'], 'name'))->toBe(['JP 1 Full unlock', 'JP 2']);
});

<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\Import\OldTemplates;
use App\Services\Import\Templates;
use Illuminate\Filesystem\Filesystem;

const OLD_CLASH = <<<'YAML'
    mixed-port: 7890
    external-controller: 127.0.0.1:9090
    dns:
      enable: true
      nameserver: ['https://doh.example.com/dns-query']
    rule-providers:
      ads: { type: http, behavior: domain, url: "https://rules.example.com/ads.yaml", path: ./ads.yaml, interval: 86400 }
    proxies:
    proxy-groups:
      - { name: "$app_name", type: select, proxies: ["自动选择", "/HK|香港/i", DIRECT, "/JP/"] }
      - { name: "自动选择", type: url-test, proxies: [], url: "http://www.gstatic.com/generate_204", interval: 86400 }
      - { name: "it's all", type: select, proxies: }
    rules:
      - RULE-SET,ads,REJECT
      - MATCH,$app_name
    YAML;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('appName', "星'港");
    $this->env = $_ENV;
    $this->root = sys_get_temp_dir() . '/uim-templates-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/config', 0700, true);
    file_put_contents($this->root . '/config/appprofile.example.php', "<?php\n\$_ENV['SingBox_Config'] = ['the default'];\n\$_ENV['Clash_Config'] = ['port' => 1];\n");
    $this->add = fn (array|string|null ...$templates): array => (new Templates($this->root))->add(new OldTemplates(...$templates));
    $this->load = function (): array {
        $_ENV['subUrl'] = 'https://sub.example.com';
        require $this->root . '/config/appprofile.php';

        return $_ENV;
    };
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    (new Filesystem())->deleteDirectory($this->root);
});

it('turns a Clash template into one of this site', function () {
    expect(($this->add)(clash: OLD_CLASH))->toBe(['旧站自己的 Clash 模板已经放进 config/appprofile.php']);

    $env = ($this->load)();

    expect($env['SingBox_Config'])->toBe(['the default'])
        ->and($env['Clash_Config'])->toBe([
            'mixed-port' => 7890,
            'external-controller' => '127.0.0.1:9090',
            'dns' => ['enable' => true, 'nameserver' => ['https://doh.example.com/dns-query']],
            'rule-providers' => ['ads' => [
                'type' => 'http', 'behavior' => 'domain', 'url' => 'https://rules.example.com/ads.yaml', 'path' => './ads.yaml', 'interval' => 86400,
            ]],
        ])
        ->and($env['Clash_Group_Indexes'])->toBe([])
        ->and(array_column($env['Clash_Group_Config']['proxy-groups'], 'proxies', 'name'))->toBe([
            "星'港" => ['自动选择', 'DIRECT', '{nodes:/HK|香港/i}', '{nodes:/JP/}'],
            '自动选择' => ['{nodes}'],
            "it's all" => ['{nodes}'],
        ])
        ->and($env['Clash_Group_Config']['proxy-groups'][1]['interval'])->toBe(86400)
        ->and($env['Clash_Group_Config']['rules'])->toBe(['DOMAIN,sub.example.com,DIRECT', 'RULE-SET,ads,REJECT', "MATCH,星'港"]);
});

it('puts all of them into the profile at once', function () {
    $own = "<?php\n\nrequire __DIR__ . '/appprofile.example.php';\n\$_ENV['Clash_Config'] = ['port' => 2];\n";
    file_put_contents($this->root . '/config/appprofile.php', $own);
    $template = ['outbounds' => [['type' => 'selector', 'tag' => 'all', 'outbounds' => ['{nodes:~HK~u}']]]];

    expect(($this->add)(clash: OLD_CLASH, stash: "mode: rule\nproxy-groups: [{ name: all, type: select, proxies: [/HK/] }]", sing_box: $template))
        ->toBe(['旧站自己的 Clash、Stash、sing-box 模板已经放进 config/appprofile.php'])
        ->and(file_get_contents($this->root . '/config/appprofile.php.bak'))->toBe($own);

    $env = ($this->load)();

    expect($env['SingBox_Config'])->toBe($template)
        ->and($env['Clash_Config']['mixed-port'])->toBe(7890)
        ->and($env['Stash_Config'])->toBe(['mode' => 'rule'])
        ->and($env['Stash_Group_Config']['proxy-groups'][0]['proxies'])->toBe(['{nodes:/HK/}']);
});

it('leaves the rest of the profile as it is, however often it runs', function () {
    $own = "<?php\n\nrequire __DIR__ . '/appprofile.example.php';\n// Mine\n\$_ENV['SingBox_Config'] = ['mine'];\n\$_ENV['Clash_Config'] = ['port' => 2];\n";
    file_put_contents($this->root . '/config/appprofile.php', $own);
    ($this->add)(clash: OLD_CLASH);
    $once = file_get_contents($this->root . '/config/appprofile.php');
    ($this->add)(clash: OLD_CLASH);

    expect(file_get_contents($this->root . '/config/appprofile.php'))->toBe($once)->toContain('// Mine')
        ->and(file_get_contents($this->root . '/config/appprofile.php.bak'))->toBe($own)
        ->and(($this->load)())->toMatchArray(['SingBox_Config' => ['mine'], 'Clash_Group_Indexes' => []]);
});

it('takes the profiles of Surge and Surfboard as they are, also through a link to a file that is not there yet', function () {
    mkdir($this->root . '/data');
    symlink($this->root . '/data/surge.conf', $this->root . '/config/surge.conf');

    expect(($this->add)(surge: '[Proxy] of Surge', surfboard: '[Proxy] of Surfboard'))->toHaveCount(2)
        ->and(file_get_contents($this->root . '/data/surge.conf'))->toBe('[Proxy] of Surge')
        ->and(file_get_contents($this->root . '/config/surfboard.conf'))->toBe('[Proxy] of Surfboard');
});

it('says what it could not bring', function () {
    $notes = (new Templates($this->root))->add(new OldTemplates(clash: "a: [b\n", others: ['Stash']));

    expect($notes)->toHaveCount(2)
        ->and($notes[0])->toContain('没有带过来')->toContain('Clash')
        ->and($notes[1])->toContain('没有带过来')->toContain('Stash')
        ->and(is_file($this->root . '/config/appprofile.php'))->toBeFalse()
        ->and(($this->add)())->toBe([]);
});

<?php

declare(strict_types=1);

use App\Services\AppProfile;
use App\Services\DB;

function appProfile(string $singBox, string $rule, string $port = '7890'): string
{
    return <<<PHP
        <?php

        declare(strict_types=1);

        \$_ENV['V2RayJson_Config'] = ['log' => 'none; really'];

        // Android only
        \$isSfaVisitor = str_contains(\$_SERVER['HTTP_USER_AGENT'] ?? '', 'SFA');

        \$_ENV['SingBox_Config'] = ['dns' => \$_ENV['dns_select'], 'version' => '{$singBox}', 'vpn' => \$isSfaVisitor];

        \$_ENV['Clash_Config'] = ['port' => {$port}];

        // Where the nodes go
        \$_ENV['Clash_Group_Indexes'] = [0];

        \$_ENV['Clash_Group_Config'] = [
            // Groups
            'proxy-groups' => [['name' => 'Proxy']],
            'rules' => ['{$rule}'],
        ];

        PHP;
}

beforeEach(function () {
    DB::init();
    $this->root = sys_get_temp_dir() . '/uim-profile-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/config', 0700, true);
    $_ENV['dns_select'] = 'google';
    $git = 'cd ' . escapeshellarg($this->root) . ' && git -c user.name=t -c user.email=t@example.com ';
    exec($git . 'init -q .');
    $this->release = function (string $defaults) use ($git): void {
        file_put_contents($this->root . '/config/appprofile.example.php', $defaults);
        exec($git . 'add -A && ' . substr($git, strpos($git, 'git')) . 'commit -qm x');
    };
    $this->own = fn (?string $source = null): string|int|false => $source === null
        ? file_get_contents($this->root . '/config/appprofile.php')
        : file_put_contents($this->root . '/config/appprofile.php', $source);
    // What the panel gets to see
    $this->templates = function (): array {
        $before = $_ENV;
        require $this->root . '/config/appprofile.php';
        $templates = array_diff_key($_ENV, $before);
        $_ENV = $before;

        return $templates;
    };

    ($this->release)(appProfile('1.11', 'MATCH,A'));
    ($this->release)(appProfile('1.14', 'MATCH,B'));
});

afterEach(function () {
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('lets a site that changed nothing follow the defaults', function () {
    ($this->own)(appProfile('1.11', 'MATCH,A'));
    ($this->release)(appProfile('1.15', 'MATCH,C'));

    expect((new AppProfile($this->root))->shrink())
        ->toBe(['followed' => ['V2RayJson', 'sing-box', 'Clash', 'Clash 分组与规则'], 'kept' => []])
        ->and(($this->templates)()['SingBox_Config']['version'])->toBe('1.15')
        ->and(($this->templates)()['Clash_Group_Config']['rules'])->toBe(['MATCH,C'])
        ->and(($this->own)())->not->toContain('isSfaVisitor')
        ->and(file_get_contents($this->root . '/config/appprofile.php.bak'))->toBe(appProfile('1.11', 'MATCH,A'))
        ->and(scandir($this->root . '/config'))->toHaveCount(5)
        ->and((new AppProfile($this->root))->shrink())->toBeNull();
});

it('keeps the parts a site changed, with their comments', function () {
    ($this->own)(appProfile('1.11', 'MATCH,Mine'));

    expect((new AppProfile($this->root))->shrink())
        ->toBe(['followed' => ['V2RayJson', 'sing-box', 'Clash'], 'kept' => ['Clash 分组与规则']])
        ->and(($this->templates)()['SingBox_Config']['version'])->toBe('1.14')
        ->and(($this->templates)()['Clash_Group_Config']['rules'])->toBe(['MATCH,Mine'])
        ->and(($this->own)())->toContain('// Where the nodes go')->toContain('// Groups')->not->toContain('V2RayJson');
});

it('keeps what the site added after the copy', function () {
    ($this->own)(appProfile('1.14', 'MATCH,B') . <<<'PHP'
        // My own rule
        $_ENV['Clash_Group_Config']['rules'][] = 'DOMAIN,mine.example,Proxy';
        PHP);

    expect((new AppProfile($this->root))->shrink()['kept'])->toBe([])
        ->and(($this->templates)()['Clash_Group_Config']['rules'])->toBe(['MATCH,B', 'DOMAIN,mine.example,Proxy'])
        ->and(($this->own)())->toContain('// My own rule');
});

it('keeps a variable of the defaults that a kept part needs', function () {
    ($this->own)(appProfile('mine', 'MATCH,B'));

    expect((new AppProfile($this->root))->shrink()['kept'])->toBe(['sing-box'])
        ->and(($this->templates)()['SingBox_Config'])->toBe(['dns' => 'google', 'version' => 'mine', 'vpn' => false]);
});

it('gives a site the parts that its old copy did not have yet', function () {
    ($this->own)("<?php\n\$_ENV['Clash_Config'] = ['port' => 1];\n");

    expect((new AppProfile($this->root))->shrink())
        ->toBe(['followed' => ['V2RayJson', 'sing-box', 'Clash 分组与规则'], 'kept' => ['Clash']])
        ->and(($this->templates)()['Clash_Config'])->toBe(['port' => 1])
        ->and(($this->templates)()['SingBox_Config']['version'])->toBe('1.14');
});

it('names the parts of its own whose default an upgrade changed', function () {
    ($this->own)("<?php\nrequire __DIR__ . '/appprofile.example.php';\n"
        . "\$_ENV['SingBox_Config'] = ['mine'];\n\$_ENV['Clash_Config'] = ['mine'];\n");
    ($this->release)(appProfile('1.15', 'MATCH,C'));
    exec('git -C ' . escapeshellarg($this->root) . ' update-ref ORIG_HEAD HEAD~1');

    expect((new AppProfile($this->root))->missedUpdates())->toBe(['sing-box']);

    exec('git -C ' . escapeshellarg($this->root) . ' update-ref -d ORIG_HEAD');
    expect((new AppProfile($this->root))->missedUpdates())->toBe([]);
});

it('shows how the templates of the site differ from the defaults', function () {
    $before = $_ENV;
    ($this->own)("<?php\nrequire __DIR__ . '/appprofile.example.php';\n\$_ENV['Clash_Group_Config']['rules'][] = 'DOMAIN,a.example,节点';\n");
    require $this->root . '/config/appprofile.php';
    $loaded = $_ENV;
    $differences = (new AppProfile($this->root))->differences();

    expect($differences)->toHaveKeys(['Clash 分组与规则'])->toHaveCount(1)
        ->and($differences['Clash 分组与规则'])->toContain("+            \"DOMAIN,a.example,节点\"\n")
        ->and($_ENV)->toBe($loaded);
    $_ENV = $before;
});

it('takes the blocks nobody changed out of a file that builds on the defaults', function () {
    $copy = explode('declare(strict_types=1);', appProfile('1.11', 'MATCH,Mine'))[1];
    ($this->own)("<?php\n\n// Mine\nrequire __DIR__ . '/appprofile.example.php';\n{$copy}\$_ENV['Clash_Config']['port'] = 1;\n");

    expect((new AppProfile($this->root))->shrink())
        ->toBe(['followed' => ['V2RayJson', 'sing-box', 'Clash'], 'kept' => ['Clash 分组与规则']])
        ->and(($this->templates)()['SingBox_Config']['version'])->toBe('1.14')
        ->and(($this->templates)()['Clash_Config'])->toBe(['port' => 1])
        ->and(($this->templates)()['Clash_Group_Config']['rules'])->toBe(['MATCH,Mine'])
        ->and(($this->own)())->toStartWith("<?php\n\n// Mine\nrequire")
        ->and((new AppProfile($this->root))->shrink())->toBeNull();
});

it('works on a file in the data volume of a Docker site, without git', function () {
    exec('rm -rf ' . escapeshellarg($this->root . '/.git'));
    mkdir($this->root . '/data');
    mkdir($this->root . '/config/appprofile.history');
    file_put_contents($this->root . '/config/appprofile.history/1.php', appProfile('1.11', 'MATCH,A'));
    file_put_contents($this->root . '/data/appprofile.php', appProfile('1.11', 'MATCH,Mine'));
    symlink($this->root . '/data/appprofile.php', $this->root . '/config/appprofile.php');

    expect((new AppProfile($this->root))->shrink()['kept'])->toBe(['Clash 分组与规则'])
        ->and(($this->templates)()['SingBox_Config']['version'])->toBe('1.14')
        ->and(($this->templates)()['Clash_Group_Config']['rules'])->toBe(['MATCH,Mine'])
        ->and(is_link($this->root . '/config/appprofile.php'))->toBeTrue()
        ->and(scandir($this->root . '/data'))->toBe(['.', '..', 'appprofile.php', 'appprofile.php.bak'])
        ->and(scandir($this->root . '/config'))->toBe(['.', '..', 'appprofile.example.php', 'appprofile.history', 'appprofile.php']);
});

it('does not touch a file it cannot judge', function (string $source, bool $history) {
    if (! $history) {
        exec('rm -rf ' . escapeshellarg($this->root . '/.git'));
    }

    ($this->own)($source);

    try {
        $parts = (new AppProfile($this->root))->shrink();
    } catch (RuntimeException) {
        $parts = null;
    }

    expect($parts)->toBeNull()
        ->and(($this->own)())->toBe($source)
        ->and(is_file($this->root . '/config/appprofile.php.bak'))->toBeFalse();
})->with([
    'no git history' => [appProfile('1.14', 'MATCH,B'), false],
    'broken' => [appProfile('1.14', 'MATCH,B') . 'missing_function();', true],
    'syntax error' => ["<?php\nrequire __DIR__ . '/appprofile.example.php';\n\$_ENV['Clash_Config'] = [1;\n", true],
    'everything changed' => [
        str_replace('none; really', 'mine', appProfile('mine', 'MATCH,Mine', '1')), true,
    ],
    'already only changes' => ["<?php\nrequire __DIR__ . '/appprofile.example.php';\n", true],
]);

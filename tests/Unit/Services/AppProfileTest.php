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

const APP_PROFILE_TEMPLATES = ['V2RayJson_Config', 'SingBox_Config', 'Clash_Config', 'Clash_Group_Indexes', 'Clash_Group_Config'];

beforeEach(function () {
    DB::init();
    $this->env = $_ENV;
    $_ENV = array_diff_key($_ENV, array_flip(APP_PROFILE_TEMPLATES));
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
    $_ENV = $this->env;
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

it('keeps every statement of a site, whatever it ends with', function (string $statement, bool $history) {
    if ($history) {
        exec('rm -rf ' . escapeshellarg($this->root . '/.git'));
        mkdir($this->root . '/config/appprofile.history');
        file_put_contents($this->root . '/config/appprofile.history/1.php', appProfile('1.11', 'MATCH,A'));
    }

    $build = "<?php\nrequire __DIR__ . '/appprofile.example.php';\n\n\$_ENV['Clash_Config'] = ['port' => 7890];\n";
    $copy = appProfile('1.11', 'MATCH,A');

    foreach ([$build . $statement, str_replace("\n\$_ENV['Clash_Config']", "\n{$statement}\n\$_ENV['Clash_Config']", $build), $copy . $statement] as $source) {
        ($this->own)($source);
        $shrunk = (new AppProfile($this->root))->shrink();
        exec('php -r ' . escapeshellarg('$_ENV["dns_select"] = "google"; require $argv[1]; echo json_encode($_ENV["mine"]);') . ' -- '
            . escapeshellarg($this->root . '/config/appprofile.php') . ' 2>&1', $output);

        expect($shrunk['followed'] ?? null)->toContain('Clash')
            ->and(($this->own)())->toContain(...explode("\n\$_ENV['Clash_Config'] = ['port' => 7890]; ", $statement))->not->toContain("['port' => 7890]")
            ->and(array_pop($output))->toBe('"kept"')
            ->and((new AppProfile($this->root))->shrink())->toBeNull();
    }
})->with([
    'foreach' => 'foreach ([1] as $i) { $_ENV["mine"] = "kept"; }',
    'if and else' => 'if (PHP_SAPI === "none") { $_ENV["mine"] = 1; } // not here' . "\nelse {\n    \$_ENV['mine'] = 'kept';\n}",
    'if without braces' => 'if (PHP_SAPI !== "none") $_ENV["mine"] = "kept"; else $_ENV["mine"] = 1;',
    'function' => 'function mine(): string { return "kept"; } $_ENV["mine"] = mine();',
    'class' => '#[Attribute] final class Mine { public const X = "kept"; public function a(): void {} } $_ENV["mine"] = Mine::X;',
    'closure' => '$mine = static function (): string { return "kept"; }; $_ENV["mine"] = $mine();',
    'match' => '$_ENV["mine"] = match (true) { default => (static fn (): string => ["{" => "kept"]["{"])() };',
    'try' => 'try { throw new Exception("}"); } catch (Exception) { $_ENV["mine"] = "kept"; } finally { $mine = 1; }',
    'do' => 'do { $_ENV["mine"] = "kept"; } while (false);',
    'brackets in strings' => '$mine = "a"; $_ENV["mine"] = "$mine(" . "{$mine}[;" === "a(a[;" ? "kept" : "}"; /* { */ // ( [ {',
    'statements on the line of another' => '$mine = 1; // mine' . "\n\$_ENV['Clash_Config'] = ['port' => 7890]; \$_ENV['mine'] = 'kept';",
    'text' => "\$mine = <<<TEXT\n  { ( ;\n  TEXT;\n\$_ENV['mine'] = 'kept';",
])->with(['git' => false, 'history' => true]);

it('keeps a part that is another one for each request', function (string $own, string $part) {
    $defaults = "<?php\nrequire __DIR__ . '/appprofile.example.php';\n";
    $copy = appProfile('1.11', 'MATCH,A');
    $sources = str_contains($own, '$isSfaVisitor =')
        ? [str_replace("\$isSfaVisitor = str_contains(\$_SERVER['HTTP_USER_AGENT'] ?? '', 'SFA');", $own, $copy)]
        : [$defaults . "\$_ENV['V2RayJson_Config'] = ['log' => 'none; really'];\n" . $own, $copy . $own];

    foreach ($sources as $source) {
        ($this->own)($source);
        $shrunk = (new AppProfile($this->root))->shrink();

        expect($shrunk['kept'])->toContain($part)->and($shrunk['followed'])->toContain('V2RayJson')->not->toContain($part)
            ->and(($this->own)())->toContain($own);

        $_SERVER['HTTP_USER_AGENT'] = 'SFI mihomo';

        try {
            $templates = ($this->templates)();
        } finally {
            unset($_SERVER['HTTP_USER_AGENT']);
        }

        expect($part === 'Clash' ? $templates['Clash_Config']['port'] : $templates['SingBox_Config']['vpn'])->toBe($part === 'Clash' ? 7899 : true);
    }
})->with([
    'a condition' => ['$_ENV["Clash_Config"] = str_contains($_SERVER["HTTP_USER_AGENT"] ?? "", "mihomo") ? ["port" => 7899] + $_ENV["Clash_Config"] : $_ENV["Clash_Config"];', 'Clash'],
    'a function' => ["// a = b\n\$_ENV['Clash_Config'] = ['port' => (static fn (): int => isset(\$_SERVER['HTTP_USER_AGENT']) ? 7899 : 7890)()];", 'Clash'],
    'a constant' => ["\$_ENV['Clash_Config'] = ['port' => defined('X') || isset(\$_SERVER['HTTP_USER_AGENT']) ? 7899 : 7890];", 'Clash'],
    'a variable of the defaults' => ['$isSfaVisitor = preg_match("/SF[AIM]/", $_SERVER["HTTP_USER_AGENT"] ?? "") === 1;', 'sing-box'],
]);

it('keeps a part that comes from another file', function () {
    file_put_contents($this->root . '/config/mine.php', "<?php\n\$_ENV['mine'] = 1;\nreturn ['port' => 7890];\n");
    $source = "<?php\nrequire __DIR__ . '/appprofile.example.php';\n\$_ENV['Clash_Config'] = require __DIR__ . '/mine.php';\n";
    ($this->own)($source);

    expect((new AppProfile($this->root))->shrink())->toBeNull()->and(($this->own)())->toBe($source);
});

it('keeps a part that reads a setting the site changes in the file', function () {
    ($this->own)(str_replace('$_ENV[\'SingBox_Config\']', '$_ENV["dns_select"] = isset($_SERVER["HTTP_USER_AGENT"]) ? "mine" : "google";' . "\n\$_ENV['SingBox_Config']", appProfile('1.11', 'MATCH,A')));

    expect((new AppProfile($this->root))->shrink()['kept'])->toBe(['sing-box']);
});

it('lets the parts follow whose variables the site only reads', function () {
    ($this->own)(appProfile('1.11', 'MATCH,A') . "\$_ENV['Clash_Group_Config']['rules'][] = 'DOMAIN,' . \$_ENV['dns_select'] . ',Proxy';\n"
        . "function mine(): array { return []; }\n\$mine = static function (): int { if (true) { return 1; } return 2; };\n");

    expect((new AppProfile($this->root))->shrink()['kept'])->toBe([]);
});

it('keeps what comes before a closing tag', function () {
    ($this->own)("<?php\nrequire __DIR__ . '/appprofile.example.php';\n\$_ENV['Clash_Config'] = ['port' => 7890];\n\$_ENV['mine'] = ['kept'] ?>\n");

    expect((new AppProfile($this->root))->shrink()['followed'])->toBe(['Clash'])
        ->and(($this->templates)())->toMatchArray(['mine' => ['kept'], 'Clash_Config' => ['port' => 7890]]);
});

it('keeps the file where it cannot tell that the site stays the same', function (string $source) {
    ($this->own)("<?php\n" . $source);

    expect(fn () => (new AppProfile($this->root))->shrink())->toThrow(RuntimeException::class)
        ->and(($this->own)())->toBe("<?php\n" . $source)
        ->and(is_file($this->root . '/config/appprofile.php.bak'))->toBeFalse();
})->with(function () {
    $defaults = "require __DIR__ . '/appprofile.example.php';\n";
    $block = "\$_ENV['Clash_Config'] = ['port' => 7890];\n";

    return [
        'a change that the block undoes' => [$defaults . "\$_ENV['Clash_Config']['mode'] = 'Rule';\n" . $block],
        'another syntax for blocks' => [$defaults . $block . 'if (true): $_ENV["mine"] = 1; endif;'],
        'a page' => [$defaults . $block . "?>\n<p>\n"],
        'an end that only some requests get to' => [$defaults . $block . 'if (isset($_SERVER["HTTP_USER_AGENT"])) { return; }'],
        'a value of its own at the end' => [$defaults . "\$_ENV['Clash_Config'] = ['port' => 7899]; return [];"],
        'an end before the end' => [$defaults . $block . 'if (true) { return; }'],
        'an exit' => [$defaults . $block . 'exit;'],
        'another value each time' => [$defaults . $block . '$_ENV["mine"] = bin2hex(random_bytes(8));'],
        'the name of the defaults in a comment' => ["// see appprofile.example.php\n" . '$_ENV["Clash_Config"]["mode"] = "Rule";' . "\n" . "\$_ENV['Clash_Group_Indexes'] = [0];\n"],
    ];
});

<?php

declare(strict_types=1);

use App\Services\Import\ConfigFile;
use Illuminate\Filesystem\Filesystem;

beforeEach(function () {
    $this->env = $_ENV;
    $this->root = sys_get_temp_dir() . '/uim-config-' . bin2hex(random_bytes(6));
    $this->file = $this->root . '/config/.config.php';
    mkdir($this->root . '/config', 0700, true);
    $this->source = <<<'PHP'
    <?php

    $_ENV['baseUrl'] = 'https://new.example.com';
    $_ENV['webAPIUrl'] = $_ENV['baseUrl']; // Mine
    $_ENV["muKey"] = 'a;b';
    // $_ENV['subUrl'] = 'https://no.example.com';

    PHP;
    file_put_contents($this->file, $this->source);
    [$_ENV['webAPIUrl'], $_ENV['subUrl'], $_ENV['muKey']] = ['https://new.example.com', 'https://new.example.com', 'a;b'];
    $this->adopt = fn (string $token = "to'ken"): array => (new ConfigFile($this->root))
        ->adopt($token, ['webAPIUrl' => 'https://old.example.com', 'subUrl' => 'https://sub.example.com']);
});

afterEach(function () {
    putenv('SSPANEL_MU_KEY');
    $_ENV = $this->env;
    (new Filesystem())->deleteDirectory($this->root);
});

it('puts the key and the addresses of the old site where those of this one were', function () {
    $notes = ($this->adopt)();
    require $this->file;

    expect([$_ENV['muKey'], $_ENV['webAPIUrl'], $_ENV['subUrl'], $_ENV['baseUrl']])
        ->toBe(["to'ken", 'https://old.example.com', 'https://sub.example.com', 'https://new.example.com'])
        ->and(file_get_contents($this->file))->toContain("'https://old.example.com'; // Mine")
        ->and(file_get_contents($this->file . '.bak'))->toBe($this->source)
        ->and(implode($notes))->toContain('muKey')->not->toContain("to'ken")
        ->and(($this->adopt)())->toBe([]);
});

it('says what to fill in where it cannot', function () {
    putenv('SSPANEL_MU_KEY=x');

    expect(($this->adopt)()[0])->toContain('.env 里 SSPANEL_MU_KEY 那一行')
        ->and(file_get_contents($this->file))->toContain("'a;b'")
        ->and((new ConfigFile($this->root))->adopt('', []))->toHaveCount(2);

    unlink($this->file);

    expect(($this->adopt)()[1])->toContain("\$_ENV['subUrl'] = 'https://sub.example.com';");
});

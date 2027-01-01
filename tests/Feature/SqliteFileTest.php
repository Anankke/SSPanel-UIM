<?php

declare(strict_types=1);

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/uim-sqlite-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/app', 0700, true);
    mkdir($this->root . '/config');
    copy(BASE_PATH . '/xcat', $this->root . '/xcat');
    copy(BASE_PATH . '/app/predefine.php', $this->root . '/app/predefine.php');

    foreach (['config/settings.json', 'db', 'storage', 'vendor'] as $name) {
        symlink(BASE_PATH . '/' . $name, $this->root . '/' . $name);
    }

    $this->xcat = function (string $file, string ...$arguments): array {
        file_put_contents($this->root . '/config/.config.php', '<?php $_ENV = ' . var_export([
            ...$_ENV,
            'db_driver' => 'sqlite',
            'db_database' => $file,
        ], true) . ';');
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $this->root . '/xcat', ...$arguments])) . ' 2>&1', $output, $code);

        return [$code, implode(PHP_EOL, $output)];
    };
});

afterEach(function () {
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('creates the SQLite file of a new site', function () {
    mkdir($this->root . '/data');
    $file = $this->root . '/data/site.sqlite';

    expect(($this->xcat)($file, 'Migration', 'latest')[0])->toBe(1)
        ->and(is_file($file))->toBeFalse()
        ->and(($this->xcat)($file, 'Migration', 'new')[0])->toBe(0)
        ->and(fileowner($file))->toBe(fileowner($this->root . '/data'))
        ->and(($this->xcat)($file, 'Tool', 'importSetting')[0])->toBe(0)
        ->and(($this->xcat)($file, 'Migration', 'new')[0])->toBe(2);
});

it('says who has to be able to write where when it cannot', function () {
    [$code, $output] = ($this->xcat)('/nowhere/site.sqlite', 'Migration', 'new');

    expect($code)->toBe(1)
        ->and($output)->toContain('目录 /nowhere')->toContain('用户 ' . posix_getpwuid(posix_geteuid())['name']);
});

it('creates a SQLite file at a project-relative path', function () {
    mkdir($this->root . '/data');
    $cwd = getcwd();
    chdir($this->root . '/config');

    try {
        $result = ($this->xcat)('data/site.sqlite', 'Migration', 'new');
        expect($result[0])->toBe(0)
            ->and(is_file($this->root . '/data/site.sqlite'))->toBeTrue();
    } finally {
        chdir($cwd);
    }
});

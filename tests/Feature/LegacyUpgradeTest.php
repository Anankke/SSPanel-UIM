<?php

declare(strict_types=1);

use App\Services\DB;
use Tests\Fixtures\Site;

beforeEach(function () {
    $this->site = new Site();
    $this->site->install();
    DB::init();
    $this->site->db->table('config')->insert(['item' => 'db_version', 'value' => '2025073100', 'class' => '', 'is_public' => 0, 'type' => 'int', 'default' => '', 'mark' => '']);
    mkdir($this->site->path . '/.git');
    file_put_contents($this->site->path . '/update.sh', <<<'SH'
    trap '' INT TERM
    echo "$2 ${3:-}" >> steps
    note=storage/maintenance
    if [[ $2 == undo || $2 == restore ]]; then [[ -e stuck ]] || rm -f "$note"; exit 0; fi
    [[ ! -e refuse ]] && echo key > "$note"
    touch started; while [[ -e slow ]]; do sleep 0.05; done
    [[ ! -e refuse ]]
    SH);
    file_put_contents($this->site->path . '/upgrade.php', <<<'PHP'
    <?php
    require 'app/predefine.php';
    require 'vendor/autoload.php';
    require 'config/.config.php';
    App\Services\DB::init();
    App\Services\LegacyUpgrade::begin();
    touch('begun');
    for ($i = 0; $i < 100 && ! is_file('fails'); $i++) { usleep(50000); }
    exit(1);
    PHP);
    mkdir($this->site->path . '/old');
    file_put_contents($this->site->path . '/old/update.sh', escapeshellarg(PHP_BINARY) . ' upgrade.php; echo "goes on after $?" >> steps');
    $this->path = fn (string $name): string => $this->site->path . '/' . $name;
    $this->signal = function (string $when, int $signal, array $command = [PHP_BINARY, 'upgrade.php']): int {
        $process = proc_open(['setsid', ...$command], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->site->path);

        for ($i = 0; $i < 200 && ! is_file(($this->path)($when)); $i++) {
            usleep(50000);
            clearstatcache();
        }

        $signal === 0 || posix_kill(-proc_get_status($process)['pid'], $signal);
        usleep(200000);
        array_map(unlink(...), glob(($this->path)('slow')));

        while (($status = proc_get_status($process))['running']) {
            usleep(20000);
        }

        return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    };
});

afterEach(function () {
    is_file(BASE_PATH . '/storage/maintenance') && unlink(BASE_PATH . '/storage/maintenance');
    $this->site->remove();
});

it('upgrades with a PHP that cannot catch signals', function (bool $is_legacy, string $off) {
    $ini = ($this->path)('ini');
    mkdir($ini);

    foreach (array_filter(array_map(trim(...), explode(',', (string) php_ini_scanned_files()))) as $file) {
        $off === '' && str_contains($file, 'pcntl') || copy($file, $ini . '/' . basename($file));
    }

    $php = 'cd ' . escapeshellarg($this->site->path) . ' && PHP_INI_SCAN_DIR=' . escapeshellarg($ini) . ' ' . escapeshellarg(PHP_BINARY);

    $php .= $off === '' ? '' : ' -d disable_functions=' . $off;

    if (trim((string) shell_exec($php . ' -r "echo (int) function_exists(\'pcntl_signal\');"')) !== '0') {
        $this->markTestSkipped('pcntl is a part of this PHP.');
    }

    $is_legacy || $this->site->db->table('config')->where('item', 'db_version')->delete();
    $example = file_get_contents(BASE_PATH . '/config/.config.example.php');
    file_put_contents(($this->path)('config/.config.example.php'), $example);
    copy(BASE_PATH . '/config/appprofile.example.php', ($this->path)('config/appprofile.example.php'));
    $original = file_get_contents(($this->path)('config/.config.php'));
    $config = (static function (string $file): array {
        $before = $_ENV;
        require $file;
        [$config, $_ENV] = [$_ENV, $before];

        return $config;
    })(($this->path)('config/.config.php'));
    file_put_contents(($this->path)('config/.config.php'), $example . implode('', array_map(
        static fn (string $name, mixed $value): string => PHP_EOL . '$_ENV[' . var_export($name, true) . '] = ' . var_export($value, true) . ';',
        array_keys($config),
        $config
    )));
    exec($php . ' xcat Update 2>&1', $output, $code);

    expect(implode(PHP_EOL, $output))->toContain('迁移完成。')->not->toContain('SIG_')->and($code)->toBe(0)
        ->and(is_file(($this->path)('steps')))->toBe($is_legacy);

    if (! $is_legacy) {
        file_put_contents(($this->path)('config/.config.php'), $original);
        exec($php . ' xcat Migration latest 2>&1', $output, $code);
        expect($code)->toBe(0, implode(PHP_EOL, $output));
    }
})->with([false, true])->with(['without pcntl' => '', 'turned off' => 'pcntl_signal,pcntl_signal_dispatch,pcntl_async_signals']);

it('undoes an upgrade that another process has begun, also when it is stopped at once', function () {
    file_put_contents(BASE_PATH . '/storage/maintenance', "key\nyes\n\n\n\n");
    touch(($this->path)('refuse'));

    expect(($this->signal)('begun', SIGINT))->toBe(2)
        ->and(file_get_contents(($this->path)('steps')))->toBe("restore \n");
});

it('stops the update.sh of 26.3 when it could not be undone, as that would open the site', function (int $signal, bool $is_stuck) {
    touch(($this->path)($is_stuck ? 'stuck' : 'free'));
    $signal === 0 && touch(($this->path)('fails'));
    $code = ($this->signal)('begun', $signal, ['bash', 'old/update.sh']);

    expect(file_get_contents(($this->path)('steps')))->toBe("close undo\nundo \n" . ($is_stuck ? '' : "goes on after 2\n"))
        ->and($code)->toBe($is_stuck ? 128 + SIGKILL : 0);
})->with(['Ctrl-C' => SIGINT, 'a migration that fails' => 0])->with([true, false]);

it('has an upgrade from 26.3 undone when it is stopped', function (int $signal, string $when) {
    $when === 'started' && touch(($this->path)('slow'));
    expect(($this->signal)($when, $signal))->toBe(2)
        ->and(file_get_contents(($this->path)('steps')))->toBe("close restore\nrestore \n");
})->with([SIGINT, SIGTERM])->with(['begun', 'started']);

it('undoes nothing when the site could not be closed', function () {
    touch(($this->path)('slow'));
    touch(($this->path)('refuse'));

    expect(($this->signal)('started', SIGINT))->toBe(1)
        ->and(file_get_contents(($this->path)('steps')))->toBe("close restore\n");
});

it('leaves an upgrade from 26.3 as it is when the line is dropped', function () {
    expect(($this->signal)('begun', SIGHUP))->toBe(128 + SIGHUP)
        ->and(file_get_contents(($this->path)('steps')))->toBe("close restore\n");
});

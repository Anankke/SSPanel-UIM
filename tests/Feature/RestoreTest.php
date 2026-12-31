<?php

declare(strict_types=1);

use Tests\Fixtures\Site;

beforeEach(function () {
    $this->site = new Site();
    $this->site->install();
    $this->note = BASE_PATH . '/storage/maintenance';
    $this->announce = fn (string $text): bool => $this->site->db->table('announcement')->insert(['content' => $text]);
    $this->announcements = fn (): array => $this->site->db->table('announcement')->orderBy('id')->pluck('content')->all();
    ($this->announce)('before');
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    $this->backup = $match[1] ?? '';
    ($this->announce)('after');
    $this->restore = function (string $answers): array {
        exec('cd ' . escapeshellarg($this->site->path) . ' && printf ' . escapeshellarg($answers) . ' | ' . escapeshellarg(PHP_BINARY)
            . ' xcat Restore ' . escapeshellarg($this->backup) . ' 2>&1', $output, $code);

        return [$code, implode(PHP_EOL, $output)];
    };
    $this->since = time();
});

afterEach(function () {
    is_file($this->note) && unlink($this->note);
    $this->site->remove();
    array_map(unlink(...), array_filter(
        glob(BASE_PATH . '/storage/backups/sspanel-*.zip'),
        fn (string $path): bool => filemtime($path) >= $this->since - 60
    ));
});

it('closes the site itself and opens it again', function () {
    [$code, $output] = ($this->restore)("y\n");

    expect($output)->toContain('网站已经打开')->and($code)->toBe(0)
        ->and(is_file($this->note))->toBeFalse()
        ->and(($this->announcements)())->toBe(['before']);
});

it('leaves the record of upgrades to update.sh when that runs it', function () {
    $record = BASE_PATH . '/storage/backups/upgraded';
    file_put_contents($record, 'kept');

    try {
        putenv('SSPANEL_MAINTENANCE=key');
        expect(($this->restore)("y\n")[0])->toBe(0)->and(file_get_contents($record))->toBe('kept');
        putenv('SSPANEL_MAINTENANCE');
        expect(($this->restore)("y\n")[0])->toBe(0)->and(file_get_contents($record))->toBe('');
    } finally {
        putenv('SSPANEL_MAINTENANCE');
        unlink($record);
    }
});

it('changes nothing without a y', function () {
    expect(($this->restore)("\n")[0])->toBe(1)
        ->and(is_file($this->note))->toBeFalse()
        ->and(($this->announcements)())->toBe(['before', 'after']);
});

it('goes on to the version of the code when asked to', function () {
    $migrations = $this->site->path . '/db/migrations';
    $source = readlink($migrations);
    unlink($migrations);
    mkdir($migrations);
    array_map(fn (string $path): bool => copy($path, $migrations . '/' . basename($path)), glob($source . '/*.php'));
    file_put_contents($migrations . '/2099010100_lab.php', <<<'PHP'
    <?php

    return new class() extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
            App\Services\DB::schema()->create('lab', static fn (Illuminate\Database\Schema\Blueprint $table) => $table->id());
        }
    };
    PHP);

    [$code, $output] = ($this->restore)("y\n");
    expect($output)->toContain('网站还关着')->and($code)->toBe(0)
        ->and($this->site->request('GET', '/tos')->getStatusCode())->toBe(503);

    [$code, $output] = ($this->restore)("y\ny\n");
    expect($output)->toContain('网站已经打开')->and($code)->toBe(0)
        ->and($this->site->db->getSchemaBuilder()->hasTable('lab'))->toBeTrue()
        ->and($this->site->request('GET', '/tos')->getStatusCode())->toBe(200);
});

it('is finished by the same command after it was cut off', function () {
    file_put_contents($this->note, "key\nrestore\n\n{$this->backup}\n再运行一次\n");
    $backups = count(glob(BASE_PATH . '/storage/backups/*.zip'));

    expect($this->site->xcat('Cron'))->toBe([0, '再运行一次'])
        ->and(($this->restore)("y\n")[0])->toBe(0)
        ->and(count(glob(BASE_PATH . '/storage/backups/*.zip')))->toBe($backups)
        ->and(is_file($this->note))->toBeFalse();
});

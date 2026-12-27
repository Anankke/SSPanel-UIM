<?php

declare(strict_types=1);

use Tests\Fixtures\Site;

beforeEach(function () {
    $this->site = new Site();
    file_put_contents($this->site->path . '/local/extension.php', <<<'PHP'
        <?php

        use App\Services\Extension;
        use App\Services\Schedule\Job;

        return new class() extends Extension {
            public function jobs(): array
            {
                return [Job::everyRun('slow', static function (): void {
                    file_put_contents(BASE_PATH . '/runs', '.', FILE_APPEND);

                    while (is_file(BASE_PATH . '/wait')) {
                        usleep(20000);
                        clearstatcache();
                    }
                })];
            }
        };
        PHP);
    $this->site->install();
    $this->runs = fn (): int => strlen(file_get_contents($this->site->path . '/runs'));
    touch($this->site->path . '/runs');
    touch($this->site->path . '/wait');
    $this->cron = proc_open(
        [PHP_BINARY, 'xcat', 'Cron'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $this->site->path
    );

    for ($i = 0; ($this->runs)() === 0 && $i < 500; $i++) {
        usleep(20000);
    }
});

afterEach(function () {
    proc_terminate($this->cron, 9);
    proc_close($this->cron);
    $this->site->remove();
});

it('skips a cron run while the one before is still on', function () {
    $this->site->db->table('scheduled_job')->update(['started_at_s' => time() - 1000, 'succeeded_at_s' => time() - 1000]);

    expect($this->site->xcat('Cron'))->toBe([0, ''])
        ->and(($this->runs)())->toBe(1)
        ->and($this->site->request('GET', '/healthz')->getStatusCode())->toBe(200);

    unlink($this->site->path . '/wait');

    while (proc_get_status($this->cron)['running']) {
        usleep(20000);
    }

    expect($this->site->db->table('scheduled_job')->where('name', 'skipped_round')->exists())->toBeFalse();
});

it('runs again right after one was killed', function () {
    proc_terminate($this->cron, 9);
    unlink($this->site->path . '/wait');

    for ($i = 0; ($this->runs)() === 1 && $i < 50; $i++) {
        $this->site->db->table('scheduled_job')->update(['slot' => '']);
        expect($this->site->xcat('Cron')[0])->toBe(0);
    }

    expect(($this->runs)())->toBe(2);
});

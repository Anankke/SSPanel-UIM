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
                return [Job::download('client_download', static function (): void {
                    for ($i = 0; ! is_file(BASE_PATH . '/go') && $i < 1000; $i++) {
                        usleep(20000);
                        clearstatcache();
                    }

                    throw new RuntimeException('no route');
                })];
            }
        };
        PHP);
    $this->site->install();
});

afterEach(function () {
    $this->site->remove();
});

it('downloads beside the other jobs, and a failure does not break the site', function () {
    $row = fn (): object => $this->site->db->table('scheduled_job')->where('name', 'client_download')->first();

    expect($this->site->xcat('Cron')[0])->toBe(0)
        ->and($row()->started_at_s)->toBeGreaterThan(0)
        ->and($row()->error)->toBe('')
        ->and($this->site->xcat('Cron')[0])->toBe(0)
        ->and($this->site->db->table('scheduled_job')->where('name', 'skipped_round')->exists())->toBeFalse();

    touch($this->site->path . '/go');

    for ($i = 0; $row()->error === '' && $i < 500; $i++) {
        usleep(20000);
    }

    $this->site->db->table('scheduled_job')->where('name', 'client_download')
        ->update(['started_at_s' => time() - 9000, 'succeeded_at_s' => time() - 90000]);

    expect($row()->error)->toBe('no route')
        ->and($this->site->db->table('syslog')->where('channel', 'cron')->value('message'))->toContain('no route')
        ->and($this->site->request('GET', '/healthz')->getStatusCode())->toBe(200);
});

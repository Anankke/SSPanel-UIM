<?php

declare(strict_types=1);

use Tests\Fixtures\Site;

beforeEach(function () {
    $this->site = new Site();
    $this->site->install();
    $this->file = BASE_PATH . '/storage/maintenance';
    file_put_contents($this->file, "the-key\nyes\n");
});

afterEach(function () {
    unlink($this->file);
    $this->site->remove();
});

it('closes the site to everyone but update.sh', function () {
    $closed = $this->site->request('GET', '/tos');
    $status = fn (string $key): int => $this->site->request('GET', '/tos', [
        'headers' => ['Host' => 'test.example.com', 'X-Maintenance' => $key],
    ])->getStatusCode();

    expect($closed->getStatusCode())->toBe(503)
        ->and($closed->getHeaderLine('Retry-After'))->toBe('60')
        ->and((string) $closed->getBody())->toContain('正在升级')
        ->and($status('the-key'))->toBe(200)
        ->and($status(''))->toBe(503)
        ->and($status('yes'))->toBe(503);
});

it('runs no command that writes, except those that help out', function () {
    expect($this->site->xcat('Cron'))->toBe([0, '网站正在升级，没有运行。升级中途断了的话，请再运行一次 ./update.sh：能接着升就接着升，不能就退回升级之前，然后再升一次；也可以用 ./update.sh rollback 退回'])
        ->and($this->site->db->table('scheduled_job')->pluck('name')->all())->toBe(['first_round'])
        ->and($this->site->xcat('Tool', 'resetTodayBandwidth')[0])->toBe(1)
        ->and($this->site->xcat('Migration', 'latest')[0])->toBe(0);

    putenv('SSPANEL_MAINTENANCE=the-key');

    try {
        expect($this->site->xcat('Tool', 'resetTodayBandwidth')[0])->toBe(0);
    } finally {
        putenv('SSPANEL_MAINTENANCE');
    }
});

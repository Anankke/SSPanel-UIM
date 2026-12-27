<?php

declare(strict_types=1);

use App\Models\ScheduledJob;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    ScheduledJob::query()->delete();
    ScheduledJob::query()->create(['name' => 'email_queue', 'started_at_s' => time(), 'succeeded_at_s' => time()]);
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('answers 200 while the site works', function () {
    $response = $this->get('/healthz');

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('{"status":"ok"}');
});

it('answers 503 and names what is broken', function () {
    ScheduledJob::query()->update(['started_at_s' => time() - 3600]);
    $response = $this->get('/healthz');

    expect($response->getStatusCode())->toBe(503)
        ->and((string) $response->getBody())->toBe('{"status":"error","failed":["cron"]}');
});

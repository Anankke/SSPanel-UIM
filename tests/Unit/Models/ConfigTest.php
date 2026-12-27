<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('reads the table once, however many settings are asked for', function () {
    DB::connection()->flushQueryLog();

    Config::obtain('reg_mode');
    Config::getClass('im');
    Config::getItemListByClass('cron');
    Config::getPublicConfig();

    expect(DB::connection()->getQueryLog())->toHaveCount(1);
});

it('tries values without saving them', function () {
    expect(Config::using(['daily_job_hour' => '7', 'no_such_setting' => '1'], static fn (): array => Config::getClass('cron') + ['none' => Config::obtain('no_such_setting')]))
        ->toMatchArray(['daily_job_hour' => 7, 'none' => ''])
        ->and(Config::obtain('daily_job_hour'))->toBe(0);
});

it('has what was set at once', function () {
    expect(Config::obtain('daily_job_hour'))->toBe(0);

    Config::set('daily_job_hour', '7');
    Config::set('payment_gateway', ['epay']);

    expect(Config::obtain('daily_job_hour'))->toBe(7)
        ->and(Config::obtain('payment_gateway'))->toBe(['epay'])
        ->and(Config::getClass('cron')['daily_job_hour'])->toBe(7)
        ->and(Config::obtain('no_such_setting'))->toBe('');
});

it('is where the code reads settings from, not $_ENV', function () {
    $read = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(BASE_PATH . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all("/\\\$_ENV\['(\w+)'\]/", file_get_contents($file->getPathname()), $matches);
        $read = [...$read, ...$matches[1]];
    }

    expect($read)->toContain('baseUrl')
        ->and(array_values(array_intersect(array_unique($read), array_keys(Config::shipped()))))->toBe([]);
});

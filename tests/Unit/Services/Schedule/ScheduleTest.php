<?php

declare(strict_types=1);

use App\Models\ScheduledJob;
use App\Services\DB;
use App\Services\Schedule\Job;
use App\Services\Schedule\Schedule;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    $this->ran = [];
    $this->note = fn (string $name): Closure => function () use ($name): void {
        $this->ran[] = $name;
    };
    $this->run = function (string $now, Job ...$jobs): array {
        $this->ran = [];
        ob_start();
        $this->ok = Schedule::run($jobs, new DateTimeImmutable($now));
        $this->output = ob_get_clean();

        return $this->ran;
    };
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('runs a job once in each slot and makes up for a missed one', function () {
    $jobs = [Job::everyRun('every', ($this->note)('every')), Job::daily('daily', 4, 0, ($this->note)('daily'))];

    expect(($this->run)('2026-12-24 12:00', ...$jobs))->toBe(['every'])
        ->and(($this->run)('2026-12-24 12:00', ...$jobs))->toBe([])
        ->and(($this->run)('2026-12-24 12:05', ...$jobs))->toBe(['every'])
        ->and(($this->run)('2026-12-25 03:55', ...$jobs))->toBe(['every'])
        ->and(($this->run)('2026-12-25 09:20', ...$jobs))->toBe(['every', 'daily'])
        ->and(($this->run)('2026-12-25 09:25', ...$jobs))->toBe(['every'])
        ->and(($this->run)('2026-12-28 09:20', ...$jobs))->toBe(['every', 'daily']);
});

it('does not run a daily job twice in a day when its time is moved', function () {
    $daily = fn (int $hour): Job => Job::daily('daily', $hour, 0, ($this->note)('daily'));
    ($this->run)('2026-12-24 12:00', $daily(0));

    expect(($this->run)('2026-12-25 00:00', $daily(0)))->toBe(['daily'])
        ->and(($this->run)('2026-12-25 11:00', $daily(12)))->toBe([])
        ->and(($this->run)('2026-12-25 12:00', $daily(12)))->toBe([])
        ->and(($this->run)('2026-12-26 12:00', $daily(12)))->toBe(['daily']);
});

it('goes on after a job that fails and records how each went', function () {
    $fail = static fn () => throw new RuntimeException('no room');
    $jobs = [Job::everyRun('bad', $fail), Job::everyRun('good', ($this->note)('good'))];

    expect(($this->run)('2026-12-24 12:00', ...$jobs))->toBe(['good'])
        ->and($this->ok)->toBeFalse()
        ->and($this->output)->toContain('Job bad failed: RuntimeException: no room');

    $bad = ScheduledJob::query()->find('bad');
    $good = ScheduledJob::query()->find('good');

    expect($bad->error)->toBe('RuntimeException: no room')
        ->and($bad->slot)->toBe((new DateTimeImmutable('2026-12-24 12:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i\Z'))
        ->and($good->error)->toBe('')
        ->and($good->started_at_s)->toBeGreaterThan(time() - 60)
        ->and($good->succeeded_at_s)->toBeGreaterThanOrEqual($good->started_at_s);

    ScheduledJob::query()->where('name', 'bad')->update(['succeeded_at_s' => 1]);
    ($this->run)('2026-12-24 12:05', ...$jobs);

    expect(ScheduledJob::query()->find('bad')->succeeded_at_s)->toBe(1);

    ($this->run)('2026-12-24 12:10', Job::everyRun('bad', ($this->note)('bad')));

    expect($this->ok)->toBeTrue()
        ->and(ScheduledJob::query()->pluck('error', 'name')->all())->toBe(['bad' => '']);
});

it('notes that the run before was cut off, until one succeeds', function () {
    ($this->run)('2026-12-24 12:00', Job::everyRun('job', ($this->note)('job')));
    ScheduledJob::query()->update(['started_at_s' => time() - 300, 'succeeded_at_s' => time() - 600]);
    $during = null;
    ($this->run)('2026-12-24 12:05', Job::everyRun('job', static function () use (&$during): void {
        $during = ScheduledJob::query()->find('job')->error;
    }));

    expect($during)->toBe('上一趟没有跑完')
        ->and(ScheduledJob::query()->find('job')->error)->toBe('');
});

it('leaves a job alone that another cron run has taken', function () {
    $job = Job::everyRun('job', function (): void {
        $this->ran[] = 'first';
        $this->ran = [...$this->ran, ...($this->run)('2026-12-24 12:00', Job::everyRun('job', ($this->note)('second')))];
    });

    expect(($this->run)('2026-12-24 12:00', $job))->not->toContain('second');
});

<?php

declare(strict_types=1);

use App\Services\Schedule\Job;

function jobSlot(Job $job, string $now): string
{
    return $job->slotAt(new DateTimeImmutable($now, new DateTimeZone('America/Los_Angeles')));
}

it('names the slot a job is in', function (Job $job, array $slots) {
    foreach ($slots as $now => $slot) {
        expect(jobSlot($job, $now))->toBe($slot);
    }
})->with(function () {
    $run = static function (): void {
    };

    return [
        'every run' => [Job::everyRun('job', $run), ['2026-12-24 20:35:10' => '2026-12-25T04:35Z']],
        'hourly' => [Job::hourly('job', $run), ['2026-12-24 20:00' => '2026-12-25T04:00Z', '2026-12-24 20:59' => '2026-12-25T04:00Z']],
        'daily' => [Job::daily('job', 23, 55, $run), [
            '2026-12-24 23:54' => '2026-12-23',
            '2026-12-24 23:55' => '2026-12-24',
            '2026-12-25 00:05' => '2026-12-24',
        ]],
        'daily in the hour that a clock change skips' => [Job::daily('job', 2, 30, $run), [
            '2026-03-08 01:59' => '2026-03-07',
            '2026-03-08 04:00' => '2026-03-08',
        ]],
        'weekly' => [Job::weekly('job', $run), [
            '2026-12-20 23:59' => '2026-12-14',
            '2026-12-21 00:00' => '2026-12-21',
            '2026-12-24 12:00' => '2026-12-21',
        ]],
        'monthly' => [Job::monthly('job', $run), ['2026-11-30 23:59' => '2026-11-01', '2026-12-01 00:00' => '2026-12-01']],
    ];
});

it('keeps short slots in order when the clock is set back', function (Job $job) {
    $slots = array_map(static fn (string $utc): string => $job->slotAt(
        (new DateTimeImmutable($utc))->setTimezone(new DateTimeZone('America/Los_Angeles'))
    ), ['2026-11-01T08:55Z', '2026-11-01T09:00Z', '2026-11-01T10:00Z']);

    expect($slots[1])->toBeGreaterThan($slots[0])
        ->and($slots[2])->toBeGreaterThan($slots[1]);
})->with([
    'every run' => [Job::everyRun('job', static fn () => null)],
    'hourly' => [Job::hourly('job', static fn () => null)],
]);

it('gives a job the start of its slot', function () {
    $given = [];
    $note = static function (DateTimeImmutable $slot) use (&$given): void {
        $given[] = $slot->format('Y-m-d H:i:s');
    };
    $now = new DateTimeImmutable('2026-12-25 00:05:20');

    foreach ([Job::daily('job', 23, 55, $note), Job::weekly('job', $note), Job::monthly('job', $note)] as $job) {
        $job->run($now);
    }

    expect($given)->toBe(['2026-12-24 23:55:00', '2026-12-21 00:00:00', '2026-12-01 00:00:00']);
});

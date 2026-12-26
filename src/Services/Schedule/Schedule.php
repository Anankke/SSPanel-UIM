<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduledJob;
use DateTimeImmutable;
use Throwable;
use function array_map;
use function mb_substr;
use function Sentry\captureException;
use function time;
use const PHP_EOL;

/**
 * Runs what is due and keeps in scheduled_job how it went, one row for each job there is.
 */
final class Schedule
{
    /**
     * @param list<Job> $jobs in the order to run them
     *
     * @return bool whether all that ran went well
     */
    public static function run(array $jobs, DateTimeImmutable $now): bool
    {
        $ok = true;

        foreach ($jobs as $job) {
            if (self::claim($job, $job->slotAt($now))) {
                $ok = self::runOne($job, $now) && $ok;
            }
        }

        ScheduledJob::query()
            ->whereNotIn('name', array_map(static fn (Job $job): string => $job->name, $jobs))
            ->delete();

        return $ok;
    }

    /**
     * Takes the slot before the job runs: the next cron run may start while this one is still at it.
     */
    private static function claim(Job $job, string $slot): bool
    {
        // A job seen for the first time waits for its next slot, the panel may have done this one before the update.
        $last = ScheduledJob::query()->firstOrCreate(
            ['name' => $job->name],
            ['slot' => $job->every_run ? '' : $slot, 'started_at_s' => 0, 'succeeded_at_s' => time(), 'error' => '']
        );
        $cut_off = $last->error === '' && $last->succeeded_at_s < $last->started_at_s;

        return $slot > $last->slot && ScheduledJob::query()->where('name', $job->name)->where('slot', $last->slot)->update([
            'slot' => $slot,
            'started_at_s' => time(),
            'error' => $cut_off ? '上一趟没有跑完' : $last->error,
        ]) === 1;
    }

    private static function runOne(Job $job, DateTimeImmutable $now): bool
    {
        $row = ScheduledJob::query()->where('name', $job->name);

        try {
            $job->run($now);
        } catch (Throwable $e) {
            echo 'Job ' . $job->name . ' failed: ' . $e . PHP_EOL;

            if ($_ENV['sentry_dsn'] !== '') {
                captureException($e);
            }

            $row->update(['error' => mb_substr($e::class . ': ' . $e->getMessage(), 0, 1000)]);

            return false;
        }

        $row->update(['succeeded_at_s' => time(), 'error' => '']);

        return true;
    }
}

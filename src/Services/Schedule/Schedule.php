<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduledJob;
use App\Services\Mail;
use App\Services\Node\PushNotice;
use DateTimeImmutable;
use Throwable;
use function array_map;
use function escapeshellarg;
use function exec;
use function mb_substr;
use function Sentry\captureException;
use function time;
use const BASE_PATH;
use const PHP_BINARY;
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
            if (! self::claim($job, $job->slotAt($now))) {
                continue;
            }

            if ($job->download) {
                self::start($job);
            } else {
                $ok = self::runOne($job, $now) && $ok;
                PushNotice::send();
            }
        }

        ScheduledJob::query()
            ->whereNotIn('name', array_map(static fn (Job $job): string => $job->name, $jobs))
            ->delete();

        return $ok;
    }

    /**
     * In the process that start() made.
     */
    public static function download(Job $job, DateTimeImmutable $now): void
    {
        $row = ScheduledJob::query()->where('name', $job->name);

        try {
            $job->run($now);
            $row->update(['succeeded_at_s' => time(), 'error' => '']);
        } catch (Throwable $e) {
            Mail::log('cron', "任务 {$job->name} 失败：{$e->getMessage()}");
            $row->update(['error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
    }

    /**
     * Takes the slot before the job runs: the next cron run may start while this one is still at it.
     */
    private static function claim(Job $job, string $slot): bool
    {
        // A job seen for the first time waits for its next slot, the panel may have done this one before the update.
        $last = ScheduledJob::query()->firstOrCreate(
            ['name' => $job->name],
            ['slot' => $job->every_run || $job->download ? '' : $slot, 'started_at_s' => 0, 'succeeded_at_s' => time(), 'error' => '']
        );
        $cut_off = $last->error === '' && $last->succeeded_at_s < $last->started_at_s;

        return $slot > $last->slot && ScheduledJob::query()->where('name', $job->name)->where('slot', $last->slot)->update([
            'slot' => $slot,
            'started_at_s' => time(),
            'error' => $cut_off ? '上一趟没有跑完' : $last->error,
        ]) === 1;
    }

    private static function start(Job $job): void
    {
        exec('timeout 3h ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/xcat')
            . ' Cron ' . escapeshellarg($job->name) . ' > /dev/null 2>&1 &');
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

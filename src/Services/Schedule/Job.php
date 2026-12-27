<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * One task of the schedule: when it runs and what it does. Time is cut into slots, a job runs once in each. $run gets
 * the start of its slot, which is not today when the job was missed yesterday.
 *
 * Slots shorter than a day are named in UTC: when the clock is set back, local times sort before the ones already run.
 */
final readonly class Job
{
    private const UTC_FORMAT = 'Y-m-d\TH:i\Z';

    /**
     * @param Closure(DateTimeImmutable): DateTimeImmutable $slot
     * @param Closure(DateTimeImmutable): void $run
     */
    private function __construct(
        public string $name,
        public bool $every_run,
        private string $format,
        private Closure $slot,
        private Closure $run,
        public bool $download = false,
    ) {
    }

    /**
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function everyRun(string $name, Closure $run): self
    {
        return new self($name, true, self::UTC_FORMAT, static fn (DateTimeImmutable $now): DateTimeImmutable => $now, $run);
    }

    /**
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function hourly(string $name, Closure $run): self
    {
        return new self(
            $name,
            false,
            self::UTC_FORMAT,
            static fn (DateTimeImmutable $now): DateTimeImmutable => $now->setTimestamp(
                $now->getTimestamp() - $now->getTimestamp() % 3600
            ),
            $run
        );
    }

    /**
     * Every six hours, and at once when it is new. It gets a process of its own, so that no other job waits for it, and
     * the site is not broken while it fails.
     *
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function download(string $name, Closure $run): self
    {
        return new self(
            $name,
            false,
            self::UTC_FORMAT,
            static fn (DateTimeImmutable $now): DateTimeImmutable => $now->setTimestamp(
                $now->getTimestamp() - $now->getTimestamp() % 21600
            ),
            $run,
            true
        );
    }

    /**
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function daily(string $name, int $hour, int $minute, Closure $run): self
    {
        return new self(
            $name,
            false,
            'Y-m-d',
            static function (DateTimeImmutable $now) use ($hour, $minute): DateTimeImmutable {
                $today = $now->setTime($hour, $minute);

                return $today <= $now ? $today : $now->modify('-1 day')->setTime($hour, $minute);
            },
            $run
        );
    }

    /**
     * On Monday at 0:00.
     *
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function weekly(string $name, Closure $run): self
    {
        return new self(
            $name,
            false,
            'Y-m-d',
            static fn (DateTimeImmutable $now): DateTimeImmutable => $now->modify('monday this week')->setTime(0, 0),
            $run
        );
    }

    /**
     * On the first at 0:00.
     *
     * @param Closure(DateTimeImmutable): void $run
     */
    public static function monthly(string $name, Closure $run): self
    {
        return new self(
            $name,
            false,
            'Y-m-d',
            static fn (DateTimeImmutable $now): DateTimeImmutable => $now->modify('first day of this month')->setTime(0, 0),
            $run
        );
    }

    /**
     * The name of the slot $now is in, later slots sort higher.
     */
    public function slotAt(DateTimeImmutable $now): string
    {
        $slot = ($this->slot)($now);

        return $this->format === self::UTC_FORMAT
            ? $slot->setTimezone(new DateTimeZone('UTC'))->format($this->format)
            : $slot->format($this->format);
    }

    public function run(DateTimeImmutable $now): void
    {
        ($this->run)(($this->slot)($now));
    }
}

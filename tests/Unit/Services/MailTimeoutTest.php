<?php

declare(strict_types=1);

use App\Services\Cron;
use App\Services\Mail\Base;
use App\Services\Mail\MailException;
use Tests\Fixtures\MailLab;

const MAIL_TIMEOUT_CONNECT = 2;
const MAIL_TIMEOUT_TOTAL = 8;
// More than a slow machine needs, less than a job takes without its limit.
const MAIL_TIMEOUT_SLACK = 6;
const MAIL_TIMEOUT_ROUND_LOST = 6;

function mailTimeoutOutcome(string $situation, string $driver): ?array
{
    static $outcomes = null;

    if ($outcomes === null) {
        $lab = new MailLab();
        $stuck = $lab->serve(['type' => 'stuck']);
        $queue = array_fill_keys(array_map(static fn (int $i): string => "user{$i}@example.com", range(1, 10)), 0);
        $ports = [];
        $jobs = [];

        foreach (array_keys(MailLab::DRIVERS) as $name) {
            $jobs["no connection {$name}"] = MailLab::job($name, $stuck);
            $jobs["queue without a connection {$name}"] = MailLab::job($name, $stuck, ['queue' => $queue]);
            $silent = $name === 'smtp' ? ['type' => 'smtp', 'replies' => ['EHLO' => null]] : ['type' => 'http'];
            $ports["no answer {$name}"] = $lab->serve($silent);
            $ports["queue without an answer {$name}"] = $lab->serve($silent);
        }

        $steps = [
            'no greeting' => ['replies' => ['GREETING' => null]],
            'no answer to the mail' => ['replies' => ['DATA END' => null]],
            'slow with every answer' => ['delay' => 1.0],
            'stops reading the mail' => ['stall' => 'DATA'],
            'no TLS handshake' => ['replies' => ['EHLO' => "250-lab\r\n250 STARTTLS", 'STAR' => '220 go'], 'stall' => 'STAR'],
        ];

        foreach ($steps as $step => $script) {
            $ports["{$step} smtp"] = $lab->serve(['type' => 'smtp'] + $script);
        }

        foreach ($ports as $key => $port) {
            $job = str_starts_with($key, 'queue') ? ['queue' => $queue] : [];
            $jobs[$key] = MailLab::job(substr($key, strrpos($key, ' ') + 1), $port, $job);
        }

        // More than the socket buffers hold, else nothing is ever blocked.
        $jobs['stops reading the mail smtp'] += ['template' => 'warn.tpl', 'text' => 15000000];

        foreach ($jobs as $key => &$job) {
            // AlibabaCloud adds the two up, and only a long first one shows when the sum is over the limit.
            [$connect, $total] = isset($job['queue']) ? [1, 2] : [MAIL_TIMEOUT_TOTAL - 1, MAIL_TIMEOUT_TOTAL];

            if (str_contains($key, ' connection ')) {
                [$connect, $total] = [isset($job['queue']) ? 1 : MAIL_TIMEOUT_CONNECT, 60];
            }

            $job['limits'] = [
                Base::class => ['connect_timeout' => $connect, 'timeout' => $total],
                Cron::class => ['email_seconds_lost' => MAIL_TIMEOUT_ROUND_LOST],
            ];
        }

        try {
            $outcomes = $lab->run($jobs, 120);

            foreach ($ports as $key => $port) {
                if ($outcomes[$key] !== null) {
                    $outcomes[$key]['connections'] = count(array_keys($lab->events($port), 'connection', true));
                }
            }
        } finally {
            $lab->close();
        }
    }

    return $outcomes["{$situation} {$driver}"];
}

it('waits five seconds for a connection, twenty for a mail and loses thirty in a round', function () {
    $limit = static fn (string $class, string $name): int => (new ReflectionProperty($class, $name))->getValue();

    expect($limit(Base::class, 'connect_timeout'))->toBe(5)
        ->and($limit(Base::class, 'timeout'))->toBe(20)
        ->and($limit(Cron::class, 'email_seconds_lost'))->toBe(30);
});

it('gives up on a provider it cannot connect to', function (string $driver) {
    $outcome = mailTimeoutOutcome('no connection', $driver);
    $attempts = $driver === 'ses' ? 3 : 1;

    expect($outcome)->not->toBeNull()
        ->and($outcome['thrown'])->toBe(MailException::class)
        ->and($outcome['seconds'])->toBeGreaterThan($attempts * MAIL_TIMEOUT_CONNECT - 0.4)
        ->and($outcome['seconds'])->toBeLessThan($attempts * MAIL_TIMEOUT_CONNECT + MAIL_TIMEOUT_SLACK);
})->with(array_keys(MailLab::DRIVERS));

it('gives up on a provider that does not answer', function (string $driver) {
    $outcome = mailTimeoutOutcome('no answer', $driver);

    expect($outcome)->not->toBeNull()
        ->and($outcome['thrown'])->toBe(MailException::class)
        ->and($outcome['seconds'])->toBeGreaterThan(MAIL_TIMEOUT_TOTAL - 0.4)
        ->and($outcome['seconds'])->toBeLessThan(MAIL_TIMEOUT_TOTAL + MAIL_TIMEOUT_SLACK)
        ->and($outcome['connections'])->toBe($driver === 'ses' ? 3 : 1);
})->with(array_keys(MailLab::DRIVERS));

it('gives up on an SMTP server that stalls', function (string $step) {
    $outcome = mailTimeoutOutcome($step, 'smtp');
    // Making 15 MB of mail is not under the limit, and without the limit this one never ends.
    $slack = $step === 'stops reading the mail' ? 50 : MAIL_TIMEOUT_SLACK;

    expect($outcome)->not->toBeNull()
        ->and($outcome['thrown'])->toBe(MailException::class)
        ->and($outcome['seconds'])->toBeLessThan(MAIL_TIMEOUT_TOTAL + $slack);
})->with([
    'no greeting', 'no answer to the mail', 'slow with every answer', 'stops reading the mail', 'no TLS handshake',
]);

it('ends the round early and keeps the queue', function (string $driver, string $situation) {
    $outcome = mailTimeoutOutcome($situation, $driver);

    expect($outcome)->not->toBeNull()
        ->and($outcome['thrown'])->toBeNull()
        ->and($outcome['tried'])->toBeGreaterThan(1)->toBeLessThan($situation === 'queue without an answer' ? 5 : 8)
        ->and($outcome['queue'])->toHaveCount(10)
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['in_transaction'])->toBeFalse();
})->with(array_keys(MailLab::DRIVERS))->with(['queue without a connection', 'queue without an answer']);

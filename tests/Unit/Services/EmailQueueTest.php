<?php

declare(strict_types=1);

use App\Services\DB;
use Tests\Fixtures\MailLab;

const EMAIL_QUEUE_LAB = 'sspanel_test_mail_lab';
const EMAIL_QUEUE_DAY = 86400;

/**
 * Fresh mails to these addresses, as the "queue" of a job.
 */
function emailQueueTo(string ...$addresses): array
{
    return array_fill_keys(array_map(static fn (string $name): string => $name . '@example.com', $addresses), 0);
}

function emailQueueNumbered(string $name, int $count): array
{
    return emailQueueTo(...array_map(static fn (int $i): string => $name . $i, range(1, $count)));
}

/**
 * Runs both situations for every driver once, side by side.
 */
function emailQueueOutcome(string $situation, string $driver): array
{
    static $outcomes = null;

    if ($outcomes === null) {
        $lab = new MailLab();
        $jobs = [];

        foreach (array_keys(MailLab::DRIVERS) as $name) {
            $ok = ['status' => 200];
            $port = $lab->serve($name === 'smtp' ? ['type' => 'smtp'] : MailLab::ACCEPTED[$name] + $ok + [
                'type' => 'http',
                'bad' => MailLab::REFUSED[$name] + $ok,
            ]);
            $jobs["refused {$name}"] = MailLab::job($name, $port, [
                'queue' => emailQueueTo('bad1', 'bad2', 'bad3', 'one', 'bad4', 'two'),
            ]);
            $jobs["no connection {$name}"] = MailLab::job($name, MailLab::closedPort(), [
                'queue' => emailQueueNumbered('user', 30),
            ]);
        }

        try {
            $outcomes = $lab->run($jobs);
        } finally {
            $lab->close();
        }
    }

    return $outcomes["{$situation} {$driver}"];
}

beforeEach(function () {
    $this->lab = new MailLab();
});

afterEach(function () {
    $this->lab->close();
});

it('keeps refused mails and sends the ones behind them', function (string $driver) {
    $outcome = emailQueueOutcome('refused', $driver);

    expect($outcome['thrown'])->toBeNull()
        ->and($outcome['tried'])->toBe(6)
        ->and($outcome['queue'])->toBe(array_keys(emailQueueTo('bad1', 'bad2', 'bad3', 'bad4')))
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['log'][0]['channel'])->toBe('cron')
        ->and($outcome['log'][0]['message'])->toContain('4 封')->toContain('bad4@example.com: ')
        ->and($outcome['in_transaction'])->toBeFalse();
})->with(array_keys(MailLab::DRIVERS));

it('ends the round early without a connection and starts the next one with other mails', function (string $driver) {
    $outcome = emailQueueOutcome('no connection', $driver);
    $all = array_keys(emailQueueNumbered('user', 30));

    expect($outcome['thrown'])->toBeNull()
        ->and($outcome['tried'])->toBe(20)
        ->and($outcome['queue'])->toBe([...array_slice($all, 20), ...array_slice($all, 0, 20)])
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['in_transaction'])->toBeFalse();
})->with(array_keys(MailLab::DRIVERS));

it('keeps the mails when the driver raises an Error', function () {
    $job = MailLab::job('resend', MailLab::closedPort(), [
        'missing' => ['resend_api_key'],
        'queue' => emailQueueTo('one', 'two'),
    ]);
    $outcome = $this->lab->run([$job])[0];

    expect($outcome['thrown'])->toBeNull()
        ->and($outcome['queue'])->toBe(array_keys(emailQueueTo('one', 'two')))
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['in_transaction'])->toBeFalse();
});

it('gets to the mails behind any number of refused ones', function () {
    $port = $this->lab->serve(['type' => 'smtp']);
    $queue = emailQueueNumbered('bad', 45) + emailQueueTo('one', 'two');
    $outcome = $this->lab->run([MailLab::job('smtp', $port, ['queue' => $queue, 'rounds' => 3])])[0];

    expect($this->lab->events($port))->toContain('delivered one@example.com', 'delivered two@example.com')
        ->and($outcome['queue'])->toEqualCanonicalizing(array_keys(emailQueueNumbered('bad', 45)));
});

it('tries a mail again after five minutes and then ever later, nine times until it is dropped', function () {
    // The server takes the mail and closes the connection without a word, so every try is one more mail to the user.
    $port = $this->lab->serve(['type' => 'smtp', 'hangup' => 'DATA END']);
    $outcome = $this->lab->run([
        MailLab::job('smtp', $port, ['queue' => emailQueueTo('user'), 'rounds' => 300, 'gap' => 300]),
    ])[0];

    expect($outcome['thrown'])->toBeNull()
        ->and($outcome['tried_in'])->toBe([0, 1, 3, 7, 15, 31, 63, 127, 255])
        ->and(preg_grep('/^delivered/', $this->lab->events($port)))->toHaveCount(9)
        ->and($outcome['queue'])->toBe([])
        ->and(end($outcome['log'])['message'])->toContain('丢弃了 1 封')->toContain('user@example.com');
});

it('tries a mail again in the next round', function (array $late, int $gap) {
    $job = MailLab::job('smtp', MailLab::closedPort(), [
        'queue' => emailQueueTo('user'),
        'rounds' => 2,
        'late' => $late,
        'gap' => $gap,
    ]);

    expect($this->lab->run([$job])[0]['tried_in'])->toBe([0, 1]);
})->with([
    'on time' => [[0, 0], 300],
    'a few seconds early' => [[0, 0], 295],
    'the queue came late in the round before' => [[200, 0], 100],
]);

it('leaves a mail alone until it is due and sends the ones behind it', function () {
    $port = $this->lab->serve(['type' => 'smtp']);
    $first = ['database' => EMAIL_QUEUE_LAB, 'queue' => emailQueueTo('bad1')];
    $second = ['database' => EMAIL_QUEUE_LAB, 'queue' => emailQueueTo('one')];
    DB::init();
    DB::statement('DROP DATABASE IF EXISTS ' . EMAIL_QUEUE_LAB);

    try {
        $this->lab->run([MailLab::job('smtp', $port, $first)]);
        $before = DB::select('SELECT * FROM ' . EMAIL_QUEUE_LAB . '.email_queue');
        $outcome = $this->lab->run([MailLab::job('smtp', $port, $second)])[0];
        $after = DB::select('SELECT * FROM ' . EMAIL_QUEUE_LAB . '.email_queue');
    } finally {
        DB::statement('DROP DATABASE IF EXISTS ' . EMAIL_QUEUE_LAB);
    }

    expect($outcome['output'])->toContain('发送邮件至 one@example.com')->not->toContain('bad1@example.com')
        ->and($this->lab->events($port))->toContain('delivered one@example.com')
        ->and($before)->toHaveCount(1)
        ->and($after)->toEqual($before);
});

it('gives the template of a mail that is tried again what it was queued with', function () {
    $port = $this->lab->serve(['type' => 'smtp', 'hangup' => 'DATA END']);
    $this->lab->run([MailLab::job('smtp', $port, [
        'queue' => emailQueueTo('user'),
        'template' => 'string:lab:{$user->name}:{if isset($_retry)}extra{else}nothing else{/if}',
        'array' => ['user' => ['name' => '用户']],
        'rounds' => 2,
        'gap' => 300,
    ])]);

    expect(array_values(preg_grep('/^lab:/', $this->lab->events($port))))
        ->toBe(['lab:用户:nothing else', 'lab:用户:nothing else']);
});

it('writes one line to the system log for mails that fail again and again', function () {
    $port = $this->lab->serve(['type' => 'smtp']);
    $job = MailLab::job('smtp', $port, ['queue' => emailQueueTo('bad1', 'bad2'), 'rounds' => 4, 'gap' => 300]);
    $outcome = $this->lab->run([$job])[0];

    expect($outcome['tried'])->toBe(6)
        ->and($outcome['queue'])->toHaveCount(2)
        ->and($outcome['log'])->toHaveCount(1);
});

it('drops and logs mails that were not sent within a day, the provider down or not', function () {
    $queue = emailQueueNumbered('user', 25) + [
        'late@example.com' => EMAIL_QUEUE_DAY - 600,
        'expired@example.com' => EMAIL_QUEUE_DAY + 600,
    ];
    $job = MailLab::job('smtp', MailLab::closedPort(), ['queue' => $queue, 'rounds' => 2]);
    $outcome = $this->lab->run([$job])[0];
    $late = array_search('late@example.com', $outcome['queue'], true);

    expect($outcome['queue'])->toHaveCount(26)->not->toContain('expired@example.com')
        ->and($outcome['output'])->toContain('发送邮件至 late@example.com')->not->toContain('expired@example.com')
        ->and($outcome['ages'][$late])->toBeGreaterThanOrEqual(EMAIL_QUEUE_DAY - 600)
        ->and($outcome['log'])->toHaveCount(2)
        ->and($outcome['log'][0]['message'])->toContain('expired@example.com')->not->toContain('late@example.com');
});

it('leaves the queue alone in the daily cleanup, which would drop mails without a word', function () {
    $job = MailLab::job('smtp', MailLab::closedPort(), [
        'queue' => ['expired@example.com' => EMAIL_QUEUE_DAY + 600],
        'clean' => true,
    ]);

    expect($this->lab->run([$job])[0]['queue'])->toBe(['expired@example.com']);
});

it('drops and logs malformed addresses', function () {
    $port = $this->lab->serve(['type' => 'smtp']);
    $queue = ['no-at-sign' => 0, 'one@example.com' => 0];
    $outcome = $this->lab->run([MailLab::job('smtp', $port, ['queue' => $queue])])[0];

    expect($this->lab->events($port))->toContain('delivered one@example.com')
        ->and($outcome['queue'])->toBe([])
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['log'][0]['message'])->toContain('no-at-sign');
});

describe('several processes on one queue', function () {
    beforeEach(function () {
        DB::init();
        DB::statement('DROP DATABASE IF EXISTS ' . EMAIL_QUEUE_LAB);
    });

    afterEach(function () {
        DB::statement('DROP DATABASE IF EXISTS ' . EMAIL_QUEUE_LAB);
    });

    it('does not lose the mail when the process dies between sending and committing', function () {
        // The server has taken the mail and does not answer the QUIT after it, so the process is still in Mail::send().
        $first = $this->lab->serve(['type' => 'smtp', 'replies' => ['QUIT' => null]]);
        $job = MailLab::job('smtp', $first, ['database' => EMAIL_QUEUE_LAB, 'queue' => emailQueueTo('one', 'two')]);
        $this->lab->killAt($job, $first, 'delivered one@example.com');
        $deadline = microtime(true) + 20;

        do {
            usleep(50000);
            DB::beginTransaction();
            $unlocked = DB::select('SELECT id FROM ' . EMAIL_QUEUE_LAB . '.email_queue FOR UPDATE SKIP LOCKED');
            DB::rollBack();
        } while (count($unlocked) < 2 && microtime(true) < $deadline);

        $second = $this->lab->serve(['type' => 'smtp']);
        $job = MailLab::job('smtp', $second, ['database' => EMAIL_QUEUE_LAB, 'queue' => []]);
        $outcome = $this->lab->run([$job])[0];
        $delivered = array_values(preg_grep('/^delivered/', $this->lab->events($second)));

        expect(preg_grep('/^delivered/', $this->lab->events($first)))->toHaveCount(1)
            ->and($delivered)->toBe(['delivered one@example.com', 'delivered two@example.com'])
            ->and($outcome['queue'])->toBe([]);
    });

    it('sends every mail once when two rounds overlap', function () {
        $queue = emailQueueNumbered('user', 12);
        $seed = ['database' => EMAIL_QUEUE_LAB, 'queue' => $queue, 'rounds' => 0];
        $this->lab->run([MailLab::job('smtp', MailLab::closedPort(), $seed)]);
        $ports = [];
        $jobs = [];

        foreach ([0, 1] as $i) {
            $ports[$i] = $this->lab->serve(['type' => 'smtp', 'delay' => 0.05]);
            $jobs[$i] = MailLab::job('smtp', $ports[$i], ['database' => EMAIL_QUEUE_LAB, 'queue' => []]);
        }

        $this->lab->run($jobs);
        $delivered = array_map(
            fn (int $port): array => array_values(preg_grep('/^delivered/', $this->lab->events($port))),
            $ports
        );

        expect(DB::select('SELECT id FROM ' . EMAIL_QUEUE_LAB . '.email_queue'))->toBe([])
            ->and($delivered[0])->not->toBeEmpty()
            ->and($delivered[1])->not->toBeEmpty()
            ->and(array_merge(...$delivered))->toEqualCanonicalizing(
                array_map(static fn (string $to): string => 'delivered ' . $to, array_keys($queue))
            );
    });
});

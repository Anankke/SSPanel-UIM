<?php

declare(strict_types=1);

use App\Models\EmailQueue;
use App\Services\DB;
use Tests\Fixtures\LabDatabase;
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

function emailQueueLabRows(): array
{
    $connection = LabDatabase::connect(EMAIL_QUEUE_LAB);
    $rows = $connection->table('email_queue')->orderBy('id')->get()->all();
    $connection->disconnect();

    return $rows;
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
    LabDatabase::drop(EMAIL_QUEUE_LAB);
    LabDatabase::create(EMAIL_QUEUE_LAB);

    try {
        $this->lab->run([MailLab::job('smtp', $port, $first)]);
        $before = emailQueueLabRows();
        $outcome = $this->lab->run([MailLab::job('smtp', $port, $second)])[0];
        $after = emailQueueLabRows();
    } finally {
        LabDatabase::drop(EMAIL_QUEUE_LAB);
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

it('sends what the server refused at first once it takes mail again', function () {
    $job = ['database' => EMAIL_QUEUE_LAB, 'gap' => 300];
    LabDatabase::drop(EMAIL_QUEUE_LAB);
    LabDatabase::create(EMAIL_QUEUE_LAB);

    try {
        $refuses = $this->lab->serve(['type' => 'smtp', 'replies' => ['RCPT' => '451 try again later']]);
        $first = $this->lab->run([MailLab::job('smtp', $refuses, $job + ['queue' => emailQueueNumbered('user', 5), 'rounds' => 6])])[0];
        $takes = $this->lab->serve(['type' => 'smtp']);
        $second = $this->lab->run([MailLab::job('smtp', $takes, $job + ['queue' => [], 'rounds' => 6])])[0];
    } finally {
        LabDatabase::drop(EMAIL_QUEUE_LAB);
    }

    expect($first['queue'])->toHaveCount(5)
        ->and($first['tried_in'])->toBe([0, 1, 3])
        ->and(preg_grep('/^delivered/', $this->lab->events($takes)))->toHaveCount(5)
        ->and($second['tried_in'])->toBe([1])
        ->and($second['queue'])->toBe([])
        ->and($second['dropped'])->toBe([]);
});

it('tries the mails again at once after the settings were saved', function () {
    $job = ['database' => EMAIL_QUEUE_LAB, 'queue' => [], 'gap' => 300];
    LabDatabase::drop(EMAIL_QUEUE_LAB);
    LabDatabase::create(EMAIL_QUEUE_LAB);

    try {
        $this->lab->run([MailLab::job('smtp', MailLab::closedPort(), ['queue' => emailQueueTo('one', 'bad1'), 'rounds' => 5] + $job)]);
        $port = $this->lab->serve(['type' => 'smtp']);
        $waits = $this->lab->run([MailLab::job('smtp', $port, ['gap' => 0] + $job)])[0];
        $saved = $this->lab->run([MailLab::job('smtp', $port, ['rounds' => 4, 'config' => ['mail_settings_changed_at' => time()]] + $job)])[0];
    } finally {
        LabDatabase::drop(EMAIL_QUEUE_LAB);
    }

    expect($waits['tried'])->toBe(0)
        ->and($saved['tried_in'])->toBe([0, 1, 3])
        ->and($saved['tried'])->toBe(4)
        ->and($this->lab->events($port))->toContain('delivered one@example.com')
        ->and($saved['queue'])->toBe(['bad1@example.com']);
});

it('keeps how many mails were dropped and why, but none of their addresses', function () {
    $port = $this->lab->serve(['type' => 'smtp', 'replies' => ['RCPT' => '550 <bad1@example.com> has no mailbox here']]);
    $queue = emailQueueTo('bad1') + ['bad1@example.net' => 0, 'late@example.org' => EMAIL_QUEUE_DAY + 600, 'later@example.org' => EMAIL_QUEUE_DAY + 600];
    $outcome = $this->lab->run([MailLab::job('smtp', $port, ['queue' => $queue, 'rounds' => 290, 'gap' => 300])])[0];
    $dropped = $outcome['dropped'];

    expect($outcome['queue'])->toBe([])
        ->and(array_column($dropped, 'count', 'domain'))->toEqual(['example.org' => 2, 'example.com' => 1, 'example.net' => 1])
        ->and($dropped[0]['reason'])->toContain('一直没有轮到它')
        ->and($dropped[1]['reason'])->toContain('has no mailbox here')->toContain('***')
        ->and(json_encode($dropped))->not->toContain('bad1');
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

it('lets one process have a mail', function () {
    DB::init();
    $mail = new EmailQueue();
    $mail->add('one@example.com', 'Lab', 'test.tpl', ['text' => '字']);

    try {
        expect(race(array_fill(0, RACERS, ['hold', 0, $mail->id, $mail->array])))->toBe(1)
            ->and($mail->refresh()->due())->toBeGreaterThan(time());
    } finally {
        $mail->delete();
    }
});

describe('several processes on one queue', function () {
    beforeEach(function () {
        LabDatabase::drop(EMAIL_QUEUE_LAB);
        LabDatabase::create(EMAIL_QUEUE_LAB);
    });

    afterEach(function () {
        LabDatabase::drop(EMAIL_QUEUE_LAB);
    });

    it('does not lose the mail when the process dies between sending and deleting', function () {
        // The server has taken the mail and does not answer the QUIT after it, so the process is still in Mail::send().
        $first = $this->lab->serve(['type' => 'smtp', 'replies' => ['QUIT' => null]]);
        $job = MailLab::job('smtp', $first, ['database' => EMAIL_QUEUE_LAB, 'queue' => emailQueueTo('one', 'two')]);
        $this->lab->killAt($job, $first, 'delivered one@example.com');

        $second = $this->lab->serve(['type' => 'smtp']);
        $job = MailLab::job('smtp', $second, [
            'database' => EMAIL_QUEUE_LAB,
            'queue' => [],
            'rounds' => 2,
            'gap' => 300,
        ]);
        $outcome = $this->lab->run([$job])[0];
        $delivered = array_values(preg_grep('/^delivered/', $this->lab->events($second)));

        expect(preg_grep('/^delivered/', $this->lab->events($first)))->toHaveCount(1)
            ->and($delivered)->toBe(['delivered two@example.com', 'delivered one@example.com'])
            ->and($outcome['tried_in'])->toBe([0, 1])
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

        expect(emailQueueLabRows())->toBe([])
            ->and($delivered[0])->not->toBeEmpty()
            ->and($delivered[1])->not->toBeEmpty()
            ->and(array_merge(...$delivered))->toEqualCanonicalizing(
                array_map(static fn (string $to): string => 'delivered ' . $to, array_keys($queue))
            );
    })->skip(fn (): bool => DB::getConfig()['driver'] === 'sqlsrv', 'needs two processes with settings of their own');
});

<?php

declare(strict_types=1);

use App\Services\Mail\MailException;
use Tests\Fixtures\MailLab;

/**
 * Runs every driver in every situation once, side by side, and keeps the outcomes for the tests below.
 */
function mailTestOutcome(string $situation, string $driver): array
{
    static $outcomes = null;

    if ($outcomes === null) {
        $lab = new MailLab();
        $serverError = $lab->serve(['type' => 'http', 'status' => 500, 'body' => '{"name":"broken","message":"broken"}']);
        $echo = $lab->serve(['type' => 'http', 'status' => 400, 'echo' => true, 'content_type' => 'text/plain']);
        $jobs = [];

        foreach (array_keys(MailLab::DRIVERS) as $name) {
            $http = ['type' => 'http', 'status' => 200];
            $smtp = ['type' => 'smtp'];
            $ports = $name === 'smtp' ? [
                'accepted' => $lab->serve($smtp),
                'refused' => $lab->serve($smtp + ['replies' => ['RCPT' => '550 no such user']]),
                'server error' => $lab->serve($smtp + ['replies' => ['GREETING' => '554 broken']]),
                'echo' => $lab->serve($smtp + ['echo' => true]),
            ] : [
                'accepted' => $lab->serve(MailLab::ACCEPTED[$name] + $http),
                'refused' => $lab->serve(MailLab::REFUSED[$name] + $http),
                'server error' => $serverError,
                'echo' => $echo,
            ];

            foreach ($ports + ['no connection' => MailLab::closedPort()] as $key => $port) {
                $jobs["{$key} {$name}"] = MailLab::job($name, $port);
            }
        }

        try {
            $outcomes = $lab->run($jobs);
        } finally {
            $lab->close();
        }
    }

    return $outcomes["{$situation} {$driver}"];
}

function mailTestLab(callable $test): void
{
    $lab = new MailLab();

    try {
        $test($lab);
    } finally {
        $lab->close();
    }
}

dataset('mail drivers', array_keys(MailLab::DRIVERS));

it('sends without an error when the provider accepts the mail', function (string $driver) {
    $outcome = mailTestOutcome('accepted', $driver);

    expect($outcome['message'])->toBeNull()
        ->and($outcome['thrown'])->toBeNull()
        ->and($outcome['log'])->toBe([]);
})->with('mail drivers');

it('throws a MailException and logs the reason when a mail is not sent', function (string $driver, string $situation) {
    $outcome = mailTestOutcome($situation, $driver);

    expect($outcome['thrown'])->toBe(MailException::class)
        ->and($outcome['previous'])->not->toBeNull()
        ->and($outcome['message'])->not->toBeEmpty()
        ->and($outcome['log'])->toHaveCount(1)
        ->and($outcome['log'][0]['message'])->toContain($outcome['message']);
})->with('mail drivers')->with(['refused', 'server error', 'no connection']);

it('keeps credentials and the mail itself out of the error and the log', function (string $driver) {
    $outcome = mailTestOutcome('echo', $driver);
    $text = $outcome['message'] . $outcome['output'] . json_encode($outcome['log']);
    $decoded = preg_replace_callback(
        '~[A-Za-z0-9+/]{4,}={0,2}~',
        static fn (array $match): string => $match[0] . base64_decode($match[0]),
        $text
    );

    expect($outcome['thrown'])->toBe(MailException::class);

    foreach (MailLab::DRIVERS[$driver] as $item => $value) {
        if (preg_match('/key|secret|password/', $item) === 1) {
            expect($decoded)->not->toContain($value);
        }
    }

    expect(mailTestOutcome('no connection', $driver)['message'])->not->toContain('html%3E');
})->with('mail drivers');

it('sends Resend a mail the way its API documents', function () {
    mailTestLab(function (MailLab $lab) {
        $port = $lab->serve(MailLab::ACCEPTED['resend'] + ['type' => 'http', 'status' => 200]);
        $outcome = $lab->run([MailLab::job('resend', $port)])[0];
        $content = array_values(preg_grep('/^content /', $lab->events($port)));

        expect($outcome['thrown'])->toBeNull()
            ->and($content)->toHaveCount(1);

        [$head, $body] = explode("\r\n\r\n", base64_decode(substr($content[0], strlen('content '))), 2);
        $mail = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        expect($head)->toStartWith('POST /emails HTTP/')
            ->toMatch('/^Host: api\.resend\.com\r?$/mi')
            ->toMatch('/^Authorization: Bearer lab-resend-key\r?$/mi')
            ->toMatch('/^Content-Type: application\/json\r?$/mi')
            ->toMatch('/^User-Agent: \S+/mi')
            ->and(array_keys($mail))->toEqualCanonicalizing(['from', 'to', 'subject', 'html'])
            ->and($mail['from'])->toBe('panel@example.com')
            ->and($mail['to'])->toBe(['user@example.com'])
            ->and($mail['subject'])->toBe('Lab')
            ->and($mail['html'])->toContain('邮件发送测试');
    });
});

it('sends through the default stream of Postmark when the site has none', function (string $stream, string $sent) {
    mailTestLab(function (MailLab $lab) use ($stream, $sent) {
        $port = $lab->serve(MailLab::ACCEPTED['postmark'] + ['type' => 'http', 'status' => 200]);
        $outcome = $lab->run([MailLab::job('postmark', $port, ['config' => ['postmark_stream' => $stream]])])[0];
        $content = array_values(preg_grep('/^content /', $lab->events($port)));
        $body = explode("\r\n\r\n", base64_decode(substr($content[0], strlen('content '))), 2)[1];

        expect($outcome['thrown'])->toBeNull()
            ->and(json_decode($body, true, 512, JSON_THROW_ON_ERROR)['MessageStream'])->toBe($sent);
    });
})->with([
    'none' => ['', 'outbound'],
    'its own' => ['receipts', 'receipts'],
]);

it('gives the reason Resend refuses a mail for', function (int $status, string $name, string $message) {
    mailTestLab(function (MailLab $lab) use ($status, $name, $message) {
        $body = json_encode(['statusCode' => $status, 'name' => $name, 'message' => $message], JSON_THROW_ON_ERROR);
        $port = $lab->serve(['type' => 'http', 'status' => $status, 'body' => $body]);
        $outcome = $lab->run([MailLab::job('resend', $port)])[0];

        expect($outcome['thrown'])->toBe(MailException::class)
            ->and($outcome['previous'])->toBe(Resend\Exceptions\ErrorException::class)
            ->and($outcome['message'])->toBe($message)
            ->and($outcome['log'])->toHaveCount(1)
            ->and($outcome['log'][0]['message'])->toEndWith(': ' . $message);
    });
})->with([
    [401, 'validation_error', 'API key is invalid'],
    [422, 'missing_required_field', 'The request body is missing one or more required fields.'],
    [429, 'monthly_quota_exceeded', 'You have exceeded your monthly email sending quota.'],
]);

it('names a refused login as the reason', function () {
    mailTestLab(function (MailLab $lab) {
        $port = $lab->serve(['type' => 'smtp', 'replies' => ['PASSWORD' => '535 no']]);

        expect($lab->run(['mail' => MailLab::job('smtp', $port)])['mail']['message'])->toContain('authenticate');
    });
});

it('still sends when the BCC address is not an address', function () {
    mailTestLab(function (MailLab $lab) {
        $port = $lab->serve(['type' => 'smtp']);
        $outcome = $lab->run([
            'mail' => MailLab::job('smtp', $port, ['config' => ['smtp_bbc' => 'one@example.com,two@example.com']]),
        ])['mail'];

        expect($outcome['thrown'])->toBeNull()
            ->and($lab->events($port))->toContain('delivered user@example.com');
    });
});

it('asks for replies at the address of the site, if it has one', function () {
    mailTestLab(function (MailLab $lab) {
        [$with, $without, $broken] = [$lab->serve(['type' => 'smtp']), $lab->serve(['type' => 'smtp']), $lab->serve(['type' => 'smtp'])];
        $outcomes = $lab->run([
            MailLab::job('smtp', $with, ['config' => ['smtp_reply_to' => 'help@example.com']]),
            MailLab::job('smtp', $without),
            MailLab::job('smtp', $broken, ['config' => ['smtp_reply_to' => 'not an address']]),
        ]);

        expect(array_column($outcomes, 'thrown'))->toBe([null, null, null])
            ->and($lab->events($with))->toContain('Reply-To: help@example.com')
            ->and(preg_grep('/^Reply-To/', [...$lab->events($without), ...$lab->events($broken)]))->toBe([]);
    });
});

it('leaves it to the addressee, not to the BCC address, whether a mail was sent', function () {
    mailTestLab(function (MailLab $lab) {
        [$badBcc, $badAddressee] = [$lab->serve(['type' => 'smtp']), $lab->serve(['type' => 'smtp'])];
        $outcomes = $lab->run([
            MailLab::job('smtp', $badBcc, [
                'config' => ['smtp_bbc' => 'bad@example.com'],
                'queue' => ['user@example.com' => 0],
                'rounds' => 2,
                'gap' => 300,
            ]),
            MailLab::job('smtp', $badAddressee, [
                'config' => ['smtp_bbc' => 'backup@example.com'],
                'queue' => ['bad@example.com' => 0],
                'rounds' => 2,
                'gap' => 300,
            ]),
        ]);

        expect($outcomes[0]['queue'])->toBe([])
            ->and($outcomes[0]['log'])->toBe([])
            ->and(preg_grep('/^delivered/', $lab->events($badBcc)))->toHaveCount(1)
            ->and($outcomes[1]['queue'])->toBe(['bad@example.com'])
            ->and($outcomes[1]['tried'])->toBe(2)
            ->and($outcomes[1]['log'][0]['message'])->toContain('no such user')
            ->and(preg_grep('/^delivered/', $lab->events($badAddressee)))->toBeEmpty();
    });
});

it('logs a reason that is too long or not UTF-8', function () {
    mailTestLab(function (MailLab $lab) {
        $reply = str_repeat("550-\xC4\xE3 " . str_repeat('refused ', 10) . "\r\n", 20) . '550 no';
        $port = $lab->serve(['type' => 'smtp', 'replies' => ['MAIL' => 'base64:' . base64_encode($reply)]]);
        $outcome = $lab->run(['mail' => MailLab::job('smtp', $port)])['mail'];

        expect($outcome['thrown'])->toBe(MailException::class)
            ->and(mb_check_encoding($outcome['message'], 'UTF-8'))->toBeTrue()
            ->and($outcome['log'])->toHaveCount(1)
            ->and($outcome['log'][0]['message'])->toContain('refused refused');
    });
});

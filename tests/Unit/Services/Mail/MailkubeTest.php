<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\Mail;
use App\Services\Mail\Mailkube;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mailkube\Exception\ApiException;
use Mailkube\Exception\AuthenticationException;
use Mailkube\Exception\ConnectionException;
use Mailkube\Exception\InvalidRequestException;
use Mailkube\Exception\MailkubeException;

require_once __DIR__ . '/../../../../app/predefine.php';

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();

    mailkubeSetting('email_driver', 'mailkube');
    mailkubeSetting('mailkube_api_key', 'mk_test_key');
    mailkubeSetting('mailkube_from', 'SSPanel <noreply@example.com>');
    mailkubeSetting('mailkube_user_agent', '');
});

afterEach(function () {
    DB::connection()->rollBack();
});

function mailkubeSetting(string $item, string $value): void
{
    (new Config())->where('item', $item)->delete();
    (new Config())->insert(['item' => $item, 'value' => $value, 'class' => 'email', 'type' => 'string']);
}

function mailkubeMockClient(array $responses, array &$history): Client
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));

    return new Client(['handler' => $stack]);
}

function mailkubeResponse(int $status, array $body): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
}

function mailkubeAccepted(): Response
{
    return mailkubeResponse(200, [
        'id' => '8f1d2c3b-4a5e-6f70-8910-a1b2c3d4e5f6',
        'message_id' => '<8f1d2c3b-4a5e-6f70-8910-a1b2c3d4e5f6@msg.mailkube.com>',
    ]);
}

function mailkubeSentUserAgent(): string
{
    $history = [];
    (new Mailkube(mailkubeMockClient([mailkubeAccepted()], $history)))
        ->send('user@example.com', 'Subject', '<p>Body</p>');

    return $history[0]['request']->getHeaderLine('User-Agent');
}

it('routes the mailkube email_driver to the Mailkube driver', function () {
    expect(Mail::getClient())->toBeInstanceOf(Mailkube::class);
});

it('sends the message as an HTML email from the configured sender', function () {
    $history = [];
    $driver = new Mailkube(mailkubeMockClient([mailkubeAccepted()], $history));

    $driver->send('user@example.com', 'Subject', '<p>Body</p>');

    expect($history)->toHaveCount(1);
    $request = $history[0]['request'];

    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://api.mailkube.com/mta/v1/emails')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer mk_test_key')
        ->and(json_decode((string) $request->getBody(), true))->toEqual([
            'from' => 'SSPanel <noreply@example.com>',
            'to' => 'user@example.com',
            'subject' => 'Subject',
            'html' => '<p>Body</p>',
        ]);
});

it('identifies the panel in the User-Agent by default', function (string $stored) {
    mailkubeSetting('mailkube_user_agent', $stored);

    expect(mailkubeSentUserAgent())
        ->toStartWith('mailkube-php/')
        ->toEndWith(' sspanel-uim/' . VERSION);
})->with([
    'empty' => [''],
    'whitespace only' => ['   '],
]);

it('sends the configured User-Agent token instead of the default', function () {
    mailkubeSetting('mailkube_user_agent', 'my-panel/2.0');

    expect(mailkubeSentUserAgent())
        ->toEndWith(' my-panel/2.0')
        ->not->toContain('sspanel-uim');
});

it('uses the API key from the email settings over MAILKUBE_API_KEY', function () {
    putenv('MAILKUBE_API_KEY=mk_env_key');
    $history = [];

    try {
        (new Mailkube(mailkubeMockClient([mailkubeAccepted()], $history)))
            ->send('user@example.com', 'Subject', '<p>Body</p>');
    } finally {
        putenv('MAILKUBE_API_KEY');
    }

    expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer mk_test_key');
});

it('refuses to send without an API key', function () {
    mailkubeSetting('mailkube_api_key', '');
    $history = [];
    $client = mailkubeMockClient([], $history);

    expect(fn () => new Mailkube($client))
        ->toThrow(MailkubeException::class, 'No API key provided')
        ->and($history)->toBeEmpty();
});

it('raises the error the Mailkube API returns', function (int $status, string $name, string $exception) {
    $history = [];
    $driver = new Mailkube(mailkubeMockClient([
        mailkubeResponse($status, ['name' => $name, 'message' => 'Refused.', 'statusCode' => $status]),
    ], $history));
    $caught = null;

    try {
        $driver->send('user@example.com', 'Subject', '<p>Body</p>');
    } catch (ApiException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf($exception)
        ->and($caught->errorName)->toBe($name);
})->with([
    'invalid API key' => [403, 'invalid_api_key', AuthenticationException::class],
    'sender domain not allowed' => [422, 'from_domain_not_allowed', InvalidRequestException::class],
]);

it('raises a connection error when the API is unreachable', function () {
    $history = [];
    $driver = new Mailkube(mailkubeMockClient([
        new ConnectException('Connection refused', new Request('POST', 'https://api.mailkube.com/mta/v1/emails')),
    ], $history));

    expect(fn () => $driver->send('user@example.com', 'Subject', '<p>Body</p>'))
        ->toThrow(ConnectionException::class);
});

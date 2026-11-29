<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\Mail;
use App\Services\Mail\Mailkube;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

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

/**
 * Stores one email setting, replacing any stored value.
 *
 * @param string $item  Setting name.
 * @param string $value Setting value.
 *
 * @return void
 */
function mailkubeSetting(string $item, string $value): void
{
    (new Config())->where('item', $item)->delete();
    (new Config())->insert(['item' => $item, 'value' => $value, 'class' => 'email', 'type' => 'string']);
}

/**
 * Sends one message through a driver whose client answers with $response, and returns the request.
 *
 * @param Response|Throwable $response The answer, or the failure, the client returns.
 *
 * @return Request
 */
function mailkubeSend(Response|Throwable $response): Request
{
    $history = [];
    $stack = HandlerStack::create(new MockHandler([$response]));
    $stack->push(Middleware::history($history));

    (new Mailkube(new Client(['handler' => $stack])))->send('user@example.com', 'Subject', '<p>Body</p>');

    return $history[0]['request'];
}

/**
 * An answer from the Mailkube API.
 *
 * @param int $status HTTP status.
 *
 * @return Response
 */
function mailkubeResponse(int $status): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], '{}');
}

it('routes the mailkube email_driver to the Mailkube driver', function () {
    expect(Mail::getClient())->toBeInstanceOf(Mailkube::class);
});

it('posts the message as an HTML email from the configured sender', function () {
    $request = mailkubeSend(mailkubeResponse(200));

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

    expect(mailkubeSend(mailkubeResponse(200))->getHeaderLine('User-Agent'))->toBe('sspanel-uim/' . VERSION);
})->with([
    'empty' => [''],
    'whitespace only' => ['   '],
]);

it('sends the configured User-Agent instead of the default', function () {
    mailkubeSetting('mailkube_user_agent', 'my-panel/2.0');

    expect(mailkubeSend(mailkubeResponse(200))->getHeaderLine('User-Agent'))->toBe('my-panel/2.0');
});

it('sends with empty values when the settings were never imported', function () {
    (new Config())->whereIn('item', ['mailkube_api_key', 'mailkube_from', 'mailkube_user_agent'])->delete();

    $request = mailkubeSend(mailkubeResponse(200));

    expect($request->getHeaderLine('Authorization'))->toBe('Bearer')
        ->and($request->getHeaderLine('User-Agent'))->toBe('sspanel-uim/' . VERSION)
        ->and(json_decode((string) $request->getBody(), true)['from'])->toBe('');
});

it('raises the error the Mailkube API returns', function () {
    expect(fn () => mailkubeSend(mailkubeResponse(403)))
        ->toThrow(ClientException::class);
});

it('raises a connection error when the API is unreachable', function () {
    $refused = new ConnectException('Connection refused', new Request('POST', 'https://api.mailkube.com/mta/v1/emails'));

    expect(fn () => mailkubeSend($refused))->toThrow(ConnectException::class);
});

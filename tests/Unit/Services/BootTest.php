<?php

declare(strict_types=1);

use App\Services\Boot;
use Sentry\Event;
use Sentry\Options;

beforeEach(function () {
    $this->dsn = $_ENV['sentry_dsn'] ?? '';
    $_ENV['sentry_dsn'] = 'https://key@sentry.invalid/1';
    $this->sentry = new Options(Boot::sentryOptions());
});

afterEach(function () {
    $_ENV['sentry_dsn'] = $this->dsn;
});

it('reports the page of an error', function (string $path, string $query, string $reported) {
    // What the SDK takes from a request. It takes nothing on the command line.
    $event = Event::createEvent()->setRequest([
        'url' => 'https://panel.example.com' . $path . $query,
        'method' => 'POST',
        'query_string' => ltrim($query, '?'),
        'headers' => ['X-Telegram-Bot-Api-Secret-Token' => ['secret-header']],
    ]);

    expect(($this->sentry->getBeforeSendCallback())($event)->getRequest())
        ->toBe(['url' => 'https://panel.example.com' . $reported, 'method' => 'POST']);
})->with([
    ['/mod_mu/users', '?key=secret-key&node_id=1', '/mod_mu/users'],
    ['/sub/secret-token/clash', '', '/sub/***/clash'],
    ['/password/token/secret-token', '', '/password/token/***'],
    ['/auth/login', '', '/auth/login'],
]);

it('does not report the body of a request', function () {
    expect($this->sentry->getMaxRequestBodySize())->toBe('none');
});

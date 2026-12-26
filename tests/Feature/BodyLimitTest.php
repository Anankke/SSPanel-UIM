<?php

declare(strict_types=1);

use App\Models\User;

beforeEach(function () {
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
});

it('refuses a body over the limit', function (string $path, string $field, bool $signedIn) {
    $GLOBALS['user']->isLogin = $signedIn;
    $response = $this->post($path, [$field => str_repeat('<', 200000)]);

    expect($response->getStatusCode())->toBe(413)
        ->and(json_decode((string) $response->getBody(), true)['ret'])->toBe(0);
})->with([
    ['/auth/login', 'email', false],
    ['/auth/register', 'name', false],
    ['/password/reset', 'email', false],
    ['/user/ticket', 'comment', true],
]);

it('refuses a body the panel never sends', function () {
    $GLOBALS['user']->isLogin = false;
    $request = $this->createRequest('POST', '/auth/login')->withHeader('Content-Type', 'application/xml');
    $request->getBody()->write('<a><email>x</email></a>');

    expect($this->app->handle($request)->getStatusCode())->toBe(413);
});

it('refuses an address or a cookie of the same length', function (string $path, array $headers) {
    $GLOBALS['user']->isLogin = false;

    expect($this->get($path, $headers)->getStatusCode())->toBe(413);
})->with([
    'query' => ['/auth/register?code=' . str_repeat('a', 200000), []],
    'path' => ['/password/token/' . str_repeat('a', 200000), []],
    'subscription' => ['/sub/' . str_repeat('a', 200000) . '/clash', []],
    'cookie' => ['/auth/login', ['Cookie' => 'redir=' . str_repeat('a', 200000)]],
]);

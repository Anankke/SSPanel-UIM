<?php

declare(strict_types=1);

beforeEach(function () {
    $this->cookieServer = null;
    $this->cookieServerPipes = [];
    $this->cookieServerPort = 0;
});

afterEach(function () {
    stopTestServer($this->cookieServer, $this->cookieServerPipes);
});

function cookieTestSetCookies(int $port): array
{
    set_error_handler(static fn (): bool => true);

    try {
        $body = file_get_contents('http://127.0.0.1:' . $port . '/');
    } finally {
        restore_error_handler();
    }

    if ($body !== 'ok') {
        throw new RuntimeException('unexpected body: ' . $body);
    }

    return array_values(array_filter(
        $http_response_header ?? [],
        static fn (string $header): bool => stripos($header, 'Set-Cookie:') === 0
    ));
}

function cookieTestHeader(array $headers, string $name): string
{
    foreach ($headers as $header) {
        if (stripos($header, 'Set-Cookie: ' . $name . '=') === 0) {
            return $header;
        }
    }

    return '';
}

it('sets every cookie with SameSite=Lax, Secure and HttpOnly', function () {
    [$process, $pipes, $port] = startTestServer(__DIR__ . '/../../Fixtures/cookie-router.php');
    $this->cookieServer = $process;
    $this->cookieServerPipes = $pipes;

    $headers = cookieTestSetCookies($port);

    expect($headers)->toHaveCount(7);

    foreach (['uid', 'email', 'key', 'ip', 'device', 'expire_in'] as $name) {
        $header = strtolower(cookieTestHeader($headers, $name));

        expect($header)->not->toBeEmpty()
            ->and($header)->toContain('set-cookie: ' . $name . '=')
            ->and($header)->toContain('samesite=lax')
            ->and($header)->toContain('secure')
            ->and($header)->toContain('httponly')
            ->and($header)->toContain('path=/')
            ->and($header)->toContain('expires=')
            ->and($header)->toContain('max-age=');
    }
});

it('keeps the domain attribute when one is given', function () {
    [$process, $pipes, $port] = startTestServer(__DIR__ . '/../../Fixtures/cookie-router.php');
    $this->cookieServer = $process;
    $this->cookieServerPipes = $pipes;

    $header = strtolower(cookieTestHeader(cookieTestSetCookies($port), 'scoped'));

    expect($header)->not->toBeEmpty()
        ->and($header)->toContain('domain=example.com')
        ->and($header)->toContain('samesite=lax')
        ->and($header)->toContain('secure')
        ->and($header)->toContain('httponly')
        ->and($header)->toContain('path=/');
});

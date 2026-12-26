<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\Cookie;
use App\Services\DB;
use App\Utils\Hash;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\Site;

function loginCookieUser(): User
{
    $user = paymentUser('0');
    $user->passwd = bin2hex(random_bytes(8));
    $user->api_token = bin2hex(random_bytes(16));
    $user->save();

    return $user;
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->cookies = $_COOKIE;
    $this->env = $_ENV;
    siteSetting('enable_login_bind_ip', false);
    siteSetting('enable_login_bind_device', false);
});

afterEach(function () {
    $_COOKIE = $this->cookies;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('opens the account it was made for', function () {
    [$mine, $other] = [loginCookieUser(), loginCookieUser()];
    $expires = time() + 60;
    $as = static function (User $user) use ($mine, $expires): User {
        $_COOKIE = [
            'uid' => (string) $user->id,
            'email' => $user->email,
            'key' => Hash::cookieHash($mine->pass, $mine->id, $expires),
            'ip' => '',
            'device' => '',
            'expire_in' => (string) $expires,
        ];

        return (new Cookie())->getUser();
    };

    expect($as($mine)->isLogin)->toBeTrue()
        ->and($as($other)->isLogin)->toBeFalse();
});

it('gives cookies to the address the browser knows, and takes back those of earlier releases', function () {
    $site = new Site();
    $domains = static fn (ResponseInterface $answer): array => array_map(
        static fn (string $cookie): string => (preg_match('/; domain=([^;]*)/i', $cookie, $match) === 1 ? $match[1] : '')
            . (str_contains($cookie, 'Max-Age=0') ? ' removed' : ''),
        $answer->getHeader('Set-Cookie')
    );

    try {
        $site->install();
        $site->db->table('user')->insert([
            'email' => 'u@example.com',
            'pass' => Hash::passwordHash('correct horse battery'),
            'passwd' => 'u',
            'uuid' => '0a1b2c3d-0000-4000-8000-000000000007',
            'port' => 1,
            'remark' => '',
        ]);
        $headers = ['Host' => 'test.example.com:8443', 'User-Agent' => 'pest'];
        $login = $site->request('POST', '/auth/login', [
            'headers' => $headers,
            'form_params' => ['email' => 'u@example.com', 'password' => 'correct horse battery'],
        ]);
        $cookies = array_map(static fn (string $cookie): string => strtok($cookie, ';'), array_slice($login->getHeader('Set-Cookie'), 6));
        $logout = $site->request('GET', '/user/logout', ['headers' => $headers + ['Cookie' => implode('; ', $cookies)]]);
    } finally {
        $site->remove();
    }

    $earlier = array_fill(0, 6, 'test.example.com removed');

    expect($domains($login))->toBe([...$earlier, ...array_fill(0, 6, '')])
        ->and($domains($logout))->toBe([...$earlier, ...array_fill(0, 6, ' removed')]);
});

it('keeps a user who changes the address signed in for as long as before', function () {
    $site = new Site();
    $cookies = static function (ResponseInterface $answer): array {
        $pairs = array_map(static fn (string $cookie): string => strtok($cookie, ';'), array_slice($answer->getHeader('Set-Cookie'), 6));

        return array_column(array_map(static fn (string $pair): array => explode('=', $pair, 2), $pairs), 1, 0);
    };
    $as = static fn (array $cookies): array => ['headers' => [
        'Host' => 'test.example.com',
        'User-Agent' => 'pest',
        'Cookie' => implode('; ', array_map(static fn (string $name, string $value): string => $name . '=' . $value, array_keys($cookies), $cookies)),
    ]];

    try {
        $site->install();
        $site->db->table('user')->insert([
            'email' => 'old@example.com',
            'pass' => Hash::passwordHash('correct horse battery'),
            'passwd' => 'u',
            'uuid' => '0a1b2c3d-0000-4000-8000-000000000007',
            'port' => 1,
            'remark' => '',
        ]);
        $before = $cookies($site->request('POST', '/auth/login', ['form_params' => [
            'email' => 'old@example.com', 'password' => 'correct horse battery', 'remember_me' => 'true',
        ]]));
        $after = $cookies($site->request('POST', '/user/edit/email', $as($before) + ['form_params' => ['newemail' => 'new@example.com']]));
        $status = $site->request('GET', '/user/profile', $as($after))->getStatusCode();
    } finally {
        $site->remove();
    }

    expect(urldecode($after['email']))->toBe('new@example.com')
        ->and((int) $after['expire_in'])->toEqualWithDelta((int) $before['expire_in'], 5)
        ->and($status)->toBe(200);
});

it('opens the page that was asked for before the login', function (string $path, ?string $kept) {
    $site = new Site();
    $cookie = static fn (ResponseInterface $response): ?string => preg_match('/^redir=([^;]+)/m', implode("\n", $response->getHeader('Set-Cookie')), $match) === 1
        ? urldecode($match[1]) : null;

    try {
        $site->install();
        $site->db->table('user')->insert([
            'email' => 'back@example.com',
            'pass' => Hash::passwordHash('correct horse battery'),
            'passwd' => 'u',
            'uuid' => '0a1b2c3d-0000-4000-8000-000000000008',
            'port' => 1,
            'remark' => '',
        ]);
        $asked = $site->request('GET', $path);
        $login = $site->request('POST', '/auth/login', [
            'headers' => ['Host' => 'test.example.com', 'User-Agent' => 'pest', 'Cookie' => 'redir=' . urlencode((string) $kept)],
            'form_params' => ['email' => 'back@example.com', 'password' => 'correct horse battery'],
        ]);
    } finally {
        $site->remove();
    }

    expect($asked->getHeaderLine('Location'))->toBe('/auth/login')
        ->and($cookie($asked))->toBe($kept)
        ->and($login->getHeaderLine('HX-Redirect'))->toBe($kept ?? '/user')
        ->and($cookie($login))->toBe($kept === null ? null : 'deleted');
})->with([
    ['/user/ticket/5/view', '/user/ticket/5/view'],
    ['/user/order/create?product_id=1', '/user/order/create?product_id=1'],
    ['/user/logout', null],
]);

it('takes a list in a cookie for none', function () {
    $site = new Site();
    $as = static fn (string $cookie): array => [
        'headers' => ['Host' => 'test.example.com', 'User-Agent' => 'pest', 'Cookie' => $cookie],
    ];

    try {
        $site->install();
        $page = $site->request('GET', '/tos', $as('uid[]=a; email[]=a; key[]=a; ip[]=a; device[]=a; expire_in[]=a'));
        $login = $site->request('POST', '/auth/login', $as('redir[]=a'));
    } finally {
        $site->remove();
    }

    expect($page->getStatusCode())->toBe(200)
        ->and($login->getStatusCode())->toBe(200)
        ->and(json_decode((string) $login->getBody(), true)['ret'])->toBe(0);
});

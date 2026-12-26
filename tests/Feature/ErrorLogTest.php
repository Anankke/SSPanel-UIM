<?php

declare(strict_types=1);

use App\Middleware\ErrorHandler;
use App\Models\Config;
use App\Services\DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;

const ERROR_LOG_PASSWORD = 'correct horse battery';

function errorLogFails(string $password): never
{
    throw new RuntimeException('Nothing works', 0, new LogicException('Something is wrong'));
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    // PostgreSQL answers nothing more in a transaction once a query has failed.
    Config::getPublicConfig();
    $this->previousEnv = $_ENV;
    $_ENV['debug'] = false;
    $_ENV['sentry_dsn'] = '';
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = null;
    $this->file = tempnam(sys_get_temp_dir(), 'errorlog');
    $this->previousIni = [
        'error_log' => ini_set('error_log', $this->file),
        'zend.exception_ignore_args' => ini_set('zend.exception_ignore_args', '0'),
        'zend.exception_string_param_max_len' => ini_set('zend.exception_string_param_max_len', '100'),
    ];

    $this->site = AppFactory::create();
    $this->site->add(new ErrorHandler());
    $this->answer = fn (string $uri): ResponseInterface => $this->site->handle($this->createRequest('GET', $uri));
});

afterEach(function () {
    foreach ($this->previousIni as $name => $value) {
        ini_set($name, (string) $value);
    }

    unlink($this->file);
    $GLOBALS['user'] = $this->previousUser;
    $_ENV = $this->previousEnv;
    DB::connection()->rollBack();
});

it('logs where an exception came from, without tokens, queries and arguments', function (string $path, string $logged) {
    $this->site->get('/{path:.*}', static fn () => errorLogFails(ERROR_LOG_PASSWORD));
    $response = ($this->answer)($path . '?key=in-the-query');
    $log = file_get_contents($this->file);

    expect($response->getStatusCode())->toBe(500)
        ->and($log)->toContain('500 GET ' . $logged . PHP_EOL)
        ->and($log)->toContain('RuntimeException: Nothing works in ' . __FILE__ . ':15' . PHP_EOL . '#0 ' . __FILE__ . ':')
        ->and($log)->toContain('LogicException: Something is wrong in ' . __FILE__ . ':15')
        ->and($log)->toContain(' errorLogFails()')
        ->and($log)->not->toContain('T0kenOfAUser')
        ->and($log)->not->toContain('in-the-query')
        ->and($log)->not->toContain(ERROR_LOG_PASSWORD);
})->with([
    ['/user/order/12/view', '/user/order/12/view'],
    ['/link/T0kenOfAUser', '/link/***'],
    ['/sub/T0kenOfAUser/clash', '/sub/***/clash'],
    ['/password/token/T0kenOfAUser', '/password/token/***'],
    ['/s/T0kenOfAUserT0kenOfAUserT0kenOfAUser', '/s/***'],
]);

it('logs an error of the database without the values of the query', function () {
    $this->site->get('/', static fn () => DB::table('no_such_table')->where('pass', ERROR_LOG_PASSWORD)->first());
    $response = ($this->answer)('/');
    $log = file_get_contents($this->file);

    expect($response->getStatusCode())->toBe(500)
        ->and($log)->toContain('Illuminate\Database\QueryException: SQLSTATE[')
        ->and($log)->toContain('no_such_table')
        ->and($log)->not->toContain(ERROR_LOG_PASSWORD);
});

<?php

declare(strict_types=1);

use App\Services\DB;

beforeEach(function () {
    $this->originalEnv = $_ENV;
    $_ENV['db_driver'] = 'mariadb';
});

afterEach(function () {
    $_ENV = $this->originalEnv;
});

it('propagates connection failures', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_host'] = '127.0.0.1';
    $_ENV['db_socket'] = '';
    $_ENV['db_port'] = 1;

    expect(fn () => DB::init())->toThrow(PDOException::class);
});

it('gets config with read/write split enabled', function () {
    $_ENV['enable_db_rw_split'] = true;
    $_ENV['read_db_hosts'] = 'localhost';
    $_ENV['write_db_host'] = 'localhost';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_charset'] = 'utf8';
    $_ENV['db_collation'] = 'utf8_unicode_ci';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '3306';

    $expected = [
        'driver' => 'mariadb',
        'read' => [
            'host' => 'localhost',
        ],
        'write' => [
            'host' => 'localhost',
        ],
        'sticky' => true,
        'database' => 'test_db',
        'username' => 'username',
        'password' => 'password',
        'charset' => 'utf8',
        'collation' => 'utf8_unicode_ci',
        'prefix' => '',
        'port' => '3306',
    ];

    $result = DB::getConfig();
    expect($result)->toBe($expected);
});

it('takes the driver from db_driver and uses mariadb without one', function (bool $split) {
    $_ENV['enable_db_rw_split'] = $split;
    $_ENV['db_driver'] = 'pgsql';
    $configured = DB::getConfig()['driver'];
    unset($_ENV['db_driver']);

    expect($configured)->toBe('pgsql')
        ->and(DB::getConfig()['driver'])->toBe('mariadb');
})->with(['one host' => false, 'read/write split' => true]);

it('resolves SQLite paths from the project root', function () {
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = 'storage/database.sqlite';
    $_ENV['db_prefix'] = '';

    expect(DB::getConfig()['database'])->toBe(BASE_PATH . '/storage/database.sqlite')
        ->and(DB::sqlitePath())->toBe(BASE_PATH . '/storage/database.sqlite');

    $_ENV['db_database'] = '/tmp/database.sqlite';
    expect(DB::sqlitePath())->toBe('/tmp/database.sqlite');

    $_ENV['db_database'] = ':memory:';
    expect(DB::sqlitePath())->toBe(':memory:')
        ->and(DB::getConfig()['database'])->toBe(':memory:');
});

it('preserves special SQLite paths without creating files', function (string $path) {
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = $path;
    $_ENV['db_prefix'] = '';

    DB::createSqliteFile();

    expect(DB::getConfig()['database'])->toBe($path);
})->with(['', ':memory:', 'file:memory?mode=memory']);

it('preserves absolute SQLite paths', function (string $path) {
    $_ENV['db_driver'] = 'sqlite';
    $_ENV['db_database'] = $path;
    $_ENV['db_prefix'] = '';

    expect(DB::getConfig()['database'])->toBe($path);
})->with(['/tmp/database.sqlite', 'C:\\database.sqlite', 'C:/database.sqlite']);

it('does not change database names for non-SQLite drivers', function () {
    $_ENV['db_driver'] = 'pgsql';
    $_ENV['db_database'] = 'sspanel_test';

    DB::createSqliteFile();

    expect($_ENV['db_database'])->toBe('sspanel_test');
});

it('gets config with read/write split disabled', function () {
    $_ENV['enable_db_rw_split'] = false;
    $_ENV['db_host'] = 'localhost';
    $_ENV['db_socket'] = '/tmp/mysql.sock';
    $_ENV['db_database'] = 'test_db';
    $_ENV['db_username'] = 'username';
    $_ENV['db_password'] = 'password';
    $_ENV['db_charset'] = 'utf8';
    $_ENV['db_collation'] = 'utf8_unicode_ci';
    $_ENV['db_prefix'] = '';
    $_ENV['db_port'] = '3306';

    $expected = [
        'driver' => 'mariadb',
        'host' => 'localhost',
        'unix_socket' => '/tmp/mysql.sock',
        'database' => 'test_db',
        'username' => 'username',
        'password' => 'password',
        'charset' => 'utf8',
        'collation' => 'utf8_unicode_ci',
        'prefix' => '',
        'port' => '3306',
    ];

    $result = DB::getConfig();
    expect($result)->toBe($expected);
});

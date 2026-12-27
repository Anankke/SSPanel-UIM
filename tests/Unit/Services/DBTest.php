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

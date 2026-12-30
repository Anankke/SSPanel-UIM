<?php

declare(strict_types=1);

/*
 * Runs xcat Migration on another database than the one of the test run, for a panel in the directory <root>:
 * migrate.php <root> <database> <arguments...>
 */

use App\Command\Migration;
use App\Services\DB;

define('BASE_PATH', $argv[1]);

require __DIR__ . '/../bootstrap.php';

if (getenv('LOCK_WAIT_SECONDS') !== false) {
    (new ReflectionProperty(Migration::class, 'lock_wait_seconds'))->setValue(null, (int) getenv('LOCK_WAIT_SECONDS'));
}

$_ENV['db_database'] = $argv[2];
DB::init();
(new Migration(['xcat', 'Migration', ...array_slice($argv, 3)]))->boot();

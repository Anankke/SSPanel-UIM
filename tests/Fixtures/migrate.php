<?php

declare(strict_types=1);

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

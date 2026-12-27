<?php

declare(strict_types=1);

/*
 * Runs a statement once a backup has begun to write its rows: sql-server-change.php <root> <database> <directory of the backups> <statement>
 */

use App\Services\DB;

define('BASE_PATH', $argv[1]);

require __DIR__ . '/../bootstrap.php';

$_ENV['db_database'] = $argv[2];
DB::init();
echo 'ready', PHP_EOL;

for ($attempt = 0; $attempt < 3000; $attempt++) {
    clearstatcache();

    foreach (glob($argv[3] . '/*.sql') ?: [] as $dump) {
        if ((int) @filesize($dump) > 5000000) {
            DB::connection()->unprepared($argv[4]);
            echo 'changed', PHP_EOL;

            exit;
        }
    }

    usleep(10000);
}

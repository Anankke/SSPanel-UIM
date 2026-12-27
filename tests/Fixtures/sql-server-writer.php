<?php

declare(strict_types=1);

/*
 * Writes to two tables in one transaction, in either order, until it is told to stop: sql-server-writer.php <root> <database>
 * Says so when it has started, and at the end how often it wrote and how often it failed.
 */

use App\Services\DB;

define('BASE_PATH', $argv[1]);

require __DIR__ . '/../bootstrap.php';

$_ENV['db_database'] = $argv[2];
DB::init();
stream_set_blocking(STDIN, false);
$written = $failed = 0;

for ($number = 1; fgets(STDIN) !== "stop\n"; $number++) {
    try {
        DB::connection()->transaction(static function () use ($number): void {
            foreach ($number % 2 === 0 ? ['left_half', 'right_half'] : ['right_half', 'left_half'] as $table) {
                DB::table($table)->insert(['number' => $number]);
            }
        });
        $written++;
    } catch (Throwable) {
        $failed++;
    }

    if ($number === 1) {
        echo 'started', PHP_EOL;
    }
}

echo json_encode(['written' => $written, 'failed' => $failed]), PHP_EOL;

<?php

declare(strict_types=1);

/*
 * Runs one job of the panel's mail code in its own process and prints the outcome as JSON.
 * The settings, the queue and the system log are temporary tables, so jobs can run side by side. A job with a
 * "database" keeps its queue and its system log there instead, for other processes to work on as well.
 */

use App\Services\Cron;
use App\Services\DB;
use App\Services\Mail;

use const PHP_EOL;

require __DIR__ . '/../bootstrap.php';

$job = json_decode($argv[1], true);
ini_set('display_errors', 'stderr');
ini_set('memory_limit', '-1');

DB::init();

if (isset($job['database'])) {
    DB::statement("CREATE DATABASE IF NOT EXISTS {$job['database']}");
    DB::statement("CREATE TABLE IF NOT EXISTS {$job['database']}.email_queue LIKE email_queue");
    DB::statement("CREATE TABLE IF NOT EXISTS {$job['database']}.syslog LIKE syslog");
    DB::statement("CREATE TEMPORARY TABLE {$job['database']}.config LIKE config");
    DB::statement("USE {$job['database']}");
} else {
    foreach (['config', 'email_queue', 'syslog'] as $table) {
        DB::statement("CREATE TEMPORARY TABLE lab_{$table} LIKE {$table}");
        DB::statement("ALTER TABLE lab_{$table} RENAME {$table}");
    }
}

foreach (json_decode(file_get_contents(BASE_PATH . '/config/settings.json'), true) as $row) {
    $row['value'] = $job['config'][$row['item']] ?? $row['value'];

    if (! in_array($row['item'], $job['missing'] ?? [], true)) {
        DB::table('config')->insert($row);
    }
}

foreach ($job['queue'] ?? [] as $to => $age) {
    DB::table('email_queue')->insert([
        'to_email' => $to,
        'subject' => 'Lab',
        'template' => $job['template'] ?? 'test.tpl',
        'array' => json_encode($job['array'] ?? []),
        'time' => time() - $age,
    ]);
}

/**
 * Lets the queue get older by this many seconds.
 */
function pass(int $seconds): void
{
    DB::statement(
        "UPDATE email_queue SET `time` = `time` - ?, `array` = IF(JSON_EXISTS(`array`, '$._retry.due'), "
        . "JSON_SET(`array`, '$._retry.due', JSON_VALUE(`array`, '$._retry.due') - ?), `array`)",
        [$seconds, $seconds]
    );
}

$outcome = ['thrown' => null, 'message' => null, 'previous' => null];
$tried = [];
$start = microtime(true);
ob_start();

try {
    if ($job['clean'] ?? false) {
        Cron::cleanDb();
    } elseif (isset($job['queue'])) {
        for ($round = 0; $round < ($job['rounds'] ?? 1); $round++) {
            // "late" is how long ago the cron run started when it gets to the queue, "gap" the time between two rounds.
            $_SERVER['REQUEST_TIME'] = time() - ($job['late'][$round] ?? 0);
            $before = ob_get_length();
            Cron::processEmailQueue();
            $tried[] = substr_count(ob_get_contents(), '发送邮件至 ', $before);
            pass($job['gap'] ?? 0);
        }
    } else {
        Mail::send('user@example.com', 'Lab', $job['template'] ?? 'test.tpl', [
            'text' => str_repeat(str_repeat('x', 900) . PHP_EOL, intdiv($job['text'] ?? 0, 901)),
        ]);
    }
} catch (Throwable $e) {
    $outcome = [
        'thrown' => $e::class,
        'message' => $e->getMessage(),
        'previous' => $e->getPrevious() === null ? null : $e->getPrevious()::class,
    ];
    unset($e);
}

$outcome['output'] = mb_scrub(ob_get_clean());
$outcome['seconds'] = microtime(true) - $start;
$outcome['log'] = DB::table('syslog')->get(['channel', 'level', 'message', 'context'])->all();
$outcome['queue'] = DB::table('email_queue')->orderBy('id')->pluck('to_email')->all();
$outcome['ages'] = DB::table('email_queue')->orderBy('id')->pluck('time')->map(static fn ($time) => time() - $time)->all();
$outcome['tried'] = array_sum($tried);
$outcome['tried_in'] = array_keys(array_filter($tried));
$outcome['in_transaction'] = DB::connection()->getPdo()->inTransaction();

echo PHP_EOL . json_encode($outcome, JSON_THROW_ON_ERROR);

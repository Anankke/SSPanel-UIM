<?php

declare(strict_types=1);

/*
 * Runs one job of the panel's mail code in its own process and prints the outcome as JSON.
 * It works on the database of the job, which other jobs may be working on as well, but with settings of its own.
 */

use App\Models\Config;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Mail;
use App\Services\Migrations;
use Illuminate\Database\Schema\Blueprint;
use Tests\Fixtures\LabDatabase;

use const PHP_EOL;

require __DIR__ . '/../bootstrap.php';

$job = json_decode($argv[1], true);
ini_set('display_errors', 'stderr');
ini_set('memory_limit', '-1');

foreach ($job['limits'] ?? [] as $class => $limits) {
    foreach ($limits as $name => $seconds) {
        (new ReflectionProperty($class, $name))->setValue(null, $seconds);
    }
}

$_ENV['db_database'] = LabDatabase::name($job['database']);
DB::init();
$migrations = (new Migrations())->files();
$tables = (require array_first($migrations))->tables();

foreach (['email_queue', 'syslog'] as $table) {
    if (! DB::schema()->hasTable($table)) {
        DB::schema()->create($table, $tables[$table]);
    }
}

if (! DB::schema()->hasTable('email_dropped')) {
    (require $migrations['2026122705_create_email_dropped'])->up();
}

if (DB::connection()->getDriverName() === 'sqlsrv') {
    // A temporary table has another name there, so jobs on one database share the settings of the last to start.
    DB::schema()->dropIfExists('config');
}

DB::schema()->create('config', static function (Blueprint $table) use ($tables): void {
    DB::connection()->getDriverName() === 'sqlsrv' || $table->temporary();
    $tables['config']($table);
});

$settings = array_column(json_decode(file_get_contents(BASE_PATH . '/config/settings.json'), true), null, 'item');
$settings = array_diff_key($settings, array_flip($job['missing'] ?? []));

foreach (array_intersect_key($job['config'], $settings) as $item => $value) {
    // SQL Server takes the type of a column from all rows, and a number in one makes it a number.
    $settings[$item]['value'] = (string) $value;
}

insertSettings($settings);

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
    foreach (DB::table('email_queue')->get() as $mail) {
        $array = json_decode($mail->array);

        if (isset($array->_retry)) {
            $array->_retry->due -= $seconds;
            $array->_retry->failed -= $seconds;
        }

        DB::table('email_queue')->where('id', $mail->id)->update([
            'time' => $mail->time - $seconds,
            'array' => json_encode($array),
        ]);
    }

    Config::set('mail_settings_changed_at', Config::obtain('mail_settings_changed_at') - $seconds);
}

$outcome = ['thrown' => null, 'message' => null, 'previous' => null];
$tried = [];

if (isset($job['limits'])) {
    Mail::genHtml('test.tpl', []);
    Mail::getClient();
}

$start = hrtime(true);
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
$outcome['seconds'] = (hrtime(true) - $start) / 1e9;
$outcome['log'] = DB::table('syslog')->get(['channel', 'level', 'message', 'context'])->all();
$outcome['queue'] = DB::table('email_queue')->orderBy('id')->pluck('to_email')->all();
$outcome['ages'] = DB::table('email_queue')->orderBy('id')->pluck('time')->map(static fn ($time) => time() - $time)->all();
$outcome['dropped'] = DB::table('email_dropped')->orderBy('id')->get(['domain', 'reason', 'count'])->all();
$outcome['tried'] = array_sum($tried);
$outcome['tried_in'] = array_keys(array_filter($tried));
$outcome['in_transaction'] = DB::connection()->getPdo()->inTransaction();

echo PHP_EOL . json_encode($outcome, JSON_THROW_ON_ERROR);

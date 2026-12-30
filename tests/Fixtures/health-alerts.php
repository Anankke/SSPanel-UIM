<?php

declare(strict_types=1);

// Prints what the admins get over IM in each case. A process of its own, because it replaces App\Services\IM.

namespace App\Services {
    final class IM
    {
        public static array $sent = [];

        public static function sendHtml(string $to, string $html, int $type, string $end = ''): void
        {
            self::$sent[] = "{$type} {$to} " . implode('', array_column(IM\HtmlReader::read($html . $end), 'text'));
        }
    }
}

namespace {
    use App\Models\Config;
    use App\Models\ScheduledJob;
    use App\Models\User;
    use App\Services\DB;
    use App\Services\Health;
    use App\Services\IM;

    require __DIR__ . '/../bootstrap.php';
    require __DIR__ . '/../../app/predefine.php';

    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    siteSetting('appName', 'Site');
    ScheduledJob::query()->delete();
    (new User())->where('is_admin', 1)->update(['is_admin' => 0]);
    $admin = paymentUser('0');
    $admin->is_admin = 1;
    $admin->contact_method = 1;
    $admin->im_type = 4;
    $admin->im_value = '42';
    $admin->save();

    $cases = [];
    $case = static function (string $name, array $ages, callable ...$steps) use (&$cases): void {
        IM::$sent = [];

        foreach ($ages as $item => $age) {
            Config::set($item, time() - $age);
        }

        foreach ($steps as $step) {
            $step();
        }

        $cases[$name] = IM::$sent;
    };
    $start = Health::cronStarted(...);
    $finish = Health::cronFinished(...);
    $fail = Health::mailFailed(...);
    $job = static fn (int $started, int $succeeded, string $error = ''): Closure => static function () use ($started, $succeeded, $error): void {
        ScheduledJob::query()->updateOrCreate(['name' => 'email_queue'], [
            'started_at_s' => time() - $started,
            'succeeded_at_s' => time() - $succeeded,
            'error' => $error,
        ]);
    };

    $case('first round ever', [], $start);
    $case('healthy', [], $job(300, 290), $start, $finish);
    $case('a job fails for a moment', [], $job(300, 700, 'no room'), $start);
    $case('a job keeps failing', [], $job(300, 2000, 'no room'), $start, $finish, $start);
    $case('stopped', ['last_cron_alert_time' => 9000], $job(7200, 7190), $start, $finish, $start);
    $case('mail fails for a moment', [], $fail, $fail, $fail, $finish);
    $case('mail keeps failing', ['mail_failing_since' => 700], $finish, $finish);
    $case('mail works again', [], Health::mailSent(...), $finish);

    DB::connection()->rollBack();
    echo json_encode($cases, JSON_UNESCAPED_UNICODE);
}

<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('takes a user for inactive only while check-in, login and use are all too long ago', function (int $was, array $days, int $is) {
    foreach (['checkin' => 10, 'login' => 20, 'use' => 30] as $what => $limit) {
        Config::set("detect_inactive_user_{$what}_days", $limit);
    }

    $user = paymentUser('0');
    [$user->last_check_in_time, $user->last_login_time, $user->last_use_time] = array_map(
        static fn (int $ago): int => time() - 86400 * $ago,
        $days
    );
    $user->is_inactive = $was;
    $user->save();

    ob_start();
    Cron::detectInactiveUser();
    ob_end_clean();

    expect(User::find($user->id)->is_inactive)->toBe($is);
})->with([
    'all too long ago' => [0, [11, 21, 31], 1],
    'still all too long ago' => [1, [11, 21, 31], 1],
    'back with a check-in only' => [1, [9, 21, 31], 0],
    'back with a login only' => [1, [11, 19, 31], 0],
    'back with use only' => [1, [11, 21, 29], 0],
]);

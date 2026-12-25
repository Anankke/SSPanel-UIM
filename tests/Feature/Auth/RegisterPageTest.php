<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    $GLOBALS['user'] = null;
    View::$beginTime = microtime(true);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    DB::connection()->rollBack();
});

it('shows the register page within a second for an invite code of 4 KB', function () {
    $seconds = static fn (array $usage): float => $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6;
    $code = str_repeat('<x form=', 512);

    // Processor time, a busy test host does not add to it.
    $start = $seconds(getrusage());
    $response = $this->get('/auth/register?code=' . rawurlencode($code));
    $spent = $seconds(getrusage()) - $start;

    expect($response->getStatusCode())->toBe(200)
        ->and($spent)->toBeLessThan(1.0);
});

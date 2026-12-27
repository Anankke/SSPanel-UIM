<?php

declare(strict_types=1);

use App\Models\DetectBanLog;
use App\Models\DetectLog;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;

beforeEach(function () {
    DB::init();
});

afterEach(function () {
    DetectBanLog::query()->delete();
    DetectLog::query()->delete();
    User::query()->where('email', 'like', 'payment-%')->delete();
});

function raceDetections(User $user, int $count): void
{
    DetectLog::query()->insert(array_fill(0, $count, [
        'user_id' => $user->id,
        'list_id' => 1,
        'node_id' => 1,
        'datetime' => time(),
    ]));
}

it('counts each detection once when several audits overlap', function () {
    $users = array_map(static fn (): User => paymentUser('0'), range(1, 8));

    foreach ($users as $user) {
        raceDetections($user, 9);
    }

    race(array_fill(0, RACERS / 2, ['audit', 0, 0]));

    expect(User::query()->whereIn('id', array_column($users, 'id'))->pluck('all_detect_number')->all())
        ->toBe(array_fill(0, 8, 9))
        ->and(DetectLog::query()->where('status', 0)->count())->toBe(0);
});

it('loses no detection that arrives during an audit', function () {
    $user = paymentUser('0');

    race([
        ...array_fill(0, 7, ['detect', $user->id, 1]),
        ...array_fill(0, RACERS / 2, ['audit', 0, 0]),
    ]);
    ob_start();
    Cron::processAuditBans();
    ob_end_clean();

    expect($user->refresh()->all_detect_number)->toBe(7);
});

it('bans once when nodes report hits during an audit', function () {
    $user = paymentUser('0');

    race([
        ...array_fill(0, 12, ['detect', $user->id, 1]),
        ...array_fill(0, 4, ['audit', 0, 0]),
    ]);

    expect($user->refresh()->account_standing)->toBe('banned_detect')
        ->and(DetectBanLog::query()->where('user_id', $user->id)->pluck('detect_number')->all())->toBe([$user->all_detect_number])
        ->and(DetectLog::query()->where('user_id', $user->id)->where('status', 0)->exists())->toBeFalse();
});

it('bans once when several audits overlap', function () {
    $user = paymentUser('0');
    raceDetections($user, 40);

    race(array_fill(0, RACERS / 2, ['audit', 0, 0]));

    expect($user->refresh()->all_detect_number)->toBe(40)
        ->and($user->account_standing)->toBe('banned_detect')
        ->and(DetectBanLog::query()->where('user_id', $user->id)->pluck('detect_number')->all())->toBe([40]);
});

it('keeps a ban by an administrator while the one by the audit ends', function () {
    $user = paymentUser('0');
    User::query()->where('id', $user->id)->update([
        'account_standing' => 'banned_detect',
        'detect_ban_until' => time() - 1,
        'is_banned' => 1,
        'banned_reason' => 'DetectBan',
    ]);

    race([
        ...array_fill(0, RACERS / 2, ['audit', 0, 0]),
        ...array_fill(0, RACERS / 2, ['ban', $user->id, 'spam']),
    ]);

    expect($user->refresh()->only(['account_standing', 'detect_ban_until', 'is_banned', 'banned_reason']))->toBe([
        'account_standing' => 'banned_manual',
        'detect_ban_until' => 0,
        'is_banned' => 1,
        'banned_reason' => 'spam',
    ]);
});

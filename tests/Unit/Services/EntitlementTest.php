<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Entitlement;
use App\Utils\Tools;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('gives a new account what the settings say', function () {
    foreach (['reg_traffic' => 5, 'reg_class' => 1, 'reg_class_time' => 3, 'reg_ip_limit' => 2, 'reg_speed_limit' => 50] as $item => $value) {
        (new Config())->where('item', $item)->update(['value' => (string) $value]);
    }

    $user = new User();
    Entitlement::register($user);

    expect([$user->transfer_enable, $user->class, $user->node_iplimit, $user->node_speedlimit, $user->u, $user->d])
        ->toBe([Tools::gbToB(5), 1, 2, 50, 0, 0])
        ->and(strtotime($user->class_expire))->toBeBetween(time() + 3 * 86400 - 5, time() + 3 * 86400);
});

it('puts a new account in one of the groups', function (string $groups, array $expected) {
    (new Config())->where('item', 'random_group')->update(['value' => $groups]);
    $got = [];

    for ($i = 0; $i < 60; $i++) {
        $user = new User();
        Entitlement::register($user);
        $got[$user->node_group] = true;
    }

    expect(array_keys($got))->toEqualCanonicalizing($expected);
})->with([
    'none' => ['', [0]],
    'several' => ['10,20', [10, 20]],
]);

it('takes a class away only when it has ended by then', function () {
    $user = paymentUser('0');
    User::where('id', $user->id)->update(['class' => 2, 'class_expire' => date('Y-m-d H:i:s', time() - 60), 'transfer_enable' => 7]);

    expect(Entitlement::ended())->toContain($user->id);

    User::where('id', $user->id)->update(['class_expire' => date('Y-m-d H:i:s', time() + 60)]);

    expect(Entitlement::ended())->not->toContain($user->id)
        ->and(Entitlement::end($user->id, 0))->toBeFalse()
        ->and($user->fresh()->only(['class', 'transfer_enable']))->toBe(['class' => 2, 'transfer_enable' => 7]);
});

it('starts the traffic of a free user over, but not that of a paying one', function (int $class, array $after, int $mails) {
    $user = paymentUser('0');
    User::where('id', $user->id)->update([
        'class' => $class, 'auto_reset_day' => 24, 'auto_reset_bandwidth' => 1.5,
        'u' => 5, 'd' => 6, 'transfer_today' => 7, 'transfer_enable' => 8,
    ]);

    ob_start();
    Cron::resetFreeUserBandwidth(new DateTimeImmutable('2026-12-24 23:55'));
    ob_end_clean();

    expect($user->fresh()->only(['u', 'd', 'transfer_today', 'transfer_enable']))->toBe($after)
        ->and((new EmailQueue())->where('to_email', $user->email)->count())->toBe($mails);
})->with([
    'free' => [0, ['u' => 0, 'd' => 0, 'transfer_today' => 7, 'transfer_enable' => 1610612736], 1],
    'paying' => [1, ['u' => 5, 'd' => 6, 'transfer_today' => 7, 'transfer_enable' => 8], 0],
]);

<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Order;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Purchase\DayTrade;
use App\Services\Purchase\Refused;
use App\Utils\Tools;

function tradeUser(int $class_days, int $reset_days, int $bandwidth, int|float $days_to_reset): User
{
    $user = paymentUser('0');
    $user->class = 1;
    $user->class_expire = date('Y-m-d H:i:s', time() + $class_days * 86400);
    $user->transfer_enable = 0;
    $user->save();
    tradeOrder($user, ['time' => 365, 'reset_days' => $reset_days, 'bandwidth' => $bandwidth], $days_to_reset);

    return $user;
}

function tradeOrder(User $user, array $content, int|float $days_to_reset, int $days_ago = 5): void
{
    (new Order())->create([
        'user_id' => $user->id,
        'product_type' => 'tabp',
        'product_content' => json_encode($content + ['class' => 1, 'class_time' => $content['time']]),
        'status' => 'activated',
        'create_time' => time() - $days_ago * 86400,
        'update_time' => time() - $days_ago * 86400,
        'next_reset_at' => $days_to_reset === 0 ? 0 : (int) (time() + $days_to_reset * 86400),
    ]);
}

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('enable_day_trade', '1');
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('gives traffic for days', function (int $period, int $bandwidth, int $left, int $days, float $gb) {
    $user = tradeUser(1000, $period, $bandwidth, $left);
    $expires = strtotime($user->class_expire);
    $trade = DayTrade::offer($user);
    DayTrade::accept($user->id, $trade->days);
    $user->refresh();

    expect([$trade->days, $trade->gb])->toBe([$days, $gb])
        ->and(strtotime($user->class_expire))->toBe($expires - $days * 86400)
        ->and($user->transfer_enable)->toBe(Tools::gbToB($gb));
})->with([
    'a month with 21 days left' => [30, 500, 21, 23, 245.0],
    'a week that has just begun' => [7, 100, 5, 5, 50.0],
    'a year of 400 GB' => [30, 400, 15, 18, 140.0],
]);

it('refuses what is not worth it or too much', function (int $class_days, int|float $days_to_reset, string $message) {
    $user = tradeUser($class_days, 30, 500, $days_to_reset);

    expect(static fn () => DayTrade::offer($user))->toThrow(Refused::class, $message);
})->with([
    'the class ends sooner' => [10, 21, '等级剩余的天数不够'],
    'the traffic starts over today' => [1000, 0.01, '流量马上就要重置了'],
]);

it('trades only what the user has agreed to', function () {
    $user = tradeUser(1000, 30, 500, 21);

    expect(static fn () => DayTrade::accept($user->id, 22))->toThrow(Refused::class, '刷新页面')
        ->and($user->fresh()->transfer_enable)->toBe(0);
});

it('has nothing to offer without a traffic period, or when the site has it off', function (string $setting, array $orders) {
    $user = paymentUser('0');
    $user->class = 1;
    $user->class_expire = date('Y-m-d H:i:s', time() + 1000 * 86400);
    $user->save();

    foreach ($orders as $order) {
        tradeOrder($user, ...$order);
    }

    Config::set('enable_day_trade', $setting);

    expect(DayTrade::offer($user))->toBeNull();
})->with([
    'no plan' => ['1', []],
    'a plan without periods' => ['1', [[['time' => 30, 'bandwidth' => 500], 0]]],
    'periods of a plan that has been followed by one without' => ['1', [
        [['time' => 30, 'bandwidth' => 500, 'reset_days' => 30], 21, 31],
        [['time' => 30, 'bandwidth' => 500], 0],
    ]],
    'switched off' => ['0', [[['time' => 365, 'bandwidth' => 500, 'reset_days' => 30], 21]]],
]);

it('trades by itself once when the traffic runs low, for who asked for it', function (int $auto, int $enabled, array $traded, int $mails_wanted = 1, int $wants = 1) {
    Config::set('notify_limit_mode', 'per');
    Config::set('notify_limit_value', '20');
    $user = tradeUser(1000, 30, 500, 21);
    $user->transfer_enable = Tools::gbToB(500);
    // Still low after the trade, so that another run could do it again.
    $user->u = Tools::gbToB(740);
    $user->auto_day_trade = $auto;
    $user->remind_traffic = $wants;
    $user->save();
    Config::set('enable_day_trade', (string) $enabled);
    $expires = strtotime($user->class_expire);

    ob_start();
    Cron::sendPaidUserUsageLimitNotification();
    Cron::sendPaidUserUsageLimitNotification();
    ob_end_clean();

    $mails = (new EmailQueue())->where('to_email', $user->email)->pluck('array');
    $user->refresh();

    expect([($expires - strtotime($user->class_expire)) / 86400, $user->transfer_enable])->toEqual([$traded[0], Tools::gbToB($traded[1])])
        ->and($user->traffic_notified)->toBe(1)
        ->and($mails)->toHaveCount($mails_wanted)
        ->and(str_contains($mails->map(static fn (string $mail): string => json_decode($mail)->text)->implode(''), '23 天等级时间换了 245 GB'))->toBe($traded[0] > 0);
})->with([
    'asked for' => [1, 1, [23, 745]],
    'not asked for' => [0, 1, [0, 500]],
    'switched off by the site' => [1, 0, [0, 500]],
    'without reminders' => [0, 1, [0, 500], 0, 0],
    'asked for, without reminders' => [1, 1, [23, 745], 1, 0],
]);

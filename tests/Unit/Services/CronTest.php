<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\InviteCode;
use App\Models\Link;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\User;
use App\Services\Cron;
use App\Services\DB;
use App\Utils\Tools;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
});

afterEach(function () {
    DB::connection()->rollBack();
});

function cronTestUser(): User
{
    $user = new User();
    $user->email = 'cron-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->user_name = 'cron-' . bin2hex(random_bytes(4));
    $user->pass = '';
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = Uuid::uuid4()->toString();
    $user->api_token = bin2hex(random_bytes(16));
    $user->port = random_int(10000, 60000);
    $user->transfer_enable = 0;
    $user->save();

    return $user;
}

function cronTestOrder(int $userId, string $productType, array $content): Order
{
    $order = new Order();
    $order->user_id = $userId;
    $order->product_type = $productType;
    $order->product_content = json_encode($content);
    $order->status = 'pending_activation';
    $order->create_time = time();
    $order->save();

    return $order;
}

it('adds a bandwidth order to the user and marks the order activated', function () {
    $user = cronTestUser();
    User::where('id', $user->id)->update(['transfer_enable' => 1000]);
    $order = cronTestOrder($user->id, 'bandwidth', ['bandwidth' => 2]);

    ob_start();
    Cron::processOrderActivation();
    ob_end_clean();

    expect(User::find($user->id)->transfer_enable)->toBe(1000 + Tools::gbToB(2))
        ->and(Order::find($order->id)->status)->toBe('activated')
        ->and(Order::find($order->id)->update_time)->toBeGreaterThan(time() - 10);
});

it('adds the stored value on top of the current database value', function () {
    $user = cronTestUser();
    $order = cronTestOrder($user->id, 'bandwidth', ['bandwidth' => 1]);
    User::where('id', $user->id)->update(['transfer_enable' => 500]);

    ob_start();
    Cron::processOrderActivation();
    ob_end_clean();

    expect(User::find($user->id)->transfer_enable)->toBe(500 + Tools::gbToB(1))
        ->and(Order::find($order->id)->status)->toBe('activated');
});

it('resets the traffic of the day it is given', function () {
    $users = array_map(static function (int $day): User {
        $user = cronTestUser();
        User::where('id', $user->id)->update(['auto_reset_day' => $day, 'auto_reset_bandwidth' => 1, 'u' => 5]);

        return $user;
    }, [24, 25]);

    ob_start();
    Cron::resetFreeUserBandwidth(new DateTimeImmutable('2026-12-24 23:55'));
    ob_end_clean();

    expect(array_map(static fn (User $user): int => User::find($user->id)->u, $users))->toBe([0, 5]);
});

it('takes the class away when it ends, and the traffic only when it is to be reset', function (int $reset, array $traffic) {
    $user = cronTestUser();
    User::where('id', $user->id)->update([
        'class' => 2,
        'class_expire' => date('Y-m-d H:i:s', time() - 60),
        'transfer_enable' => 1000,
        'u' => 100,
        'd' => 200,
        'transfer_today' => 30,
    ]);
    siteSetting('class_expire_reset_traffic', $reset);

    ob_start();
    Cron::expirePaidUserAccount();
    ob_end_clean();

    expect(User::find($user->id)->only(['class', 'transfer_enable', 'u', 'd', 'transfer_today']))
        ->toBe(['class' => 0, ...$traffic]);
})->with([
    'kept' => [-1, ['transfer_enable' => 1000, 'u' => 100, 'd' => 200, 'transfer_today' => 30]],
    'reset' => [0, ['transfer_enable' => 0, 'u' => 0, 'd' => 0, 'transfer_today' => 0]],
]);

it('tells a paying user once that the traffic runs low, and again after it did not', function () {
    importTestSettings();
    Config::set('notify_limit_mode', 'per');
    Config::set('notify_limit_value', '20');
    $user = cronTestUser();
    $without_traffic = cronTestUser();
    User::whereIn('id', [$user->id, $without_traffic->id])->update(['class' => 1]);
    $mails = [];

    foreach ([79, 81, 81, 10, 90] as $used) {
        User::where('id', $user->id)->update(['transfer_enable' => 100, 'd' => $used]);
        ob_start();
        Cron::sendPaidUserUsageLimitNotification();
        ob_end_clean();
        $mails[] = EmailQueue::where('to_email', $user->email)->count();
    }

    expect($mails)->toBe([0, 1, 1, 1, 2])
        ->and(EmailQueue::where('to_email', $without_traffic->email)->count())->toBe(0);
});

it('takes the links and invitations of inactive users only', function () {
    [$inactive, $active] = [cronTestUser(), cronTestUser()];
    User::where('id', $inactive->id)->update(['is_inactive' => 1]);

    foreach ([$inactive, $active] as $user) {
        Link::query()->insert(['token' => bin2hex(random_bytes(8)), 'userid' => $user->id]);
        InviteCode::query()->insert(['code' => bin2hex(random_bytes(8)), 'user_id' => $user->id]);
    }

    ob_start();
    Cron::removeInactiveUserLinkAndInvite();
    ob_end_clean();
    $ids = [$inactive->id, $active->id];

    expect(Link::whereIn('userid', $ids)->pluck('userid')->all())->toBe([$active->id])
        ->and(InviteCode::whereIn('user_id', $ids)->pluck('user_id')->all())->toBe([$active->id]);
});

it('mails what was paid yesterday, also by a user who is gone', function () {
    importTestSettings();
    $admin = cronTestUser();
    User::where('id', $admin->id)->update(['is_admin' => 1]);
    $payer = cronTestUser();
    $end = new DateTimeImmutable('today');

    foreach ([$payer->id, 4000000] as $user_id) {
        Paylist::query()->insert([
            'userid' => $user_id, 'total' => 5, 'status' => 1, 'tradeno' => bin2hex(random_bytes(8)), 'datetime' => $end->getTimestamp() - 60,
        ]);
    }

    ob_start();
    Cron::sendDailyFinanceMail($end);
    ob_end_clean();
    $text = json_decode(EmailQueue::where('to_email', $admin->email)->value('array'))->text;

    expect($text)->toContain($payer->user_name)->toContain('>4000000<');
});

it('has only a few of the mails in memory at a time', function (int $time, array $array, int $left) {
    importTestSettings();
    EmailQueue::query()->delete();
    DB::connection()->disableQueryLog();

    foreach (range(1, 100) as $number) {
        EmailQueue::query()->insert([
            'to_email' => "{$number}@example.com", 'subject' => 's', 'template' => 'warn.tpl', 'time' => $time,
            'array' => json_encode($array + ['text' => str_repeat('a', 500000)]),
        ]);
    }

    memory_reset_peak_usage();
    $before = memory_get_usage();
    ob_start();
    Cron::processEmailQueue();
    ob_end_clean();

    expect(memory_get_peak_usage() - $before)->toBeLessThan(40000000)
        ->and(EmailQueue::query()->count())->toBe($left);
})->with([
    'to wait' => [time(), ['_retry' => ['tries' => 1, 'due' => time() + 86400, 'failed' => time() + 86400, 'error' => '']], 100],
    'to drop' => [time() - 90000, [], 0],
]);

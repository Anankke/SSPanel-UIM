<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\Order;
use App\Models\User;
use App\Services\Account\ExpiryReminder;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    User::query()->delete();
    EmailQueue::query()->delete();
    Config::set('expire_remind_days', 3);
    $this->now = new DateTimeImmutable('today 11:30');
    $this->ends = function (string $when, array $fields = []): User {
        $user = paymentUser('0');
        $user->fill(['class' => 1, 'class_expire' => $this->now->modify($when)->format('Y-m-d H:i:s'), ...$fields])->save();

        return $user;
    };
    $this->order = function (User $user, array $fields): void {
        $order = new Order();
        $order->fill(['user_id' => $user->id, 'product_type' => 'tabp', 'price' => 1, ...$fields])->save();
    };
    // The addresses that get a mail
    $this->run = function (string $when = 'now'): array {
        ob_start();
        ExpiryReminder::send($when === 'now' ? $this->now : $this->now->modify($when));
        ob_end_clean();
        $to = EmailQueue::query()->orderBy('id')->pluck('to_email')->all();
        EmailQueue::query()->delete();

        return $to;
    };
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('tells those whose class ends within the days', function () {
    $soon = ($this->ends)('+1 hour');
    $later = ($this->ends)('+3 days');
    ($this->ends)('+3 days +1 second');
    ($this->ends)('-1 hour');
    ($this->ends)('+1 day', ['class' => 0]);
    ($this->ends)('+1 day', ['remind_expire' => 0]);

    expect(($this->run)())->toBe([$soon->email, $later->email]);
});

it('says when it ends', function () {
    $user = ($this->ends)('+1 day');
    ob_start();
    ExpiryReminder::send($this->now);
    ob_end_clean();

    expect(EmailQueue::query()->value('array'))->toContain($user->class_expire);
});

it('tells them once for each end', function () {
    $user = ($this->ends)('+2 days');

    expect(($this->run)())->toBe([$user->email])
        ->and(($this->run)('+1 day'))->toBe([]);

    $user->refresh()->fill(['class_expire' => $this->now->modify('+30 hours')->format('Y-m-d H:i:s')])->save();

    expect(($this->run)('+1 day'))->toBe([]);

    $user->refresh()->fill(['class_expire' => $this->now->modify('+32 days')->format('Y-m-d H:i:s')])->save();

    expect(($this->run)('+1 day'))->toBe([])
        ->and(($this->run)('+30 days'))->toBe([$user->email]);
});

it('says nothing to those whose next plan is paid for or renews by itself', function () {
    foreach ([
        ['status' => 'activated', 'auto_renew' => 1],
        ['status' => 'expired', 'auto_renew' => 1],
        ['status' => 'pending_activation'],
    ] as $order) {
        ($this->order)(($this->ends)('+1 day'), $order);
    }

    $told = [];

    foreach ([
        ['status' => 'activated'],
        ['status' => 'pending_payment', 'auto_renew' => 1],
        ['status' => 'cancelled', 'auto_renew' => 1],
        ['status' => 'pending_activation', 'product_type' => 'bandwidth'],
    ] as $order) {
        $user = ($this->ends)('+1 day');
        ($this->order)($user, $order);
        $told[] = $user->email;
    }

    expect(($this->run)())->toBe($told);
});

it('says nothing unless it is turned on', function () {
    Config::set('expire_remind_days', 0);
    ($this->ends)('+1 hour');

    expect(($this->run)())->toBe([]);
});

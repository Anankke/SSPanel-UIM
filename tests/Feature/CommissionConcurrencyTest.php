<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Models\Withdrawal;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    importTestSettings();
    Config::set('withdraw_min', 1);
    $this->user = paymentUser('0');
    $this->user->commission = '100';
    $this->user->save();
});

afterEach(function () {
    foreach ([Withdrawal::class, UserMoneyLog::class, EmailQueue::class] as $model) {
        (new $model())->where('id', '>', 0)->delete();
    }

    (new User())->where('email', 'like', 'payment-%')->delete();
    Config::query()->delete();
});

it('takes one request of a user at a time', function () {
    expect(race(array_fill(0, RACERS, ['withdraw', $this->user->id, 1, 'USDT'])))->toBe(1)
        ->and($this->user->fresh()->commission)->toBe('99.00')
        ->and(Withdrawal::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

it('gives a rejected request back once, or it was paid', function () {
    expect(race([['withdraw', $this->user->id, 40, 'USDT']]))->toBe(1);
    $id = Withdrawal::query()->where('user_id', $this->user->id)->value('id');

    expect(race([...array_fill(0, RACERS / 2, ['reject', $this->user->id, $id]), ...array_fill(0, RACERS / 2, ['pay', $this->user->id, $id])]))->toBe(1)
        ->and($this->user->fresh()->commission)->toBe(Withdrawal::query()->find($id)->status === 'paid' ? '60.00' : '100.00');
});

it('turns commission into balance only while there is some', function () {
    expect(race(array_fill(0, RACERS, ['transfer', $this->user->id, 30])))->toBe(3)
        ->and([$this->user->fresh()->money, $this->user->fresh()->commission])->toBe([90.0, '10.00']);
});

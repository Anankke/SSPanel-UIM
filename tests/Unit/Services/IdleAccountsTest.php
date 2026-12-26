<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Account\IdleAccounts;
use App\Services\DB;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    User::query()->delete();
    EmailQueue::query()->delete();
    Config::set('idle_account_days', 30);
    $this->now = new DateTimeImmutable();
    $this->user = function (array $fields = []): User {
        $user = paymentUser('0');
        $user->fill([
            'last_use_time' => $this->now->getTimestamp() - 86400 * 31,
            'reg_date' => $this->now->modify('-31 days')->format('Y-m-d H:i:s'),
            ...$fields,
        ])->save();

        return $user;
    };
    $this->run = function (): array {
        ob_start();
        IdleAccounts::delete($this->now);
        ob_end_clean();

        return User::query()->orderBy('id')->pluck('id')->all();
    };
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('deletes only accounts that are free, unused and never paid', function () {
    $idle = ($this->user)();
    $never_used = ($this->user)(['last_use_time' => 0]);
    $kept = [
        ($this->user)(['last_use_time' => $this->now->getTimestamp() - 86400 * 29]),
        ($this->user)(['last_use_time' => 0, 'reg_date' => $this->now->modify('-29 days')->format('Y-m-d H:i:s')]),
        ($this->user)(['class' => 1]),
        ($this->user)(['class' => -1]),
        ($this->user)(['money' => '0.02']),
        ($this->user)(['commission' => '0.01']),
        $withdrawing = ($this->user)(),
        ($this->user)(['is_admin' => 1]),
        $topped_up = ($this->user)(),
        $ordered = ($this->user)(),
        $gift = ($this->user)(),
    ];
    $changed_mind = ($this->user)();
    $row = ['amount' => 1, 'method' => '', 'account' => '', 'create_time' => 1];
    Withdrawal::query()->create(['user_id' => $withdrawing->id, ...$row]);
    Withdrawal::query()->create(['user_id' => $idle->id, 'status' => 'paid', ...$row]);
    $row = ['status' => 1, 'total' => 1, 'invoice_id' => 1, 'tradeno' => 'idle', 'gateway' => '', 'datetime' => 1];
    DB::table((new Paylist())->getTable())->insert([
        ['userid' => $topped_up->id, ...$row], ['userid' => $changed_mind->id, ...$row, 'status' => 0, 'tradeno' => 'idle-2'],
    ]);

    foreach ([[$ordered, 'expired'], [$changed_mind, 'cancelled']] as [$user, $status]) {
        $order = new Order();
        $order->user_id = $user->id;
        $order->product_type = 'tabp';
        $order->price = 1;
        $order->status = $status;
        $order->save();
    }

    $card = new GiftCard();
    $card->card = 'idle-card';
    $card->balance = 1;
    $card->create_time = 1;
    $card->status = 1;
    $card->use_time = 1;
    $card->use_user = $gift->id;
    $card->save();

    expect(($this->run)())->toBe(array_column($kept, 'id'))
        ->and(EmailQueue::query()->orderBy('id')->pluck('to_email')->all())
        ->toEqualCanonicalizing([$idle->email, $never_used->email, $changed_mind->email])
        ->and(EmailQueue::query()->value('array'))->toContain('30');
});

it('deletes nothing unless it is turned on', function () {
    Config::set('idle_account_days', 0);
    $user = ($this->user)();

    expect(($this->run)())->toBe([$user->id]);
});

it('takes a hundred a day, those unused for the longest first', function () {
    $recent = ($this->user)();

    for ($i = 0; $i < 100; $i++) {
        ($this->user)(['last_use_time' => $i]);
    }

    expect(IdleAccounts::due($this->now))->toHaveCount(101)
        ->and(($this->run)())->toBe([$recent->id])
        ->and(IdleAccounts::due($this->now))->toBe([$recent->id])
        ->and(($this->run)())->toBe([]);
});

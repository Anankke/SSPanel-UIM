<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\DB;
use App\Services\IM\ImType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;

beforeEach(function () {
    DB::init();
    importTestSettings();
    $this->user = paymentUser('0');
});

afterEach(function () {
    InviteCode::query()->where('user_id', $this->user->id)->delete();
    (new User())->where('email', 'like', 'payment-%')->delete();
    Config::query()->delete();
});

it('makes no more links than a user can have', function () {
    Config::set('invite_code_limit', 3);

    expect(race(array_fill(0, RACERS, ['invite', $this->user->id, 0])))->toBe(3)
        ->and(InviteCode::query()->where('user_id', $this->user->id)->count())->toBe(3);
});

it('makes one first link when the bot is asked several times at once', function () {
    $this->user->im_type = ImType::Telegram->value;
    $this->user->im_value = (string) random_int(1_000_000_000, 2_000_000_000);
    $this->user->save();

    race(array_fill(0, RACERS, ['invite-bot', $this->user->id, 0]));

    expect(InviteCode::query()->where('user_id', $this->user->id)->count())->toBe(1);
});

it('shows the first link that another request has just made while the replica is still without it', function () {
    $code = (new InviteCode())->add($this->user->id);
    $replica = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', DB::connection()->getTablePrefix());
    $replica->getSchemaBuilder()->create('user_invite_code', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->integer('user_id');
        $table->string('note');
    });
    DB::connection()->setReadPdo($replica->getPdo());

    try {
        $codes = InviteCode::allOf($this->user->id)->pluck('code')->all();
    } finally {
        DB::connection()->setReadPdo(null);
    }

    expect($codes)->toBe([$code]);
});

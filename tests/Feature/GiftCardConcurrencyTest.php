<?php

declare(strict_types=1);

use App\Models\GiftCard;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;

beforeEach(function () {
    DB::init();
});

afterEach(function () {
    foreach ([GiftCard::class, UserMoneyLog::class] as $model) {
        (new $model())->where('id', '>', 0)->delete();
    }

    (new User())->where('email', 'like', 'payment-%')->delete();
});

it('redeems a gift card once', function (int $people) {
    $users = array_map(static fn (): User => paymentUser('0'), range(1, $people));
    $card = new GiftCard();
    $card->card = bin2hex(random_bytes(9));
    $card->balance = 30;
    $card->save();

    $redeemed = race(array_map(
        static fn (int $i): array => ['redeem', $users[$i % $people]->id, $card->card],
        range(1, RACERS)
    ));
    $winner = (new User())->find($card->fresh()->use_user);

    expect($redeemed)->toBe(1)
        ->and($winner->money)->toBe(30.0)
        ->and((float) (new User())->whereIn('id', array_column($users, 'id'))->sum('money'))->toBe(30.0)
        ->and((new UserMoneyLog())->where('user_id', $winner->id)->count())->toBe(1);
})->with([1, RACERS]);

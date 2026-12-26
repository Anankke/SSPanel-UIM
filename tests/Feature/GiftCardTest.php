<?php

declare(strict_types=1);

use App\Models\GiftCard;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->as = function (User $user, bool $admin = false): void {
        $user = User::find($user->id);
        $user->isLogin = true;
        $user->is_admin = (int) $admin;
        $GLOBALS['user'] = $user;
    };
    $this->issue = function (string $value): array {
        ($this->as)(paymentUser('0'), true);
        $answer = json_decode((string) $this->post('/admin/giftcard', [
            'card_number' => '2',
            'card_value' => $value,
            'card_length' => '18',
        ])->getBody());

        return array_slice(explode(PHP_EOL, $answer->msg), 1, -1);
    };
    $this->redeem = fn (string $code): array => json_decode(
        (string) $this->post('/user/giftcard', ['giftcard' => $code])->getBody(),
        true
    );
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('adds the balance of a card once, in whatever case it is typed', function () {
    [$code, $other] = ($this->issue)('30');
    $user = paymentUser('5');
    ($this->as)($user);

    expect(($this->redeem)(' ' . strtoupper($code) . "\n"))->toBe(['ret' => 1, 'msg' => '充值成功', 'data' => ['user-balance' => 35]])
        ->and(($this->redeem)($code))->toBe(['ret' => 0, 'msg' => '礼品卡无效'])
        ->and($user->fresh()->money)->toBe(35.0)
        ->and((new UserMoneyLog())->where('user_id', $user->id)->sole()->remark)->toBe('礼品卡充值 ' . $code);

    $card = (new GiftCard())->where('card', $code)->sole();

    expect([$card->status, $card->use_user, $card->use_time > 0])->toBe([1, $user->id, true])
        ->and((new GiftCard())->where('card', $other)->sole()->status)->toBe(0);
});

it('refuses a card that does not exist and any card of a restricted user', function () {
    [$code] = ($this->issue)('30');
    $user = paymentUser('0');
    ($this->as)($user);

    expect(($this->redeem)('')['ret'])->toBe(0)
        ->and(($this->redeem)('no such card')['ret'])->toBe(0);

    User::where('id', $user->id)->update(['is_shadow_banned' => 1]);
    ($this->as)($user);

    expect(($this->redeem)($code))->toBe(['ret' => 0, 'msg' => '礼品卡无效'])
        ->and($user->fresh()->money)->toBe(0.0)
        ->and((new GiftCard())->where('card', $code)->sole()->status)->toBe(0);
});

it('issues no cards without a value', function (string $value) {
    expect(($this->issue)($value))->toBe([])
        ->and((new GiftCard())->count())->toBe(0);
})->with(['', '0', '-1', 'abc']);

it('deletes a card, and says the same when it is gone already', function () {
    [$code] = ($this->issue)('30');
    $id = (new GiftCard())->where('card', $code)->value('id');

    foreach ([1, 2] as $_) {
        expect(json_decode((string) $this->delete('/admin/giftcard/' . $id)->getBody(), true))
            ->toBe(['ret' => 1, 'msg' => '删除成功']);
    }

    expect((new GiftCard())->find($id))->toBeNull();
});

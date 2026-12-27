<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserCoupon;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('asks for the text of a coupon unless all of it is random', function (string $method, int $ret) {
    $before = (new UserCoupon())->count();
    $response = $this->post('/admin/coupon', [
        'code' => '',
        'type' => 'percentage',
        'value' => '10',
        'product_id' => '',
        'use_time' => '-1',
        'total_use_time' => '-1',
        'new_user' => '0',
        'generate_method' => $method,
        'expire_time' => '',
    ]);

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe($ret)
        ->and((new UserCoupon())->count())->toBe($before + $ret);
})->with([
    ['char', 0],
    ['char_random', 0],
    ['random', 1],
]);

it('takes periods and a time to start from', function (string $periods, string $start, string $expire, ?array $kept) {
    $response = $this->post('/admin/coupon', [
        'code' => 'limited', 'type' => 'percentage', 'value' => '10', 'product_id' => '', 'use_time' => '-1', 'total_use_time' => '-1', 'new_user' => '0',
        'generate_method' => 'char', 'periods' => $periods, 'start_time' => $start, 'expire_time' => $expire,
    ]);
    $coupon = UserCoupon::query()->where('code', 'limited')->first();

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe($kept === null ? 0 : 1)
        ->and($coupon === null ? null : [$coupon->periods(), $coupon->startsAt()])->toBe($kept);
})->with([
    ['', '', '', [[], 0]],
    ['365， 730', '4000000000', '4000000001', [[365, 730], 4000000000]],
    ['yearly', '', '', null],
    ['0', '', '', null],
    ['', '4000000001', '4000000001', null],
    ['', 'tomorrow', '', null],
]);

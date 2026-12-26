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

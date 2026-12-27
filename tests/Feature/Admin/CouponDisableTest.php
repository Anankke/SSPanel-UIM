<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\UserCoupon;
use App\Services\DB;

function couponDisableCreate(): int
{
    return (new UserCoupon())->insertGetId([
        'code' => 'disable-' . bin2hex(random_bytes(6)),
        'content' => json_encode(['type' => 'percentage', 'value' => '10']),
        'limit' => json_encode(['product_id' => '', 'use_time' => -1, 'total_use_time' => -1, 'new_user' => 0, 'disabled' => 0]),
        'use_count' => 0,
        'create_time' => time(),
        'expire_time' => 0,
    ]);
}

function couponDisableState(int $id): int
{
    return json_decode((new UserCoupon())->find($id)->limit)->disabled;
}

beforeEach(function () {
    DB::connection()->beginTransaction();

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

it('disables the chosen coupon and no other', function () {
    [$first, $chosen, $last] = [couponDisableCreate(), couponDisableCreate(), couponDisableCreate()];

    $response = $this->post("/admin/coupon/{$chosen}/disable");

    expect(json_decode((string) $response->getBody(), true))->toBe(['ret' => 1, 'msg' => '禁用成功'])
        ->and(couponDisableState($first))->toBe(0)
        ->and(couponDisableState($chosen))->toBe(1)
        ->and(couponDisableState($last))->toBe(0);
});

it('enables a disabled coupon again and keeps its other limits', function () {
    $id = couponDisableCreate();
    $limit = json_decode((new UserCoupon())->find($id)->limit, true);
    $this->post("/admin/coupon/{$id}/disable");

    $response = $this->post("/admin/coupon/{$id}/enable");

    expect(json_decode((string) $response->getBody(), true))->toBe(['ret' => 1, 'msg' => '启用成功'])
        ->and(json_decode((new UserCoupon())->find($id)->limit, true))->toBe($limit);
});

it('says so when the coupon does not exist', function (string $action) {
    $response = $this->post('/admin/coupon/999999999/' . $action);

    expect(json_decode((string) $response->getBody(), true))->toBe(['ret' => 0, 'msg' => '优惠码不存在']);
})->with(['disable', 'enable']);

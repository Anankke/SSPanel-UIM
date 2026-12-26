<?php

declare(strict_types=1);

use App\Models\User;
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

it('says so when the record is gone', function (string $method, string $path) {
    $response = $this->$method('/admin/' . str_replace('{id}', '999999999', $path), ['name' => 'x', 'money_adjust' => '1']);

    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string) $response->getBody(), true))
        ->toBe(['ret' => 0, 'msg' => '记录不存在，可能已经被删除，请刷新页面']);
})->with([
    ['put', 'node/{id}'],
    ['post', 'node/{id}/reset_password'],
    ['post', 'node/{id}/reset_bandwidth'],
    ['post', 'node/{id}/copy'],
    ['delete', 'node/{id}'],
    ['put', 'product/{id}'],
    ['post', 'product/{id}/copy'],
    ['delete', 'product/{id}'],
    ['put', 'user/{id}'],
    ['delete', 'user/{id}'],
    ['delete', 'announcement/{id}'],
    ['delete', 'docs/{id}'],
    ['delete', 'coupon/{id}'],
    ['delete', 'detect/{id}'],
]);

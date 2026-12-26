<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1'] + $_SERVER;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    DB::connection()->rollBack();
});

it('puts a new user into one of the groups of random_group', function (string $setting, array $groups) {
    Config::set('random_group', $setting);
    $address = 'user-create-' . bin2hex(random_bytes(6)) . '@example.com';

    $this->post('/admin/user/create', ['email' => $address, 'password' => '', 'ref_by' => '', 'balance' => '0']);

    expect((new User())->where('email', $address)->first()->node_group)->toBeIn($groups);
})->with([
    'none' => ['', [0]],
    'one' => ['12', [12]],
    'several' => ['10, 20,30', [10, 20, 30]],
]);

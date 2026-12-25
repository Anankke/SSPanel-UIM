<?php

declare(strict_types=1);

use App\Models\SysLog;
use App\Models\User;
use App\Services\DB;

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

it('shortens a system log message by characters', function (string $message, string $shown) {
    (new SysLog())->insert([
        'user_id' => 1,
        'ip' => '192.0.2.77',
        'message' => $message,
        'level' => 200,
        'context' => '[]',
        'channel' => 'admin',
        'datetime' => 1700000000,
    ]);

    $response = $this->post('/admin/syslog/ajax', [
        'draw' => '1',
        'start' => '0',
        'length' => '10',
        'search' => ['value' => '192.0.2.77'],
        'order' => [['column' => '1', 'dir' => 'desc']],
        'columns' => [['data' => 'op'], ['data' => 'id']],
    ]);

    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string) $response->getBody(), true)['syslogs']['data'][0]['message'])->toBe($shown);
})->with([
    '26 Chinese characters' => [str_repeat('日志', 13), str_repeat('日志', 12) . '日...'],
    '25 Chinese characters' => [str_repeat('日志', 12) . '日', str_repeat('日志', 12) . '日'],
    '26 ASCII characters' => ['abcdefghijklmnopqrstuvwxyz', 'abcdefghijklmnopqrstuvwxy...'],
]);

<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    $GLOBALS['user'] = null;
    View::$beginTime = microtime(true);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    DB::connection()->rollBack();
});

it('shows the register page within a second for an invite code of 4 KB', function () {
    $seconds = static fn (array $usage): float => $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6;
    $code = str_repeat('<x form=', 512);

    // Processor time, a busy test host does not add to it.
    $start = $seconds(getrusage());
    $response = $this->get('/auth/register?code=' . rawurlencode($code));
    $spent = $seconds(getrusage()) - $start;

    expect($response->getStatusCode())->toBe(200)
        ->and($spent)->toBeLessThan(1.0);
});

it('says why a registration does not go through', function () {
    siteSetting('reg_mode', 'open');
    $register = fn (string $email, string $name = 'name'): string => json_decode((string) $this->post('/auth/register', [
        'tos' => 'true',
        'name' => $name,
        'email' => $email,
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
    ])->getBody(), true)['msg'];

    expect($register(strtoupper(paymentUser('0')->email)))->toBe('这个邮箱已经注册过，请登录或找回密码')
        ->and($register('not an address'))->toBe('无效的邮箱')
        ->and($register('nobody@example.com', ' '))->toBe('请填写昵称');
});

it('shows the register page for a list of invite codes', function () {
    expect($this->get('/auth/register?code[]=a')->getStatusCode())->toBe(200);
});

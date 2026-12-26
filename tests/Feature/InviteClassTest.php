<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->server = $_SERVER;
    $_SERVER = [...$_SERVER, 'REMOTE_ADDR' => '192.0.2.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'];
    $this->inviter = paymentUser('0');
    $this->inviter->isLogin = true;
    $this->inviter->theme = 'tabler';
    $this->code = (new InviteCode())->add($this->inviter->id);
    $this->register = function (): array {
        $email = 'invited-' . bin2hex(random_bytes(6)) . '@example.com';
        $GLOBALS['user'] = null;
        $response = $this->post('/auth/register', [
            'name' => 'new', 'email' => $email, 'password' => 'long enough', 'confirm_password' => 'long enough',
            'invite_code' => $this->code, 'tos' => 'true',
        ]);

        return [json_decode((string) $response->getBody(), true), User::where('email', $email)->first()?->ref_by];
    };
    $this->page = function (string $theme): string {
        $this->inviter->theme = $theme;
        $GLOBALS['user'] = $this->inviter;

        return (string) $this->get('/user/invite')->getBody();
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->server;
    DB::connection()->rollBack();
});

it('counts every inviter unless the site asks for a class', function () {
    [$answer, $ref_by] = ($this->register)();

    expect($answer['msg'] ?? '')->toBe('')
        ->and($ref_by)->toBe($this->inviter->id)
        ->and(($this->page)('tabler'))->toContain($this->code)
        ->and(($this->page)('material'))->toContain($this->code);
});

it('signs a user up without an inviter whose class is too low, unless codes are required', function () {
    Config::set('invite_min_class', 1);
    expect(($this->register)()[1])->toBe(0);

    Config::set('reg_mode', 'invite');
    [$answer, $ref_by] = ($this->register)();
    expect($answer['msg'])->toBe('邀请人的等级不够，这个邀请码现在不能用')
        ->and($ref_by)->toBeNull();

    $this->inviter->class = 1;
    $this->inviter->save();
    expect(($this->register)()[1])->toBe($this->inviter->id);
});

it('tells users why they cannot invite', function (string $theme) {
    Config::set('invite_min_class', 2);
    $html = ($this->page)($theme);

    expect($html)->toContain('等级达到 2 级才能邀请，你现在是 0 级')->not->toContain($this->code)
        ->and(json_decode((string) $this->post('/user/invite/reset')->getBody(), true)['ret'])->toBe(0)
        ->and(InviteCode::where('user_id', $this->inviter->id)->value('code'))->toBe($this->code);
})->with(['tabler', 'material']);

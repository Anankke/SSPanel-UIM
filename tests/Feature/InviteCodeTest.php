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
    $this->env = $_ENV;
    unset($_ENV['mailUrl'], $_ENV['inviteUrl']);
    $_SERVER = [...$_SERVER, 'REMOTE_ADDR' => '192.0.2.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'];
    $this->user = paymentUser('0');
    $this->user->isLogin = true;
    $GLOBALS['user'] = $this->user;
    $this->page = function (string $theme = 'tabler'): string {
        $this->user->theme = $theme;

        return (string) $this->get('/user/invite')->getBody();
    };
    $this->said = function (string $method, string $path = '', array $body = []): string {
        $response = $this->json($method, '/user/invite/code' . $path, $body);

        return $response->hasHeader('HX-Refresh') ? '' : json_decode((string) $response->getBody(), true)['msg'];
    };
    $this->codes = fn (?User $user = null): array => InviteCode::query()->where('user_id', ($user ?? $this->user)->id)->orderBy('id')->pluck('note', 'code')->all();
    // A code of digits only is a number as a key.
    $this->names = fn (): array => array_map(strval(...), array_keys(($this->codes)()));
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->server;
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('lists the links of a user in the order they were made, each with its note', function (string $theme) {
    ($this->page)($theme);
    expect(($this->said)('POST'))->toBe('')
        ->and(($this->said)('POST', '', ['note' => "  \"><script>alert('x')</script>\n "]))->toBe('')
        ->and(array_values(($this->codes)()))->toBe(['', '', "\"><script>alert('x')</script>"]);

    $page = ($this->page)($theme);
    $at = array_map(static fn (string $code): int|false => strpos($page, 'value="' . $_ENV['baseUrl'] . '/auth/register?code=' . $code . '"'), ($this->names)());

    expect($at)->not->toContain(false)
        ->and($at)->toBe(Illuminate\Support\Arr::sort($at))
        ->and($page)->toContain('&lt;script&gt;alert(&#039;x&#039;)')->toContain('已建 3 条，最多 10 条')->not->toContain('><script>alert(');
})->with(['tabler', 'material']);

it('starts the links with an address of their own if there is one', function (array $env, string $start, string $theme) {
    $_ENV = [...$_ENV, 'baseUrl' => 'https://panel.example', ...$env];
    $page = ($this->page)($theme);
    $link = htmlspecialchars($start . ($this->names)()[0]);

    expect($page)->toContain('value="' . $link . '"')->toContain('data-clipboard-text="' . $link . '"');
})->with([
    'no setting' => [[], 'https://panel.example/auth/register?code='],
    'empty' => [['inviteUrl' => '', 'mailUrl' => 'https://mail.example'], 'https://mail.example/auth/register?code='],
    'both empty' => [['inviteUrl' => '', 'mailUrl' => ''], 'https://panel.example/auth/register?code='],
    'its own' => [['inviteUrl' => 'https://go.example/?from=a&code=', 'mailUrl' => 'https://mail.example'], 'https://go.example/?from=a&code='],
])->with(['tabler', 'material']);

it('gives a page that a site kept from before there were several the whole first link', function () {
    [$first, $second] = [(new InviteCode())->add($this->user->id), (new InviteCode())->add($this->user->id)];
    $theme = 'invite-test';
    $dir = BASE_PATH . '/local/views/' . $theme;
    mkdir($dir . '/user', 0777, true);
    file_put_contents($dir . '/user/invite.tpl', '[{$invite_url}]');

    try {
        $page = ($this->page)($theme);
        Config::set('invite_min_class', 2);
        $refused = ($this->page)($theme);
    } finally {
        unlink($dir . '/user/invite.tpl');
        rmdir($dir . '/user');
        rmdir($dir);
    }

    expect($page)->toBe('[' . $_ENV['baseUrl'] . '/auth/register?code=' . $first . ']')
        ->and($refused)->toBe('[]');
});

it('changes a note, also to none, as long as it is short', function () {
    $code = new InviteCode();
    $name = $code->add($this->user->id, 'old');
    $say = fn (string $note): string => ($this->said)('POST', '/' . $code->id, ['note' => $note]);

    expect($say(str_repeat('备', 33)))->toBe('备注最多 32 个字')
        ->and(($this->codes)())->toBe([$name => 'old'])
        ->and($say(str_repeat('📣', 32)))->toBe('')
        ->and(($this->codes)())->toBe([$name => str_repeat('📣', 32)])
        ->and($say("a\r\nb"))->toBe('')
        ->and(($this->codes)())->toBe([$name => 'a b'])
        ->and($say('a b'))->toBe('')
        ->and($say(''))->toBe('')
        ->and(($this->codes)())->toBe([$name => '']);
});

it('leaves the links of others alone', function () {
    $other = paymentUser('0');
    $code = new InviteCode();
    $name = $code->add($other->id, 'mine');

    foreach (['/' . $code->id, '/999999999', '/99999999999999999999'] as $path) {
        expect(($this->said)('DELETE', $path))->toBe('没有这条链接')
            ->and(($this->said)('POST', $path, ['note' => 'x']))->toBe('没有这条链接');
    }

    expect(($this->codes)($other))->toBe([$name => 'mine']);
});

it('deletes one link, and the last one makes room for a new one', function () {
    [$first, $second] = [new InviteCode(), new InviteCode()];
    [$gone, $kept] = [$first->add($this->user->id), $second->add($this->user->id)];

    expect(($this->said)('DELETE', '/' . $first->id))->toBe('')
        ->and(($this->names)())->toBe([$kept])
        ->and(($this->page)())->toContain($kept)->not->toContain($gone)->toContain('删掉后会自动换一条新的')
        ->and(($this->said)('DELETE', '/' . $second->id))->toBe('')
        ->and(($this->codes)())->toBe([]);

    $page = ($this->page)();

    expect(($this->codes)())->toHaveCount(1)
        ->and($page)->toContain(($this->names)()[0]);
});

it('stops new links at the limit, which leaves the old ones as they are', function (string $theme) {
    Config::set('invite_code_limit', 3);
    ($this->page)($theme);
    expect([($this->said)('POST'), ($this->said)('POST'), ($this->said)('POST')])->toBe(['', '', '最多 3 条，删掉不用的才能再建']);

    Config::set('invite_code_limit', 0);
    $page = ($this->page)($theme);
    $codes = ($this->names)();
    expect($codes)->toHaveCount(3)
        ->and(($this->said)('POST'))->toBe('最多 1 条，删掉不用的才能再建');

    foreach ($codes as $code) {
        expect($page)->toContain($code);
        $GLOBALS['user'] = null;
        $email = 'invited-' . $code . '@example.com';
        $this->post('/auth/register', [
            'name' => 'new', 'email' => $email, 'password' => 'long enough', 'confirm_password' => 'long enough', 'invite_code' => $code, 'tos' => 'true',
        ]);
        expect(User::where('email', $email)->first()?->ref_by)->toBe($this->user->id);
    }
})->with(['tabler', 'material']);

it('keeps the limit when the page of the settings says nothing about it', function (array $sent, string $kept) {
    $this->user->is_admin = 1;
    Config::set('invite_code_limit', 7);
    $form = array_diff_key(Config::getClass('ref'), ['invite_code_limit' => 0]);
    $answer = json_decode((string) $this->post('/admin/setting/ref', [...$form, 'invite_reward_rate' => '0.35', ...$sent])->getBody(), true);

    expect($answer['ret'])->toBe(1)
        ->and((string) Config::obtain('invite_reward_rate'))->toBe('0.35')
        ->and((string) Config::obtain('invite_code_limit'))->toBe($kept);
})->with([
    'no field' => [[], '7'],
    'an empty one' => [['invite_code_limit' => ''], '7'],
    'another limit' => [['invite_code_limit' => '5'], '5'],
]);

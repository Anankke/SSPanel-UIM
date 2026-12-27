<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Auth\Cookie;
use App\Services\View;
use App\Utils\Hash;

const USER_UPDATE_EMAIL_PATTERN = 'userupdate%@example.invalid';

function userUpdateCreateUser(): User
{
    $suffix = bin2hex(random_bytes(6));
    $user = new User();
    $user->email = "userupdate{$suffix}@example.invalid";
    $user->user_name = "userupdate{$suffix}";
    $user->pass = password_hash('password', PASSWORD_DEFAULT);
    $user->api_token = bin2hex(random_bytes(32));
    $user->port = random_int(20000, 60000);
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = \Ramsey\Uuid\Uuid::uuid4()->toString();
    $user->method = 'aes-256-gcm';
    $user->transfer_enable = 1099511627776;
    $user->u = 0;
    $user->d = 0;
    $user->node_iplimit = 0;
    $user->node_speedlimit = 0;
    $user->node_group = 0;
    $user->class = 0;
    $user->is_banned = 0;
    $user->class_expire = date('Y-m-d H:i:s', strtotime('+1 year'));
    $user->save();

    return $user;
}

/**
 * The payload the admin edit page sends: every field of the form as a string, checkboxes as "true" or "false".
 */
function userUpdatePayload(User $user, array $overrides = []): array
{
    return array_merge([
        'email' => $user->email,
        'user_name' => $user->user_name,
        'pass' => '',
        'money_adjust' => '',
        'money_remark' => '',
        'ref_by' => '0',
        'port' => (string) $user->port,
        'method' => 'aes-256-gcm',
        'transfer_enable' => '1TB',
        'node_group' => '0',
        'class' => '0',
        'class_expire' => date('Y-m-d H:i:s', strtotime('+1 year')),
        'auto_reset_day' => '0',
        'auto_reset_bandwidth' => '0',
        'node_speedlimit' => '0',
        'node_iplimit' => '0',
        'locale' => 'zh-CN',
        'banned_reason' => '',
        'remark' => '',
        'is_admin' => 'false',
        'is_shadow_banned' => 'false',
        'is_banned' => 'false',
    ], $overrides);
}

beforeEach(function () {
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;

    $this->targetUser = userUpdateCreateUser();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    (new User())->where('email', 'like', USER_UPDATE_EMAIL_PATTERN)->delete();
});

describe('admin user update', function () {
    it('saves the edit form of a user', function () {
        $remark = 'remark-' . bin2hex(random_bytes(4));

        $response = $this->put(
            '/admin/user/' . $this->targetUser->id,
            userUpdatePayload($this->targetUser, ['remark' => $remark])
        );
        $body = json_decode((string) $response->getBody(), true);

        expect($response->getStatusCode())->toBe(200)
            ->and($body['ret'] ?? null)->toBe(1);

        $this->targetUser->refresh();

        expect($this->targetUser->remark)->toBe($remark);
    });

    it('stores the address in lower case and leaves the user logged in', function () {
        $address = $this->targetUser->email;
        $this->targetUser->email = strtoupper($address);
        $this->targetUser->save();
        $expires = time() + 3600;
        $cookies = $_COOKIE;
        $env = $_ENV;
        siteSetting('enable_login_bind_ip', false);
        siteSetting('enable_login_bind_device', false);
        $_COOKIE = [
            'uid' => (string) $this->targetUser->id,
            'email' => strtoupper($address),
            'key' => Hash::cookieHash($this->targetUser->pass, $this->targetUser->id, $expires),
            'ip' => '',
            'device' => '',
            'expire_in' => (string) $expires,
        ];

        try {
            $this->put('/admin/user/' . $this->targetUser->id, userUpdatePayload($this->targetUser));
            $user = (new Cookie())->getUser();
        } finally {
            $_COOKIE = $cookies;
            $_ENV = $env;
        }

        expect($user->email)->toBe($address)
            ->and($user->isLogin)->toBeTrue();
    });

    it('writes only the fields that were sent', function () {
        $opened = $this->targetUser->refresh();
        User::where('id', $opened->id)->update([
            'transfer_enable' => 123456789012,
            'class' => 3,
            'class_expire' => '2099-01-02 03:04:05',
            'account_standing' => 'banned_detect',
            'detect_ban_until' => 4000000000,
            'is_banned' => 1,
            'banned_reason' => 'DetectBan',
        ]);
        $before = User::find($opened->id)->getAttributes();

        $response = $this->put('/admin/user/' . $opened->id, ['remark' => 'vip']);

        expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(1)
            ->and(User::find($opened->id)->getAttributes())->toEqual(['remark' => 'vip'] + $before);
    });

    it('converts the traffic and the switches that were sent', function () {
        $this->put('/admin/user/' . $this->targetUser->id, ['transfer_enable' => '2GB', 'is_banned' => 'true', 'is_admin' => 'false']);
        $user = User::find($this->targetUser->id);

        expect($user->transfer_enable)->toBe(2147483648)
            ->and($user->account_standing)->toBe('banned_manual')
            ->and($user->is_banned)->toBe(1)
            ->and($user->is_admin)->toBe(0);
    });

    it('leaves a ban by the audit as it is when the whole form is sent back', function () {
        $ban = [
            'account_standing' => 'banned_detect',
            'detect_ban_until' => 4000000000,
            'is_banned' => 1,
            'banned_reason' => 'DetectBan',
        ];
        User::where('id', $this->targetUser->id)->update($ban);

        $this->put('/admin/user/' . $this->targetUser->id, userUpdatePayload($this->targetUser, [
            'remark' => 'vip',
            'is_banned' => 'true',
            'banned_reason' => 'DetectBan',
        ]));
        $user = User::find($this->targetUser->id);

        expect($user->remark)->toBe('vip')
            ->and($user->only(array_keys($ban)))->toBe($ban);
    });

    it('bans, tells the reason and lifts the ban', function () {
        $save = function (array $fields): array {
            $this->put('/admin/user/' . $this->targetUser->id, $fields);
            $user = User::find($this->targetUser->id);

            return [$user->account_standing, $user->banned_reason, $user->is_shadow_banned];
        };

        expect($save(['is_banned' => 'true', 'banned_reason' => 'spam']))->toBe(['banned_manual', 'spam', 0])
            ->and($save(['banned_reason' => 'fraud', 'is_shadow_banned' => 'true']))->toBe(['banned_manual', 'fraud', 1])
            ->and($save(['is_banned' => 'false']))->toBe(['active', 'fraud', 1])
            ->and($save(['is_banned' => 'false', 'banned_reason' => '', 'is_shadow_banned' => 'false']))->toBe(['active', '', 0]);
    });

    it('changes nothing when the reason or the amount is refused', function () {
        $before = User::find($this->targetUser->id)->getAttributes();

        $response = $this->put('/admin/user/' . $this->targetUser->id, [
            'is_banned' => 'true',
            'banned_reason' => 'DetectBan',
            'money_adjust' => '5',
            'remark' => 'vip',
        ]);
        $body = json_decode((string) $response->getBody(), true);

        expect($body['ret'])->toBe(0)
            ->and($body['msg'])->toContain('DetectBan')
            ->and(User::find($this->targetUser->id)->getAttributes())->toEqual($before);

        $response = $this->put('/admin/user/' . $this->targetUser->id, ['is_banned' => 'true', 'money_adjust' => 'five']);

        expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(0)
            ->and(User::find($this->targetUser->id)->getAttributes())->toEqual($before);
    });

    it('tells which field is wrong and changes nothing', function (string $field, string $value, string $message) {
        $before = User::find($this->targetUser->id)->getAttributes();

        $response = $this->put('/admin/user/' . $this->targetUser->id, [
            $field => $value,
            'is_banned' => 'true',
            'money_adjust' => '5',
            'pass' => 'a new password',
        ]);

        expect(json_decode((string) $response->getBody(), true))->toBe(['ret' => 0, 'msg' => $message])
            ->and(User::find($this->targetUser->id)->getAttributes())->toEqual($before);
    })->with([
        ['class_expire', 'next year', '等级过期时间要写成 2026-12-31 23:59:59 这样'],
        ['class_expire', '2031-02-30', '等级过期时间要写成 2026-12-31 23:59:59 这样'],
        ['class_expire', '31-02-03', '等级过期时间要写成 2026-12-31 23:59:59 这样'],
        ['class_expire', '', '等级过期时间要写成 2026-12-31 23:59:59 这样'],
        ['transfer_enable', '100', '流量限制要写成数字加单位，比如 100GB'],
        ['class', 'vip', '账户等级要填整数'],
        ['class', '99999', '账户等级要在 -32768 到 32767 之间'],
        ['node_speedlimit', '1.5', '速度限制要填整数'],
        ['node_iplimit', '-1', '同时连接 IP 限制要在 0 到 65535 之间'],
        ['auto_reset_bandwidth', '', '重置的免费流量要填数字'],
    ]);

    it('refuses the address of another user and changes nothing', function () {
        $before = User::find($this->targetUser->id)->getAttributes();
        $taken = userUpdateCreateUser()->email;

        $response = $this->put('/admin/user/' . $this->targetUser->id, ['email' => ' ' . strtoupper($taken), 'money_adjust' => '5']);

        expect(User::find($this->targetUser->id)->getAttributes())->toEqual($before)
            ->and(json_decode((string) $response->getBody(), true))->toBe(['ret' => 0, 'msg' => '邮箱已存在'])
            ->and(json_decode((string) $this->put('/admin/user/' . $this->targetUser->id, ['email' => $this->targetUser->email])->getBody(), true)['ret'])
            ->toBe(1);
    });

    it('takes a date without the time of day', function (string $typed, string $saved) {
        $this->put('/admin/user/' . $this->targetUser->id, ['class_expire' => $typed]);

        expect(User::find($this->targetUser->id)->class_expire)->toBe($saved);
    })->with([
        ['2031-02-03 04:05:06', '2031-02-03 04:05:06'],
        ['2031/2/3 04:05', '2031-02-03 04:05:00'],
        [' 2031-02-03', '2031-02-03 00:00:00'],
    ]);

    it('lists who is banned', function () {
        $listed = fn (): string => array_column(
            json_decode((string) $this->post('/admin/user/ajax', [
                'start' => '0',
                'length' => '10',
                'search' => ['value' => (string) $this->targetUser->id],
            ])->getBody(), true)['users']['data'],
            'is_banned',
            'id'
        )[$this->targetUser->id];

        expect($listed())->toBe('否');

        User::where('id', $this->targetUser->id)->update(['account_standing' => 'banned_detect']);

        expect($listed())->toBe('是');
    });

    it('shows the remark and the reason of a ban on the edit page', function () {
        View::$beginTime = microtime(true);
        $GLOBALS['user']->theme = 'tabler';
        $GLOBALS['user']->email = 'admin@example.com';
        $this->targetUser->remark = 'paid by bank';
        $this->targetUser->banned_reason = 'too many devices';
        $this->targetUser->account_standing = 'banned_manual';
        $this->targetUser->save();
        $page = (string) $this->get('/admin/user/' . $this->targetUser->id . '/edit')->getBody();

        expect($page)->toMatch('~<textarea[^>]*id="remark"[^>]*>paid by bank</textarea>~')
            ->and($page)->toMatch('~<textarea[^>]*id="banned_reason"[^>]*>too many devices</textarea>~')
            ->and($page)->toMatch('~<input id="is_banned"[^>]*checked=""~');
    });
});

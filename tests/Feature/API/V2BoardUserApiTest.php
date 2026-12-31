<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\Config;
use App\Models\Docs;
use App\Models\GiftCard;
use App\Models\HourlyUsage;
use App\Models\InviteCode;
use App\Models\Link;
use App\Models\MFADevice;
use App\Models\Node;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\AccountStanding;
use App\Services\Cache;
use App\Services\DB;
use App\Services\MFA\WebAuthn;
use App\Services\Subscribe\Links;
use App\Utils\Hash;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\MailLab;
use Tests\Fixtures\SoftwareSecurityKey;

const V2BOARD_PASSWORD = 'correct horse battery';
const V2BOARD_EXPIRED = '未登录或登陆已过期';

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();

    foreach ([
        'enable_v2board_api' => 1,
        'enable_rate_limit' => 0,
        'mail_ticket' => 0,
        'email_request_ip_limit' => 1000,
    ] as $item => $value) {
        Config::set($item, $value);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousServer = $_SERVER;
    $GLOBALS['user'] = null;
    $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'test.example.com', 'HTTP_USER_AGENT' => 'pest'] + $_SERVER;

    $user = paymentUser('12.34');
    $user->pass = quickPasswordHash(V2BOARD_PASSWORD);
    $user->reg_date = '2026-01-02 03:04:05';
    $user->save();
    $this->user = User::find($user->id);

    $this->call = function (string $method, string $path, array $body = [], ?string $token = null): ResponseInterface {
        $headers = ['Authorization' => $token ?? $this->user->fresh()->api_token];

        return $method === 'GET' ? $this->get('/api/v1' . $path, $headers) : $this->post('/api/v1' . $path, $body, $headers);
    };
    $this->answer = fn (string $method, string $path, array $body = [], ?string $token = null): array => json_decode(
        (string) ($this->call)($method, $path, $body, $token)->getBody(),
        true
    );
    $this->subscriber = function (): void {
        $this->user->class = 2;
        $this->user->class_expire = '2099-01-02 03:04:05';
        $this->user->transfer_enable = 10737418240;
        $this->user->u = 1;
        $this->user->d = 2;
        $this->user->save();
    };
    $this->node = function (int $sort, array $config, string $name): Node {
        $node = new Node();
        $node->name = $name;
        $node->type = 1;
        $node->server = 'node.example.com';
        $node->custom_config = json_encode($config);
        $node->sort = $sort;
        $node->password = bin2hex(random_bytes(8));
        $node->node_heartbeat = time();
        $node->save();

        return $node;
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $_SERVER = $this->previousServer;
    DB::connection()->rollBack();
});

function v2boardAddress(): string
{
    return 'v2board-' . bin2hex(random_bytes(6)) . '@example.com';
}

describe('access', function () {
    it('is not there until the site turns it on', function () {
        Config::set('enable_v2board_api', 0);

        expect(($this->call)('GET', '/guest/comm/config')->getStatusCode())->toBe(404)
            ->and(($this->call)('GET', '/user/info')->getStatusCode())->toBe(404);
    });

    it('lets pages of other origins in, and lets them read refusals', function () {
        $preflight = $this->app->handle($this->createRequest('OPTIONS', '/api/v1/user/info')
            ->withHeader('Access-Control-Request-Headers', 'authorization,content-type'));

        expect($preflight->getStatusCode())->toBe(204)
            ->and($preflight->getHeaderLine('Access-Control-Allow-Headers'))->toBe('authorization,content-type');

        foreach (['/user/info' => 200, '/user/ticket/fetch?id=0' => 400, '/user/nothing' => 404] as $path => $status) {
            $response = ($this->call)('GET', $path);

            expect($response->getStatusCode())->toBe($status)
                ->and($response->getHeaderLine('Access-Control-Allow-Origin'))->toBe('*')
                ->and($response->hasHeader('Access-Control-Allow-Credentials'))->toBeFalse();
        }
    });

    it('takes the token of a login with or without Bearer, and nothing else', function () {
        $token = $this->user->api_token;
        $link = new Link();
        $link->userid = $this->user->id;
        $link->token = bin2hex(random_bytes(8));
        $link->save();
        $this->user->isLogin = true;
        $GLOBALS['user'] = $this->user;

        expect(($this->call)('GET', '/user/info', [], $token)->getStatusCode())->toBe(200)
            ->and(($this->call)('GET', '/user/info', [], 'Bearer ' . $token)->getStatusCode())->toBe(200);

        foreach (['', 'Bearer ', 'unknown', strtoupper($token), $link->token] as $other) {
            $response = ($this->call)('GET', '/user/checkLogin', [], $other);

            expect($response->getStatusCode())->toBe(403)
                ->and(json_decode((string) $response->getBody(), true)['message'])->toBe(V2BOARD_EXPIRED);
        }

        AccountStanding::ban($this->user->id, 'x');

        expect(($this->call)('GET', '/user/info', [], $token)->getStatusCode())->toBe(403);
    });
});

describe('login', function () {
    beforeEach(function () {
        $this->login = fn (array $change = []): array => ($this->answer)('POST', '/passport/auth/login', $change + [
            'email' => $this->user->email,
            'password' => V2BOARD_PASSWORD,
        ], '');
    });

    it('answers with the token to use', function () {
        $token = $this->user->api_token;

        expect(($this->login)())->toBe([
            'status' => 'success',
            'message' => '操作成功',
            'data' => ['token' => $token, 'auth_data' => $token, 'is_admin' => 0],
        ]);
    });

    it('takes a form as well as JSON', function () {
        $request = $this->createRequest('POST', '/api/v1/passport/auth/login')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody(Utils::streamFor(http_build_query([
                'email' => $this->user->email,
                'password' => V2BOARD_PASSWORD,
            ])));

        expect($this->app->handle($request)->getStatusCode())->toBe(200);
    });

    it('refuses with a message', function (Closure $given, array $change, string $message) {
        $given($this->user);
        $response = ($this->call)('POST', '/passport/auth/login', $change + [
            'email' => $this->user->email,
            'password' => V2BOARD_PASSWORD,
        ], '');

        expect($response->getStatusCode())->toBe(400)
            ->and(json_decode((string) $response->getBody(), true))
            ->toMatchArray(['status' => 'fail', 'data' => null])
            ->and(json_decode((string) $response->getBody(), true)['message'])->toStartWith($message);
    })->with([
        'wrong password' => [static fn () => null, ['password' => 'wrong'], '邮箱或者密码错误'],
        'unknown address' => [static fn () => null, ['email' => 'nobody@example.com'], '邮箱或者密码错误'],
        'no password' => [static fn () => null, ['password' => null], '邮箱或者密码错误'],
        'a list for a password' => [static fn () => null, ['password' => ['a']], '邮箱或者密码错误'],
        'banned' => [static fn (User $user) => AccountStanding::ban($user->id, 'x'), [], '账号已被封禁：x'],
        'banned by the audit' => [static fn (User $user) => $user->update([
            'account_standing' => 'banned_detect',
            'banned_reason' => 'DetectBan',
        ]), [], '账号已被封禁：触发审计规则'],
        'authenticator app' => [static function (User $user): void {
            $device = new MFADevice();
            $device->userid = $user->id;
            $device->name = 'totp';
            $device->body = '{}';
            $device->type = 'totp';
            $device->created_at = date('Y-m-d H:i:s');
            $device->save();
        }, [], '此账号开启了二步认证，请到网页登录：https://test.example.com'],
        'passkey' => [static function (User $user): void {
            $options = WebAuthn::registerRequest($user, 'passkey');
            WebAuthn::registerHandle($user, 'passkey', (new SoftwareSecurityKey())->register($options, 'https://test.example.com', 'key'));
        }, [], '此账号开启了二步认证，请到网页登录：https://test.example.com'],
    ]);

    it('limits the tries of an address over all accounts, and of an account over all addresses', function () {
        Config::set('enable_rate_limit', 1);
        $limited = function (Closure $try): int {
            for ($count = 0; $count < 40; $count++) {
                if ($try($count)['message'] === '登录过于频繁，请十分钟后再试') {
                    return $count;
                }
            }

            return $count;
        };
        $address = static fn (): string => long2ip(random_int(16777216, 3000000000));
        $_SERVER['REMOTE_ADDR'] = $address();

        expect($limited(fn (): array => ($this->login)(['email' => v2boardAddress()])))->toBe(30)
            ->and($limited(function () use ($address): array {
                $_SERVER['REMOTE_ADDR'] = $address();

                return ($this->login)(['password' => 'wrong']);
            }))->toBe(30);
    });
});

describe('registration', function () {
    beforeEach(function () {
        $this->register = fn (array $body): array => ($this->answer)('POST', '/passport/auth/register', $body + [
            'password' => V2BOARD_PASSWORD,
        ], '');
    });

    it('makes a user who is logged in and belongs to the inviter', function () {
        $code = (new InviteCode())->add($this->user->id);
        $address = v2boardAddress();
        $answer = ($this->register)(['email' => strtoupper($address), 'invite_code' => strtoupper($code)]);
        $user = User::query()->where('email', $address)->first();

        expect($user->ref_by)->toBe($this->user->id)
            ->and($answer['data']['auth_data'])->toBe($user->api_token)
            ->and(($this->call)('GET', '/user/info', [], $answer['data']['auth_data'])->getStatusCode())->toBe(200);
    });

    it('has no code for a user whose class is too low to invite', function () {
        (new InviteCode())->add($this->user->id);
        $codes = fn (): array => json_decode((string) ($this->call)('GET', '/user/invite/fetch')->getBody(), true)['data']['codes'];
        expect($codes())->toHaveCount(1);

        Config::set('invite_min_class', $this->user->class + 1);
        expect($codes())->toBe([])
            ->and(json_decode((string) ($this->call)('GET', '/user/invite/save')->getBody(), true)['message'])->toContain('级才能邀请');
    });

    it('keeps to the settings of the site', function (array $settings, array $body, string $message) {
        foreach ($settings as $item => $value) {
            Config::set($item, $value);
        }

        $address = v2boardAddress();

        expect(($this->register)($body + ['email' => $address])['message'])->toBe($message)
            ->and(User::query()->where('email', $address)->exists())->toBeFalse();
    })->with([
        [['reg_mode' => 'close'], [], '未开放注册。'],
        [['reg_mode' => 'invite'], [], '邀请码不能为空'],
        [[], ['invite_code' => 'unknown'], '邀请码无效'],
        [[], ['password' => 'short'], '密码请大于8位'],
        [['reg_email_verify' => 1], ['email_code' => 'unknown'], '你的邮箱验证码不正确'],
    ]);

    it('tells clients what the site asks for', function () {
        Config::set('reg_mode', 'invite');
        Config::set('reg_email_verify', 1);
        Config::set('site_logo', '');

        expect(($this->answer)('GET', '/guest/comm/config', [], '')['data'])->toMatchArray([
            'is_email_verify' => 1,
            'is_invite_force' => 1,
            'is_recaptcha' => 0,
            'email_whitelist_suffix' => 0,
            'logo' => null,
        ]);
    });

    it('says where the logo is', function (string $set, string $said) {
        Config::set('site_logo', $set);

        expect(($this->answer)('GET', '/guest/comm/config', [], '')['data']['logo'])->toBe(str_replace('{site}', $_ENV['baseUrl'], $said));
    })->with([
        ['/local/logo.png', '{site}/local/logo.png'],
        ['https://cdn.example.com/logo.png', 'https://cdn.example.com/logo.png'],
    ]);
});

describe('codes by mail', function () {
    beforeEach(function () {
        $this->lab = new MailLab();

        foreach (MailLab::job('smtp', $this->lab->serve(['type' => 'smtp']))['config'] as $item => $value) {
            Config::set($item, $value);
        }

        $this->send = fn (string $address, array $more = []): array => ($this->answer)(
            'POST',
            '/passport/comm/sendEmailVerify',
            ['email' => $address] + $more,
            ''
        );
        $this->reset = fn (string $address, string $code, string $password = 'a new password'): array => ($this->answer)(
            'POST',
            '/passport/auth/forget',
            ['email' => $address, 'email_code' => $code, 'password' => $password],
            ''
        );
        $this->sent = fn (): string|false => (new Cache())->initRedis()->get('password_reset_code:' . $this->user->id);
    });

    afterEach(function () {
        $this->lab->close();
    });

    it('registers the address that the code was sent to', function () {
        Config::set('reg_email_verify', 1);
        $address = v2boardAddress();

        expect(($this->send)($address)['data'])->toBeTrue()
            ->and(($this->answer)('POST', '/passport/auth/register', [
                'email' => $address,
                'password' => V2BOARD_PASSWORD,
                'email_code' => (new Cache())->initRedis()->get('email_verify:' . $address),
            ], '')['status'])->toBe('success');
    });

    it('sets a new password once and ends the logins there are', function (array $purpose) {
        ($this->send)($this->user->email, $purpose);
        $code = ($this->sent)();

        expect(($this->reset)($this->user->email, 'wrong')['status'])->toBe('fail')
            ->and(($this->reset)($this->user->email, $code, 'short')['status'])->toBe('fail')
            ->and(($this->reset)(v2boardAddress(), $code)['status'])->toBe('fail')
            ->and(($this->reset)($this->user->email, $code)['status'])->toBe('success')
            ->and(($this->reset)($this->user->email, $code)['status'])->toBe('fail');

        $after = $this->user->fresh();

        expect(Hash::checkPassword($after->pass, 'a new password'))->toBeTrue()
            ->and(($this->call)('GET', '/user/info', [], $this->user->api_token)->getStatusCode())->toBe(403)
            ->and(($this->call)('GET', '/user/info', [], $after->api_token)->getStatusCode())->toBe(200);
    })->with([[[]], [['isforget' => 1]], [['isforget' => '1']]]);

    it('does not tell whether an address has an account', function (int $verify, array $purpose) {
        Config::set('reg_email_verify', $verify);

        expect(($this->send)(v2boardAddress(), $purpose))->toBe(($this->send)($this->user->email, $purpose));
    })->with([0, 1])->with([[[]], [['isforget' => 1]]]);

    it('says so when the site sends no mail', function () {
        Config::set('email_driver', 'none');

        expect(($this->send)($this->user->email))->toBe(($this->send)(v2boardAddress()))
            ->and(($this->send)($this->user->email)['message'])->toBe('站点没有配置发信，请联系网站管理员');
    });

    it('limits the tries for a code', function () {
        ($this->send)($this->user->email);
        $code = ($this->sent)();

        for ($try = 0; $try < 10; $try++) {
            ($this->reset)($this->user->email, 'wrong');
        }

        expect(($this->reset)($this->user->email, $code)['message'])->toBe('验证码错误次数过多，请稍后再试')
            ->and($this->user->fresh()->pass)->toBe($this->user->pass);
    });
});

describe('account', function () {
    it('gives money in cents and numbers as numbers', function () {
        ($this->subscriber)();

        expect(($this->answer)('GET', '/user/info')['data'])->toMatchArray([
            'email' => $this->user->email,
            'transfer_enable' => 10737418240,
            'u' => 1,
            'd' => 2,
            'device_limit' => null,
            'created_at' => strtotime('2026-01-02 03:04:05'),
            'expired_at' => strtotime('2099-01-02 03:04:05'),
            'balance' => 1234,
            'commission_balance' => 0,
            'uuid' => $this->user->uuid,
        ]);
    });

    it('names the plan that was started last', function () {
        ($this->subscriber)();

        foreach ([['Old', 'activated', 100], ['Current', 'activated', 300], ['Waiting', 'pending_activation', 400]] as $id => $row) {
            $order = new Order();
            $order->user_id = $this->user->id;
            $order->product_id = 70 + $id;
            $order->product_type = 'tabp';
            $order->product_name = $row[0];
            $order->product_content = json_encode(['time' => 30, 'bandwidth' => 10, 'class' => 2, 'class_time' => 30, 'reset_days' => 30]);
            $order->status = $row[1];
            $order->update_time = $row[2];
            $order->next_reset_at = $row[0] === 'Current' ? time() + 86400 * 3 - 60 : 0;
            $order->save();
        }

        $data = ($this->answer)('GET', '/user/getSubscribe')['data'];

        expect($data)->toMatchArray(['plan_id' => 71, 'u' => 1, 'd' => 2, 'reset_day' => 3])
            ->and($data['plan'])->toMatchArray(['id' => 71, 'name' => 'Current', 'transfer_enable' => 10]);

        $this->user->update(['class_expire' => date('Y-m-d H:i:s', time() + 86400)]);

        expect(($this->answer)('GET', '/user/getSubscribe')['data'])->toMatchArray(['plan_id' => 71, 'reset_day' => null, 'next_reset_at' => null]);
    });

    it('tells a user without a plan from one whose class was set by hand', function () {
        expect(($this->answer)('GET', '/user/getSubscribe')['data'])
            ->toMatchArray(['plan_id' => null, 'plan' => null, 'expired_at' => null]);

        ($this->subscriber)();
        $data = ($this->answer)('GET', '/user/getSubscribe')['data'];

        expect($data['plan_id'])->not->toBeNull()->not->toBe(0)
            ->and($data['plan']['name'])->toBe('等级 2');
    });

    it('replaces the subscription link and what nodes know the user by', function () {
        $before = ($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'];
        $after = ($this->answer)('GET', '/user/resetSecurity')['data'];

        expect($after)->not->toBe($before)
            ->toBe(($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'])
            ->and($this->user->fresh()->uuid)->not->toBe($this->user->uuid);
    });

    it('changes the password and ends the logins there are', function () {
        $change = fn (string $old, string $new): string => ($this->answer)('POST', '/user/changePassword', [
            'old_password' => $old,
            'new_password' => $new,
        ])['message'];

        expect($change('wrong', 'a new password'))->toBe('旧密码错误')
            ->and($change(V2BOARD_PASSWORD, 'short'))->toBe('密码太短啦')
            ->and($change(V2BOARD_PASSWORD, 'a new password'))->toBe('操作成功')
            ->and(($this->call)('GET', '/user/info', [], $this->user->api_token)->getStatusCode())->toBe(403);
    });

    it('counts unpaid orders, open tickets and invited users', function () {
        paymentInvoice($this->user, '1.00');

        foreach (['open_wait_admin', 'closed'] as $status) {
            $ticket = new Ticket();
            $ticket->userid = $this->user->id;
            $ticket->status = $status;
            $ticket->save();
        }

        paymentUser('0')->update(['ref_by' => $this->user->id]);

        expect(($this->answer)('GET', '/user/getStat')['data'])->toBe([1, 1, 1]);
    });

    it('sums the traffic of a day', function () {
        Config::set('traffic_log', 1);
        $usage = new HourlyUsage();
        $usage->user_id = $this->user->id;
        $usage->date = '2026-12-01';
        $usage->usage = '[1,2,3]';
        $usage->save();

        expect(($this->answer)('GET', '/user/stat/getTrafficLog')['data'])->toBe([
            ['u' => 0, 'd' => 6, 'record_at' => strtotime('2026-12-01'), 'server_rate' => 1],
        ]);
    });

    it('redeems a gift card once', function () {
        $card = new GiftCard();
        $card->card = 'v2board' . bin2hex(random_bytes(4));
        $card->balance = 5;
        $card->create_time = time();
        $card->status = 0;
        $card->save();
        $redeem = fn (): array => ($this->answer)('POST', '/user/redeemgiftcard', ['giftcard' => strtoupper($card->card)]);

        expect($redeem())->toMatchArray(['data' => true, 'type' => 1, 'value' => 500])
            ->and($redeem())->toMatchArray(['data' => null, 'message' => '礼品卡无效'])
            ->and((float) $this->user->fresh()->money)->toBe(17.34);
    });
});

describe('nodes', function () {
    it('lists the nodes of the user without anything secret', function () {
        ($this->subscriber)();
        $key = 'server-key-of-the-node';
        $node = ($this->node)(1, ['offset_port_user' => 8443, 'server_key' => $key], 'v2board list');
        $body = (string) ($this->call)('GET', '/user/server/fetch')->getBody();
        $server = array_column(json_decode($body, true)['data'], null, 'id')[$node->id];

        expect($server)->toMatchArray([
            'name' => 'v2board list',
            'type' => 'shadowsocks',
            'is_online' => 1,
        ])->not->toHaveKey('host')
            ->not->toHaveKey('port')
            ->and($body)->not->toContain($node->server)->not->toContain($key)->not->toContain($node->password);
    });

    it('gives each client the subscription it can read', function (string $flag, string $agent, string $type) {
        ($this->subscriber)();
        $link = ($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'];

        expect($link)->toStartWith('https://test.example.com/api/v1/client/subscribe?token=');

        $response = $this->get(substr($link, strlen('https://test.example.com')) . $flag, ['User-Agent' => $agent]);

        expect($response->getStatusCode())->toBe(200)
            ->and($response->getHeaderLine('Content-Type'))->toBe($type)
            ->and($response->getHeaderLine('Subscription-Userinfo'))->toContain('total=10737418240');
    })->with([
        ['', 'clash-verge/v2.4.0', 'application/yaml'],
        ['&flag=meta', 'Mozilla/5.0', 'application/yaml'],
        ['', 'SFA/1.12.0 (Build 1; sing-box 1.12.0)', 'application/json'],
        ['&flag=sing-box', 'Mozilla/5.0', 'application/json'],
        ['', 'Shadowrocket/2070', 'text/plain'],
        ['', '', 'text/plain'],
    ]);

    it('gives the clients with a syntax of their own that one', function (string $flag, string $agent, string $start) {
        ($this->subscriber)();
        ($this->node)(14, ['offset_port_user' => 443], 'v2board trojan');
        $link = ($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'];
        $body = (string) $this->get(substr($link, strlen('https://test.example.com')) . $flag, ['User-Agent' => $agent])->getBody();

        expect(base64_decode($body, true) ?: $body)->toStartWith($start);
    })->with([
        ['', 'Surge iOS/3400', '#!MANAGED-CONFIG '],
        ['&flag=surfboard', 'Mozilla/5.0', '#!MANAGED-CONFIG '],
        ['&flag=quantumult%2520x', 'Mozilla/5.0', 'trojan='],
        ['', 'Loon/1037 CFNetwork/1410.0.3 Darwin/22.6.0', 'v2board trojan = Trojan,'],
    ]);

    it('puts the links of all nodes into one text', function () {
        ($this->subscriber)();
        ($this->node)(0, [], 'v2board ss');
        ($this->node)(1, ['offset_port_user' => 8443, 'server_key' => 'c2VydmVy'], 'v2board ss2022');
        ($this->node)(2, ['offset_port_user' => 8443, 'host' => 'sni.example.com'], 'v2board tuic');
        ($this->node)(11, ['offset_port_user' => 443, 'network' => 'ws'], 'v2board vmess');
        ($this->node)(14, ['offset_port_user' => 443, 'host' => 'sni.example.com'], 'v2board trojan');
        ($this->node)(15, ['offset_port_user' => 443, 'hysteria2' => ['x' => 1]], 'v2board hysteria');
        $link = ($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'];
        $text = base64_decode((string) $this->get(substr($link, strlen('https://test.example.com')))->getBody(), true);
        $schemes = array_map(static fn (string $line): string => strtok($line, ':'), explode(PHP_EOL, $text));

        expect(array_count_values($schemes))->toMatchArray(['ss' => 2, 'tuic' => 1, 'vmess' => 1, 'trojan' => 1, 'hysteria2' => 1]);
        DB::connection()->flushQueryLog();
        (new Links())->getContent(User::find($this->user->id));
        expect(array_filter(DB::connection()->getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'node_bandwidth_limit')))
            ->toHaveCount(1);
    });

    it('gives nothing while the site has subscriptions turned off', function () {
        $link = ($this->answer)('GET', '/user/getSubscribe')['data']['subscribe_url'];
        Config::set('Subscribe', 0);

        expect($this->get(substr($link, strlen('https://test.example.com')))->getStatusCode())->toBe(400);
    });
});

describe('tickets', function () {
    it('opens, answers and closes a ticket', function () {
        expect(($this->answer)('POST', '/user/ticket/save', ['subject' => 's', 'level' => 1, 'message' => '延迟 < 200 ms'])['data'])->toBeTrue();

        $ticket = ($this->answer)('GET', '/user/ticket/fetch')['data'][0];

        expect($ticket)->toMatchArray(['subject' => 's', 'status' => 0, 'reply_status' => 0])
            ->and(($this->answer)('POST', '/user/ticket/reply', ['id' => $ticket['id'], 'message' => '<你的端口>'])['data'])->toBeTrue()
            ->and(($this->answer)('POST', '/user/ticket/close', ['id' => (string) $ticket['id']])['data'])->toBeTrue();

        $detail = ($this->answer)('GET', '/user/ticket/fetch?id=' . $ticket['id'])['data'];

        expect($detail['status'])->toBe(1)
            ->and(array_column($detail['message'], 'message'))->toBe(['延迟 < 200 ms', '<你的端口>'])
            ->and(array_column($detail['messages'], 'is_me'))->toBe([true, true]);
    });

    it('keeps the tickets of others and obeys the switch', function () {
        $ticket = new Ticket();
        $ticket->userid = paymentUser('0')->id;
        $ticket->content = '[{"comment_id":0,"comment":"theirs"}]';
        $ticket->status = 'open_wait_user';
        $ticket->save();

        expect(($this->answer)('GET', '/user/ticket/fetch?id=' . $ticket->id)['message'])->toBe('工单不存在')
            ->and(($this->answer)('POST', '/user/ticket/reply', ['id' => $ticket->id, 'message' => 'x'])['message'])->toBe('工单不存在')
            ->and(($this->answer)('POST', '/user/ticket/close', ['id' => $ticket->id])['message'])->toBe('工单不存在');

        Config::set('enable_ticket', 0);

        expect(($this->answer)('GET', '/user/ticket/fetch')['status'])->toBe('fail')
            ->and(($this->answer)('POST', '/user/ticket/save', ['subject' => 's', 'message' => 'm'])['status'])->toBe('fail');
    });
});

it('shows invitations and what they brought', function () {
    Config::set('invite_code_limit', 2);

    expect(($this->answer)('GET', '/user/invite/fetch')['data']['codes'])->toBe([])
        ->and(($this->answer)('GET', '/user/invite/save')['data'])->toBeTrue()
        ->and(($this->answer)('GET', '/user/invite/save')['data'])->toBeTrue()
        ->and(($this->answer)('GET', '/user/invite/save'))->toMatchArray(['status' => 'fail', 'message' => '最多 2 条，删掉不用的才能再建']);

    (new Payback())->add(10.5, paymentUser('0')->id, $this->user->id, 2.1, 77);
    $data = ($this->answer)('GET', '/user/invite/fetch')['data'];

    expect($data['codes'])->toHaveCount(2)
        ->and($data['stat'])->toBe([0, 210, 0, 20, 0])
        ->and(($this->answer)('GET', '/user/invite/details?current=1&page_size=10'))->toMatchArray(['total' => 1])
        ->and(($this->answer)('GET', '/user/invite/details')['data'][0])
        ->toMatchArray(['trade_no' => '77', 'order_amount' => 1050, 'get_amount' => 210]);
});

it('pays rewards out as the site is set', function () {
    $this->user->commission = '20.50';
    $this->user->save();
    $config = fn (): array => ($this->answer)('GET', '/user/comm/config')['data'];
    $commission = fn (): array => [($this->answer)('GET', '/user/info')['data']['commission_balance'], ($this->answer)('GET', '/user/invite/fetch')['data']['stat'][4]];

    expect($config())->toMatchArray(['withdraw_close' => 1])
        ->and(($this->answer)('POST', '/user/ticket/withdraw', ['withdraw_method' => 'USDT', 'withdraw_account' => 'a'])['status'])->toBe('fail');

    Config::set('withdraw_min', 20);
    Config::set('withdraw_methods', "支付宝\r\n\r\nUSDT ");

    expect($config())->toMatchArray(['withdraw_close' => 0, 'withdraw_methods' => ['支付宝', 'USDT']])
        ->and($commission())->toBe([2050, 2050])
        ->and(($this->answer)('POST', '/user/transfer', ['transfer_amount' => 2051])['message'])->toBe('佣金不够')
        ->and(($this->answer)('POST', '/user/transfer', ['transfer_amount' => -50])['status'])->toBe('fail')
        ->and(($this->answer)('POST', '/user/transfer', ['transfer_amount' => 50])['data'])->toBeTrue()
        ->and($this->user->fresh()->money)->toBe(12.84)
        ->and(($this->answer)('POST', '/user/ticket/withdraw', ['withdraw_method' => 'USDT', 'withdraw_account' => 'a'])['data'])->toBeTrue()
        ->and(Withdrawal::query()->where('user_id', $this->user->id)->sole()->amount)->toBe('20.00')
        ->and($commission())->toBe([0, 0]);
});

it('lets a user switch the reminders off', function () {
    $wants = fn (): array => array_intersect_key(($this->answer)('GET', '/user/info')['data'], ['remind_expire' => 0, 'remind_traffic' => 0]);

    expect($wants())->toBe(['remind_expire' => 1, 'remind_traffic' => 1])
        ->and(($this->answer)('POST', '/user/update', ['remind_expire' => 0])['data'])->toBeTrue()
        ->and($wants())->toBe(['remind_expire' => 0, 'remind_traffic' => 1])
        ->and(($this->answer)('POST', '/user/update', ['remind_expire' => true, 'remind_traffic' => '0'])['status'])->toBe('success')
        ->and($wants())->toBe(['remind_expire' => 1, 'remind_traffic' => 0])
        ->and(($this->answer)('POST', '/user/update', ['remind_traffic' => 'maybe'])['status'])->toBe('fail');
});

it('gives announcements a title', function (string $content, string $title) {
    $ann = new Ann();
    $ann->status = 1;
    $ann->date = '2026-12-01 00:00:00';
    $ann->content = $content;
    $ann->save();

    expect(($this->answer)('GET', '/user/notice/fetch?id=' . $ann->id)['data'])
        ->toMatchArray(['title' => $title, 'content' => $content, 'created_at' => strtotime('2026-12-01')])
        ->and(array_column(($this->answer)('GET', '/user/notice/fetch')['data'], 'id'))->toContain($ann->id);
})->with([
    ['<h2>Tonight &amp; <b>tomorrow</b></h2><p>Details</p>', 'Tonight & tomorrow'],
    ['plain text', 'plain text'],
    ['<img src="x">', '公告'],
]);

it('fills in the variables of a document', function (string $variable, string $value) {
    Config::set('appName', 'A & <B>');
    $doc = new Docs();
    $doc->fill(['status' => 1, 'sort' => 0, 'date' => '2026-12-01 00:00:00', 'title' => 't', 'content' => '<a href="{{' . $variable . '}}">']);
    $doc->save();
    $token = ($this->answer)('GET', '/user/getSubscribe')['data']['token'];
    $link = $_ENV['subUrl'] . '/api/v1/client/subscribe?token=' . $token;
    $value = strtr($value, [
        '{encoded}' => urlencode($link),
        '{base64}' => strtr(base64_encode($link), ['+' => '-', '/' => '_', '=' => '']),
        '{link}' => $link,
        '{token}' => $token,
    ]);

    expect(($this->answer)('GET', '/user/knowledge/fetch?id=' . $doc->id)['data']['body'])->toBe('<a href="' . $value . '">');
})->with([
    ['siteName', 'A &amp; &lt;B&gt;'],
    ['subscribeUrl', '{link}'],
    ['urlEncodeSubscribeUrl', '{encoded}'],
    ['safeBase64SubscribeUrl', '{base64}'],
    ['subscribeToken', '{token}'],
    ['unknown', '{{unknown}}'],
]);

it('hides parts of a document from those without a plan', function (int $class, string $expire, string $end, string $shown) {
    $this->user->class = $class;
    $this->user->class_expire = $expire;
    $this->user->save();
    $doc = new Docs();
    $doc->fill([
        'status' => 1, 'sort' => 0, 'date' => '2026-12-01 00:00:00', 'title' => 't',
        'content' => "a<!--access start-->\nsecret<!--access end-->b<!--access start-->secret" . $end,
    ]);
    $doc->save();

    expect(preg_replace('/<!--.*?-->|<[^>]+>|\n/', '', ($this->answer)('GET', '/user/knowledge/fetch?id=' . $doc->id)['data']['body']))
        ->toBe(strtr($shown, ['-' => '您必须拥有有效的订阅才可以查看该区域的内容']));
})->with([
    'a plan' => [1, '2099-01-01 00:00:00', '<!--access end-->c', 'asecretbsecretc'],
    'no plan' => [0, '2099-01-01 00:00:00', '<!--access end-->c', 'a-b-c'],
    'a plan that is over' => [1, '2020-01-01 00:00:00', '<!--access end-->c', 'a-b-c'],
    'a part left open' => [0, '2099-01-01 00:00:00', 'c', 'a-b-'],
]);

it('shows documents to those who may read them', function () {
    $doc = new Docs();
    $doc->status = 1;
    $doc->sort = 0;
    $doc->date = '2026-12-01 00:00:00';
    $doc->title = 'How to';
    $doc->content = '<p>body</p>';
    $doc->save();
    $list = fn (): array => array_merge(...array_values(($this->answer)('GET', '/user/knowledge/fetch?language=zh-CN')['data']));

    expect(array_column($list(), 'title'))->toContain('How to')
        ->and(($this->answer)('GET', '/user/knowledge/fetch?id=' . $doc->id)['data']['body'])->toBe('<p>body</p>');

    Config::set('display_docs_only_for_paid_user', 1);

    expect($list())->toBe([])
        ->and(($this->answer)('GET', '/user/knowledge/fetch?id=' . $doc->id)['status'])->toBe('fail');
});

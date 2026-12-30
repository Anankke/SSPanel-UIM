<?php

declare(strict_types=1);

use App\Services\Cache;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\Site;

afterEach(function () {
    $this->site?->remove();
});

it('runs without local/extension.php', function () {
    $this->site = new Site();
    $this->site->install();

    expect($this->site->xcat('Cron')[0])->toBe(0);

    expect($this->site->request('GET', '/tos')->getStatusCode())->toBe(200)
        ->and($this->site->request('GET', '/tos')->hasHeader('X-Site'))->toBeFalse()
        ->and($this->site->request('GET', '/hello')->getStatusCode())->toBe(404)
        ->and($this->site->request('GET', '/admin')->getHeaderLine('Location'))->toBe('/auth/login');
});

it('takes routes and middleware from local/extension.php', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    $hello = $this->site->request('GET', '/hello');
    $core = $this->site->request('GET', '/tos');
    $admin = $this->site->request('GET', '/admin');

    expect((string) $hello->getBody())->toBe('hello')
        ->and($hello->getHeaderLine('X-Site'))->toBe('seen')
        ->and($core->getStatusCode())->toBe(200)
        ->and($core->getHeaderLine('X-Site'))->toBe('seen')
        ->and($this->site->request('GET', '/nowhere')->getStatusCode())->toBe(404)
        ->and($admin->getHeaderLine('Location'))->toBe('/auth/login')
        ->and($admin->hasHeader('X-Site'))->toBeFalse();
});

it('lets a site scale traffic and see what nodes report', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    $db = $this->site->db;
    $node = $db->table('node')->insertGetId(['name' => 'n', 'password' => 'n', 'traffic_rate' => 2, 'custom_config' => '{}', 'dynamic_rate_config' => '{}']);
    $id = $db->table('user')->insertGetId(['email' => 'u@example.com', 'pass' => '', 'passwd' => 'u', 'uuid' => '0a1b2c3d-0000-4000-8000-000000000007', 'port' => 1, 'remark' => '']);
    $post = fn (string $path, array $data) => $this->site->request('POST', "/mod_mu/users/$path&node_id={$node}&key={$_ENV['muKey']}", ['json' => ['data' => $data]]);

    foreach ([1, 2] as $attempt) {
        $response = $post('traffic?report_id=a', [['user_id' => $id, 'u' => 3, 'd' => 100], ['user_id' => $id + 1, 'u' => 1, 'd' => 1]]);
        expect((string) $response->getBody())->toBe('{"ret":1,"msg":"ok"}');
    }
    $post('aliveip?', [['user_id' => $id, 'ip' => '203.0.113.5'], ['user_id' => $id, 'ip' => '2001:DB8::1'], ['user_id' => $id, 'ip' => 'x']]);

    $user = $db->table('user')->find($id);
    $notes = array_map(fn (string $line): array => json_decode($line, true), file($this->site->path . '/notes'));
    $of = fn (string $what): array => array_column(array_filter($notes, fn (array $note): bool => $note[0] === $what), 2);

    // 3 bytes at rate 2 are 7, not 6: the factor is not rounded before the rate
    expect([$user->u, $user->d, $user->transfer_today, $user->transfer_total])->toBe([7, 230, 237, 118])
        ->and($db->table('node')->find($node)->node_bandwidth)->toBe(118)
        ->and($of('request'))->toHaveCount(3)
        ->and($of('traffic'))->toHaveCount(1)
        ->and($of('traffic')[0][0])->toEqual(2)
        ->and(array_column($of('traffic')[0][1], 'user_id'))->toBe([$id])
        ->and(round($of('traffic')[0][1][0]['up'], 2))->toBe(3.45)
        ->and($of('alive'))->toBe([[['user_id' => $id, 'ip' => '203.0.113.5'], ['user_id' => $id, 'ip' => '2001:db8::1']]]);
});

it('takes subscription formats from local/extension.php and answers them on a route of the site too', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    $user = $this->site->db->table('user')->insertGetId([
        'email' => 'site@example.com',
        'pass' => '',
        'passwd' => 'site-passwd',
        'uuid' => '9d2a4f0c-5f0e-4a52-8d8e-0f0c0a7c1b11',
        'api_token' => 'site-api-token',
        'port' => 20000,
        'u' => 1,
        'd' => 2,
        'transfer_enable' => 100,
        'class_expire' => '2030-01-02 03:04:05',
        'remark' => '',
    ]);
    $this->site->db->table('link')->insert(['token' => 'site-token', 'userid' => $user]);
    $sub = $this->site->request('GET', '/sub/site-token/site');
    $link = $this->site->request('GET', '/link/site-token?type=site');

    expect((string) $sub->getBody())->toBe('user ' . $user)
        ->and($sub->getHeaderLine('Content-Type'))->toStartWith('text/plain')
        ->and($sub->getHeaderLine('Subscription-Userinfo'))
        ->toBe('upload=1; download=2; total=100; expire=' . strtotime('2030-01-02 03:04:05 UTC'))
        ->and((string) $link->getBody())->toBe('user ' . $user)
        ->and($link->getHeaderLine('Subscription-Userinfo'))->toBe($sub->getHeaderLine('Subscription-Userinfo'))
        ->and((string) $this->site->request('GET', '/sub/site-token/json')->getBody())->not->toBe('user ' . $user)
        ->and(json_decode((string) $this->site->request('GET', '/link/site-token?type=other')->getBody(), true)['ret'])->toBe(0)
        ->and(json_decode((string) $this->site->request('GET', '/link/other?type=site')->getBody(), true)['ret'])->toBe(0);
});

it('takes the profile of Surge from local/, or else from config/', function () {
    $this->site = new Site();
    $this->site->install();
    $db = $this->site->db;
    $db->table('config')->where('item', 'appName')->update(['value' => '星"港']);
    $db->table('node')->insert([
        'name' => 'HK $proxy_group', 'server' => 'n.example.com', 'password' => 'n', 'type' => 1, 'sort' => 14, 'custom_config' => '{}', 'dynamic_rate_config' => '{}',
    ]);
    $user = $db->table('user')->insertGetId([
        'email' => 'site@example.com', 'pass' => '', 'passwd' => 'site-passwd', 'uuid' => '9d2a4f0c-5f0e-4a52-8d8e-0f0c0a7c1b11', 'port' => 20000,
        'u' => 1024 ** 3, 'd' => 2 * 1024 ** 3, 'transfer_enable' => 10 * 1024 ** 3, 'class' => 1, 'class_expire' => '2030-01-02 03:04:05', 'remark' => '',
    ]);
    $db->table('link')->insert(['token' => 'site-token', 'userid' => $user]);
    $get = fn (string $format): string => (string) $this->site->request('GET', '/sub/site-token/' . $format)->getBody();
    file_put_contents($this->site->path . '/config/surge.conf', "#!MANAGED-CONFIG \$subs_link interval=43200\r\nInfo = \$subscribe_info, style=info\r\n\$proxies\r\n"
        . "Proxy = select, \$proxy_group\r\nDOMAIN,\$subs_domain,DIRECT\r\n");

    expect($get('surge'))->toBe("#!MANAGED-CONFIG https://test.example.com/sub/site-token/surge interval=43200\n"
        . 'Info = title="星港订阅信息", content="上传流量：1GB\n下载流量：2GB\n剩余流量：7GB\n套餐流量：10GB\n到期时间：2030-01-02 03:04:05", style=info' . "\n"
        . "HK \$proxy_group = trojan, n.example.com, 443, password=9d2a4f0c-5f0e-4a52-8d8e-0f0c0a7c1b11, udp-relay=true\n"
        . "Proxy = select, HK \$proxy_group\nDOMAIN,test.example.com,DIRECT\n")
        ->and($get('surfboard'))->toContain('♻️ 自动选择 = url-test, HK $proxy_group');

    file_put_contents($this->site->path . '/local/surge.conf', 'Mine = select, $proxy_group');

    expect($get('surge'))->toBe('Mine = select, HK $proxy_group');
});

it('takes the logo and the icon of the tab from local/', function (string $theme) {
    $this->site = new Site();
    $this->site->install();
    $this->site->db->table('config')->where('item', 'theme')->update(['value' => $theme]);
    (new Cache())->initRedis()->setex('password_reset:site-test', 60, 'site@example.com');
    $signedIn = $this->site->request('POST', '/auth/register', ['json' => [
        'tos' => 'true', 'email' => 'site@example.com', 'name' => 'site', 'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery', 'invite_code' => '',
    ]]);
    $this->site->db->table('user')->update(['is_admin' => 1]);
    $cookie = implode('; ', array_map(static fn (string $line): string => strtok($line, ';'), array_slice($signedIn->getHeader('Set-Cookie'), 6)));
    $dir = $this->site->path . '/local/views/' . $theme;
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/logo.tpl', '<img src="/local/own-logo.png">');
    file_put_contents($dir . '/favicon.tpl', '<link href="/local/own-icon.png" rel="icon">');

    foreach (['/auth/login', '/auth/register', '/password/reset', '/password/token/site-test', '/user/announcement', '/admin/announcement'] as $page) {
        $guest = preg_match('~^/(user|admin)/~', $page) === 0;
        $response = $this->site->request('GET', $page, [
            'headers' => ['Host' => 'test.example.com', 'User-Agent' => 'pest'] + ($guest ? [] : ['Cookie' => $cookie]),
        ]);
        $body = (string) $response->getBody();

        expect($response->getStatusCode())->toBe(200, $page)
            ->and($body)->toContain('<link href="/local/own-icon.png" rel="icon">')->not->toContain('favicon.ico')->not->toContain('uim-logo')
            ->and(str_contains($body, '<img src="/local/own-logo.png">'))->toBe($theme === 'tabler' || $guest, $page);
    }
})->with(['tabler', 'material']);

it('takes Telegram commands from local/extension.php', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();

    foreach (['telegram_token' => '123456:test-token', 'telegram_webhook_token' => 'webhook-token'] as $item => $value) {
        $this->site->db->table('config')->where('item', $item)->update(['value' => $value]);
    }

    $response = $this->site->request('POST', '/callback/telegram?token=webhook-token', ['json' => [
        'update_id' => 1,
        'message' => [
            'message_id' => 1,
            'date' => 1700000000,
            'chat' => ['id' => 42, 'type' => 'private'],
            'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'Site'],
            'text' => '/site',
            'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 5]],
        ],
    ]]);

    expect($response->getStatusCode())->toBe(204)
        ->and(file_get_contents($this->site->path . '/command.txt'))->toBe('42');
});

it('imports the settings of the site with its own', function () {
    $this->site = new Site(['local/settings.json']);
    $this->site->install();
    $config = fn (string $item) => $this->site->db->table('config')->where('item', $item);
    $settings = $this->site->path . '/local/settings.json';

    expect($config('site_setting')->value('value'))->toBe('1');

    $config('site_setting')->update(['value' => '5']);

    expect($this->site->xcat('Tool', 'importSetting')[0])->toBe(0)
        ->and($config('site_setting')->value('value'))->toBe('5');

    file_put_contents($settings, '[');

    expect($this->site->xcat('Tool', 'importSetting')[0])->not->toBe(0)
        ->and($config('site_setting')->value('value'))->toBe('5');

    unlink($settings);

    expect($this->site->xcat('Tool', 'importSetting')[0])->toBe(0)
        ->and($config('site_setting')->exists())->toBeFalse();
});

it('makes update.sh executable again', function () {
    $this->site = new Site([]);
    $script = $this->site->path . '/update.sh';
    file_put_contents($script, '');
    chmod($script, 0644);
    $this->site->install();
    clearstatcache();

    expect(decoct(fileperms($script) & 0777))->toBe('755');
});

it('lets local/extension.php judge a registration', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    $register = fn (string $email) => $this->site->request('POST', '/auth/register', ['json' => [
        'tos' => 'true',
        'email' => $email,
        'name' => 'site',
        'password' => 'correct horse battery',
        'confirm_password' => 'correct horse battery',
        'invite_code' => '',
    ]]);
    $user = fn (string $email): ?object => $this->site->db->table('user')->where('email', $email)->first();
    $signedIn = static fn (ResponseInterface $response): bool => str_contains(
        implode("\n", $response->getHeader('Set-Cookie')),
        'uid='
    );

    $refused = $register('refused@example.com');
    $banned = $register('banned@example.com');
    $welcome = $register('welcome@example.com');

    expect(json_decode((string) $refused->getBody(), true))->toBe(['ret' => 0, 'msg' => 'Not from here'])
        ->and($user('refused@example.com'))->toBeNull()
        ->and($user('banned@example.com')->account_standing)->toBe('banned_manual')
        ->and($user('banned@example.com')->is_banned)->toBe(1)
        ->and($user('banned@example.com')->banned_reason)->toBe('Not welcome')
        ->and($user('banned@example.com')->remark)->toBe('banned by the site')
        ->and($signedIn($banned))->toBeFalse()
        ->and($user('welcome@example.com')->account_standing)->toBe('active')
        ->and($signedIn($welcome))->toBeTrue()
        ->and($banned->getStatusCode())->toBe($welcome->getStatusCode())
        ->and((string) $banned->getBody())->toBe((string) $welcome->getBody())
        ->and($banned->getHeaderLine('HX-Redirect'))->toBe('/user')
        ->and($welcome->getHeaderLine('HX-Redirect'))->toBe('/user')
        ->and(file_get_contents($this->site->path . '/registered.txt'))
        ->toBe($user('banned@example.com')->id . ' ' . $user('welcome@example.com')->id . ' ');
});

it('asks for a captcha on the register page where local/extension.php wants one', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    $page = fn (string $query): string => (string) $this->site->request('GET', '/auth/register' . $query)->getBody();

    expect($page('?code=trial'))->toContain('class="cf-turnstile"')->toContain('turnstile: document')
        ->toContain('turnstile/v0/api.js')
        ->and($page('?code=other'))->not->toContain('turnstile')
        ->and($page(''))->not->toContain('turnstile');
});

it('runs the commands of local/extension.php', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();

    expect($this->site->xcat('Greet', 'you'))->toBe([0, 'hello you'])
        ->and($this->site->xcat('Tool')[1])->toContain('importSetting')
        ->and($this->site->xcat()[1])->toContain('php xcat Greet')
        ->and($this->site->xcat('Nothing')[0])->toBe(1);
});

it('runs the jobs of local/extension.php after its own, whether they fail or not', function () {
    $this->site = new Site(['local/extension.php']);
    $this->site->install();
    [$code, $output] = $this->site->xcat('Cron');
    $errors = $this->site->db->table('scheduled_job')->orderBy('started_at_s')->pluck('error', 'name')->all();

    expect($code)->toBe(1)
        ->and($output)->toContain('Job site_fail failed')
        ->and(file_get_contents($this->site->path . '/job.txt'))->toBe('ran')
        ->and(array_filter($errors))->toBe(['site_fail' => 'RuntimeException: no room'])
        ->and($errors)->toHaveKeys(['email_queue', 'today_bandwidth_reset', 'site_note']);
});

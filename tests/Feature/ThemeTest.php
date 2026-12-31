<?php

declare(strict_types=1);

use App\Models\Ann;
use App\Models\DetectLog;
use App\Models\DetectRule;
use App\Models\Docs;
use App\Models\EmailQueue;
use App\Models\Invoice;
use App\Models\LoginIp;
use App\Models\MFADevice;
use App\Models\Node;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\Product;
use App\Models\SubscribeLog;
use App\Models\SysLog;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\Cache;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Extension;
use App\Services\IM\ImType;
use App\Services\View;

require_once dirname(__DIR__, 2) . '/app/predefine.php';


const THEME_GUEST_PAGES = [
    '/', '/404', '/405', '/500', '/auth/login', '/auth/register', '/password/reset', '/password/token/theme-test', '/tos',
];

const THEME_USER_PAGES = [
    '/staff', '/user', '/user/announcement', '/user/banned', '/user/detect', '/user/detect/log', '/user/docs', '/user/docs/{docs}/view', '/user/edit',
    '/user/invite', '/user/invoice', '/user/invoice/{invoice}/view', '/user/money', '/user/order', '/user/order/create?product_id={product}',
    '/user/order/{order}/view', '/user/product', '/user/profile', '/user/rate', '/user/server', '/user/ticket', '/user/ticket/{ticket}/view',
];

const THEME_ADMIN_PAGES = [
    '/admin', '/admin/announcement', '/admin/announcement/create', '/admin/announcement/{announcement}/edit', '/admin/coupon', '/admin/detect',
    '/admin/detect/ban', '/admin/detect/log', '/admin/docs', '/admin/docs/create', '/admin/docs/{docs}/edit', '/admin/gateway',
    '/admin/giftcard', '/admin/invoice', '/admin/invoice/{invoice}/view', '/admin/login', '/admin/money', '/admin/node', '/admin/node/create',
    '/admin/node/{node}/edit', '/admin/online', '/admin/order', '/admin/order/{order}/view', '/admin/payback', '/admin/product',
    '/admin/product/create', '/admin/product/{product}/edit', '/admin/setting/billing', '/admin/setting/captcha', '/admin/setting/cron',
    '/admin/setting/email', '/admin/setting/feature', '/admin/setting/im', '/admin/setting/llm', '/admin/setting/ref',
    '/admin/setting/reg', '/admin/setting/site', '/admin/setting/sub', '/admin/setting/support', '/admin/subscribe', '/admin/syslog', '/admin/syslog/{syslog}/view',
    '/admin/system', '/admin/system/template', '/admin/ticket', '/admin/ticket/{ticket}/view', '/admin/user', '/admin/user/{user}/edit',
    '/admin/withdrawal',
];

function themeSave(string $model, array $attributes): int
{
    $row = new $model();

    foreach ($attributes as $key => $value) {
        $row->$key = is_array($value) ? json_encode($value) : $value;
    }

    $row->save();

    return $row->id;
}

function themeUser(string $theme): User
{
    $id = themeSave(User::class, [
        'email' => 'theme@example.com', 'user_name' => 'theme', 'pass' => '', 'passwd' => 'theme-passwd',
        'uuid' => '7f0a2b0e-5b0c-4a59-9a86-0f5f5d2a7c11', 'api_token' => 'theme-token', 'theme' => $theme, 'port' => 12345,
        'transfer_enable' => 1 << 30, 'reg_date' => '2026-01-01 00:00:00', 'class' => 1, 'class_expire' => '2036-01-01 00:00:00',
        'is_admin' => 1, 'locale' => 'zh_CN', 'im_value' => '', 'last_detect_ban_time' => '1989-06-04 00:05:00',
    ]);
    $user = (new User())->find($id);
    $user->isLogin = true;

    return $user;
}

/** @return array<string, int> */
function themeRows(int $user): array
{
    $now = time();
    $content = [
        'time' => 30, 'bandwidth' => 100, 'class' => 1, 'class_time' => 30, 'node_group' => 0, 'speed_limit' => 0, 'ip_limit' => 3,
        'reset_days' => 30,
    ];
    $comment = ['comment_id' => 0, 'commenter_type' => 'user', 'commenter_name' => 'theme', 'comment' => 'hello', 'datetime' => $now];
    $ids = ['user' => $user];

    $ids['announcement'] = themeSave(Ann::class, ['status' => 1, 'sort' => 0, 'date' => '2026-01-01 00:00:00', 'content' => '<p>news</p>']);
    $ids['docs'] = themeSave(Docs::class, [
        'status' => 1, 'sort' => 0, 'date' => '2026-01-01 00:00:00', 'title' => 'doc', 'content' => '<p>doc</p>',
    ]);
    $ids['node'] = themeSave(Node::class, [
        'name' => 'node', 'type' => 1, 'server' => 'node.example.com', 'custom_config' => '{}', 'sort' => 14, 'traffic_rate' => 1,
        'dynamic_rate_config' => '{}', 'password' => 'theme-node-password', 'node_heartbeat' => $now,
    ]);

    foreach (['bandwidth' => -1, 'time' => 0, 'tabp' => 1] as $type => $stock) {
        $ids['product'] = themeSave(Product::class, [
            'type' => $type, 'name' => $type, 'price' => 10, 'status' => 1, 'create_time' => $now, 'update_time' => $now,
            'stock' => $stock, 'content' => $type === 'bandwidth' ? ['bandwidth' => 100] : $content,
            'limit' => ['class_required' => '', 'node_group_required' => '', 'new_user_required' => 0],
        ]);
    }

    $ids['order'] = themeSave(Order::class, [
        'user_id' => $user, 'product_id' => $ids['product'], 'product_type' => 'tabp', 'product_name' => 'tabp',
        'product_content' => $content, 'coupon' => '', 'price' => 10, 'status' => 'pending_payment', 'create_time' => $now,
        'update_time' => $now,
    ]);
    $ids['invoice'] = themeSave(Invoice::class, [
        'type' => 'product', 'user_id' => $user, 'order_id' => $ids['order'], 'price' => 10,
        'content' => [['content_id' => 0, 'name' => 'tabp', 'price' => 10]], 'status' => 'unpaid', 'create_time' => $now,
        'update_time' => $now, 'pay_time' => 0,
    ]);
    themeSave(Paylist::class, [
        'userid' => $user, 'total' => 10, 'status' => 0, 'invoice_id' => $ids['invoice'], 'tradeno' => 'theme', 'gateway' => 'EPay',
        'datetime' => $now,
    ]);
    $ids['ticket'] = themeSave(Ticket::class, [
        'title' => 'ticket', 'content' => [$comment], 'userid' => $user, 'datetime' => $now, 'status' => 'open_wait_admin',
        'type' => 'howto',
    ]);
    $rule = themeSave(DetectRule::class, ['name' => 'rule', 'text' => 'rule', 'regex' => 'rule', 'type' => 1]);
    themeSave(DetectLog::class, ['user_id' => $user, 'list_id' => $rule, 'datetime' => $now, 'node_id' => $ids['node'], 'status' => 0]);
    themeSave(LoginIp::class, ['userid' => $user, 'ip' => '192.0.2.1', 'datetime' => $now, 'type' => 0]);
    themeSave(SubscribeLog::class, [
        'user_id' => $user, 'type' => 'clash', 'request_ip' => '192.0.2.1', 'request_user_agent' => 'theme', 'request_time' => $now,
    ]);
    themeSave(Payback::class, [
        'total' => 10, 'userid' => $user, 'ref_by' => $user, 'ref_get' => 1, 'invoice_id' => $ids['invoice'], 'datetime' => $now,
    ]);
    themeSave(UserMoneyLog::class, [
        'user_id' => $user, 'before' => 0, 'after' => 10, 'amount' => 10, 'remark' => 'topup', 'create_time' => $now,
    ]);
    $ids['syslog'] = themeSave(SysLog::class, [
        'user_id' => $user, 'ip' => '192.0.2.1', 'message' => 'log', 'level' => 200, 'context' => '[]', 'channel' => 'admin',
        'datetime' => $now,
    ]);

    return $ids;
}

/** @return array<string> */
function themeStrayAttributes(string $html): array
{
    $stray = [];

    foreach (Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementsByTagName('*') as $element) {
        foreach ($element->attributes as $attribute) {
            if (preg_match('/^[\w:.@-]+$/', $attribute->name) !== 1) {
                $stray[] = $element->tagName . ' ' . $attribute->name;
            }
        }
    }

    return $stray;
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->originalEnv = $_ENV;
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
});

afterEach(function () {
    restore_error_handler();
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    $_ENV = $this->originalEnv;
    DB::connection()->rollBack();
});

dataset('themes', static fn (): array => array_map('basename', glob(dirname(__DIR__, 2) . '/resources/views/*', GLOB_ONLYDIR)));

it('renders the pages for guests', function (string $theme, string $page) {
    siteSetting('theme', $theme);
    $GLOBALS['user'] = null;
    (new Cache())->initRedis()->setex('password_reset:theme-test', 60, 'theme@example.com');

    $response = $this->get($page);
    $body = (string) $response->getBody();

    expect($body)->toContain('</html>')
        ->and($response->getStatusCode())->toBe(200, $page)
        ->and(themeStrayAttributes($body))->toBe([]);
})->with('themes')->with(THEME_GUEST_PAGES);

it('renders the pages for users and administrators', function (string $theme, string $page) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);

    $response = $this->get(preg_replace_callback('/\{(\w+)\}/', static fn (array $match): string => (string) $ids[$match[1]], $page));
    $body = (string) $response->getBody();

    expect($body)->toContain('</html>')
        ->and($response->getStatusCode())->toBe(200, $page)
        ->and(themeStrayAttributes($body))->toBe([]);
})->with('themes')->with([...THEME_USER_PAGES, ...THEME_ADMIN_PAGES]);

it('sends the answer of a captcha along with its form', function (string $theme, string $provider) {
    siteSetting('theme', $theme);
    siteSetting('captcha_provider', $provider);

    foreach (['enable_checkin', 'enable_checkin_captcha', 'enable_login_captcha', 'enable_reg_captcha', 'enable_reset_password_captcha'] as $item) {
        siteSetting($item, 1);
    }

    $forms = ['/auth/login', '/auth/register', '/password/reset', '/user/checkin'];

    foreach ($forms as $form) {
        $GLOBALS['user'] = $form === '/user/checkin' ? themeUser($theme) : null;
        $body = (string) $this->get($form === '/user/checkin' ? '/user' : $form)->getBody();
        $sent = Dom\HTMLDocument::createFromString($body, LIBXML_NOERROR)->querySelector('[hx-post="' . $form . '"]')?->getAttribute('hx-vals');

        expect($sent)->toMatch('/^js:\{.*\b' . $provider . ': .*\}$/s')
            ->and(themeStrayAttributes($body))->toBe([]);
    }
})->with('themes')->with(['turnstile', 'geetest', 'hcaptcha', 'recaptcha_enterprise']);

it('says where an IP is only with a MaxMind key', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    themeRows($GLOBALS['user']->id);
    siteSetting('login_log', 1);
    siteSetting('subscribe_log', 1);
    $body = fn (string $page): string => (string) $this->get($page)->getBody();

    siteSetting('maxmind_license_key', '');
    expect($body('/user/profile'))->toContain('192.0.2.1')->not->toContain('归属地')->not->toContain('GeoIP2');

    foreach (['/admin/login', '/admin/online', '/admin/subscribe'] as $page) {
        expect(substr_count($body($page), 'visible: false'))->toBe(1, $page);
    }

    siteSetting('maxmind_license_key', 'key');
    expect($body('/user/profile'))->toContain('归属地');

    foreach (['/admin/login', '/admin/online', '/admin/subscribe'] as $page) {
        expect($body($page))->toContain('归属地')->not->toContain('visible: false');
    }
})->with('themes');

it('offers a renewal only for a plan that can renew', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);
    $product = (new Product())->find($ids['product']);
    $shop = fn (): string => (string) $this->get('/user/order/create?product_id=' . $ids['product'])->getBody();
    $order = fn (): string => (string) $this->get('/user/order/' . $ids['order'] . '/view')->getBody();

    expect($shop())->toContain('id="auto-renew"')
        ->and($order())->toContain('开启自动续费');

    $product->update(['content' => json_encode(['auto_renew' => 0] + json_decode($product->content, true))]);
    expect($shop())->toContain('</html>')->not->toContain('id="auto-renew"')
        ->and($order())->toContain('</html>')->not->toContain('开启自动续费');

    $product->delete();
    expect($order())->toContain('</html>')->not->toContain('开启自动续费');
})->with('themes');

it('shows the renewal of an order until it is cancelled', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);
    $page = function (string $status, int $on) use ($ids): string {
        (new Order())->find($ids['order'])->update(['status' => $status, 'auto_renew' => $on]);

        return (string) $this->get('/user/order/' . $ids['order'] . '/view')->getBody();
    };

    expect($page('activated', 1))->toContain('已开启')->toContain('关闭自动续费')
        ->and($page('expired', 1))->toContain('已开启')->toContain('关闭自动续费')
        ->and($page('expired', 0))->toContain('未开启')->not->toContain('开启自动续费')
        ->and($page('cancelled', 1))->toContain('</html>')->not->toContain('自动续费');
})->with('themes');

it('says that a renewal drops the traffic that is left', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);
    $order = function (int $on) use ($ids): string {
        (new Order())->find($ids['order'])->update(['status' => 'activated', 'auto_renew' => $on]);

        return (string) $this->get('/user/order/' . $ids['order'] . '/view')->getBody();
    };

    expect((string) $this->get('/user/order/create?product_id=' . $ids['product'])->getBody())
        ->toContain('自动续费时，流量换成这个套餐的量，没用完的作废。')
        ->and($order(1))->toContain('已开启，续费时没用完的流量作废')
        ->and($order(0))->toContain('未开启')->not->toContain('作废');
})->with('themes');

it('offers a refund for an active order and says what came of it', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $GLOBALS['user']->update(['class' => 1, 'class_expire' => date('Y-m-d H:i:s', time() + 365 * 86400), 'transfer_enable' => 500 * 1073741824]);
    $ids = themeRows($GLOBALS['user']->id);
    (new Order())->find($ids['order'])->update(['status' => 'activated']);
    (new Payback())->where('invoice_id', $ids['invoice'])->update(['ref_get' => 100]);
    $page = '/admin/order/' . $ids['order'];
    $body = fn (): string => (string) $this->get($page . '/view')->getBody();

    expect($body())->toContain('全退 10.00 元')->toContain('只退没用完的 10.00 元')->toContain('的返利 100.00 元');

    expect(json_decode((string) $this->post($page . '/refund')->getBody(), true)['ret'])->toBe(0);

    $answer = $this->post($page . '/refund', ['part' => 'unused']);

    expect(json_decode((string) $answer->getBody(), true))->toBe(['ret' => 1, 'msg' => '已退 10.00 元到用户余额'])
        ->and($body())->toContain('已退款')->toContain('已收回 10.00 元')->toContain('还差 90.00 元扣不到')->not->toContain($page . '/refund')
        ->and((string) $this->get('/user/order/' . $ids['order'] . '/view')->getBody())->toContain('已退款')->not->toContain('自动续费');
})->with('themes');

it('names no date for an invoice nobody paid', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);
    (new Invoice())->find($ids['invoice'])->update(['status' => 'cancelled']);
    $pages = ['/user/invoice/' . $ids['invoice'], '/user/order/' . $ids['order'], '/admin/invoice/' . $ids['invoice'], '/admin/order/' . $ids['order']];
    $body = fn (string $page): string => (string) $this->get($page . '/view')->getBody();

    foreach ($pages as $page) {
        expect($body($page))->toContain('更新时间')->not->toContain('1970-01-01');
    }

    expect($body($pages[0]))->toMatch('~支付时间</(\w+)>\s*<[^>]+>-</~');

    (new Invoice())->find($ids['invoice'])->update(['pay_time' => 1700000300]);

    foreach ($pages as $page) {
        expect($body($page))->toContain(date('Y-m-d H:i:s', 1700000300));
    }

    expect(json_decode((string) $this->post('/user/invoice/ajax')->getBody(), true)['invoices'][0]['pay_time'])->toBe(date('Y-m-d H:i:s', 1700000300));
})->with('themes');

it('links the title of a ticket to it', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $ids = themeRows($GLOBALS['user']->id);
    $list = Dom\HTMLDocument::createFromString((string) $this->get('/user/ticket')->getBody(), LIBXML_NOERROR);
    $links = iterator_to_array($list->querySelectorAll('a[href="/user/ticket/' . $ids['ticket'] . '/view"]'));

    expect(array_map(static fn (Dom\Element $link): string => trim($link->textContent), $links))->toContain('ticket');
})->with('themes');

it('offers a tab only for the kinds of products on sale', function (string $theme, array $on_sale, array $tabs, ?string $open) {
    $GLOBALS['user'] = themeUser($theme);
    Product::query()->update(['status' => 0]);
    themeRows($GLOBALS['user']->id);
    Product::query()->whereNotIn('type', $on_sale)->update(['status' => 0]);
    $page = Dom\HTMLDocument::createFromString((string) $this->get('/user/product')->getBody(), LIBXML_NOERROR);
    $links = iterator_to_array($page->querySelectorAll('a[href="#tabp"], a[href="#bandwidth"], a[href="#time"]'));
    $panes = iterator_to_array($page->querySelectorAll('.tab-pane.active'));

    expect(array_map(static fn (Dom\Element $link): string => $link->getAttribute('href'), $links))->toBe($tabs)
        ->and(array_map(static fn (Dom\Element $pane): string => $pane->id, $panes))->toBe($open === null ? [] : [$open])
        ->and(str_contains($page->body->textContent, '暂无商品'))->toBe($open === null);
})->with('themes')->with([
    'all' => [['tabp', 'bandwidth', 'time'], ['#tabp', '#bandwidth', '#time'], 'tabp'],
    'two' => [['bandwidth', 'time'], ['#bandwidth', '#time'], 'bandwidth'],
    'one' => [['time'], [], 'time'],
    'none' => [[], [], null],
]);

it('says so when a list is empty', function (string $theme, string $page, string $text) {
    $GLOBALS['user'] = themeUser($theme);
    DB::table('announcement')->delete();
    DB::table('detect_list')->delete();
    siteSetting('subscribe_log', 1);
    siteSetting('login_log', 1);
    siteSetting('display_detect_log', 1);

    expect((string) $this->get($page)->getBody())->toContain($text);
})->with('themes')->with([
    ['/user/money', '暂无余额记录'],
    ['/user/invite', '暂无返利记录'],
    ['/user/profile', '暂无订阅记录'],
    ['/user/profile', '暂无登录记录'],
    ['/user/profile', '当前没有在线 IP'],
    ['/user/detect', '暂无审计规则'],
    ['/user/detect/log', '暂无审计记录'],
    ['/user/announcement', '暂无公告'],
]);

it('has something to show when the avatar cannot be fetched', function (string $theme, string $page) {
    $GLOBALS['user'] = themeUser($theme);
    $html = Dom\HTMLDocument::createFromString((string) $this->get($page)->getBody(), LIBXML_NOERROR);
    $avatar = $html->querySelector('img[src="' . $GLOBALS['user']->dice_bear . '"]');

    expect((string) $avatar?->getAttribute('onerror'))->toMatch('~icon.*</i>~');
})->with('themes')->with(['/user', '/admin']);

it('offers to bind the services that are set up', function (string $theme) {
    $user = themeUser($theme);
    $GLOBALS['user'] = $user;
    $redis = (new Cache())->initRedis();
    $page = fn (): string => (string) $this->get('/user/edit')->getBody();

    siteSetting('telegram_token', '123456:test-token');
    siteSetting('telegram_bot', 'panel_bot');
    siteSetting('slack_client_id', 'client');
    siteSetting('discord_client_secret', 'secret');
    expect($page())->toContain('</html>')->not->toContain('IM 账号绑定')
        ->and($redis->keys('telegram_bind:*'))->toBe([]);

    siteSetting('telegram_webhook_token', 'webhook-token');
    $offer = $page();
    expect(preg_match('~href="https://t\.me/panel_bot\?start=([0-9a-f]{32})"~', $offer, $match))->toBe(1);
    $key = 'telegram_bind:' . $match[1];
    expect($offer)->toContain('IM 账号绑定')->toContain('打不开就把 <code id="telegram-code">/start ' . $match[1] . '</code> 私聊发给 @panel_bot。10 分钟内有效，只能用一次')
        ->not->toContain('/oauth/')->not->toContain('unbind_im')
        ->and($redis->get($key))->toBe((string) $user->id)
        ->and($redis->ttl($key))->toBeGreaterThan(590)->toBeLessThanOrEqual(600);
    $code = fn (): ?string => json_decode((string) $this->get('/user/edit/telegram_code')->getBody(), true)['code'];
    $renewed = $code();
    expect($renewed)->not->toBe($match[1])
        ->and($redis->del($key, 'telegram_bind:' . $renewed))->toBe(2);

    siteSetting('telegram_token', '');
    siteSetting('slack_client_secret', 'secret');
    siteSetting('discord_client_id', 1);
    expect($page())->toContain('hx-post="/oauth/slack"')->toContain('hx-post="/oauth/discord"')->not->toContain('https://t.me/');

    siteSetting('telegram_token', '123456:test-token');
    expect($user->bindIM(ImType::Telegram, '4242424242'))->toBeTrue()
        ->and($page())->toContain('Telegram')->toContain('<code>4242424242</code>')->toContain('hx-post="/user/edit/unbind_im"')
        ->not->toContain('https://t.me/')->not->toContain('/oauth/')
        ->and($code())->toBeNull()
        ->and($redis->keys('telegram_bind:*'))->toBe([]);

    foreach (['telegram_token', 'slack_client_id', 'discord_client_secret'] as $item) {
        siteSetting($item, '');
    }

    expect($page())->toContain('<code>4242424242</code>')->toContain('hx-post="/user/edit/unbind_im"');
})->with('themes');

it('asks before the key or the traffic of a node is reset', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $node = themeRows($GLOBALS['user']->id)['node'];

    expect((string) $this->get('/admin/node/' . $node . '/edit')->getBody())
        ->toContain('确定把这个节点的已用流量清零？')->toContain('确定重置这个节点的通讯密钥？');
})->with('themes');

it('offers to turn off the second factor of a user who has one', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $id = $GLOBALS['user']->id;
    $page = fn (): string => (string) $this->get('/admin/user/' . $id . '/edit')->getBody();
    $device = static fn (string $type): int => themeSave(MFADevice::class, [
        'userid' => $id, 'name' => $type, 'rawid' => $type, 'body' => '{}', 'type' => $type, 'created_at' => '2026-01-01 00:00:00',
    ]);

    $device('passkey');
    expect($page())->toContain('</html>')->not->toContain('关闭两步验证');

    $device('fido');
    expect($page())->toContain('hx-delete="/admin/user/' . $id . '/mfa"');
})->with('themes');

it('shows who opened a ticket until that user is deleted', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $owner = User::find(paymentUser('0')->id);
    $owner->update(['class' => 3, 'class_expire' => '2035-06-07 08:09:10', 'u' => 1 << 30, 'd' => 2 << 30, 'transfer_enable' => 50 << 30]);

    foreach ([[$owner->id, 1, 10.5], [$owner->id, 1, 20], [$owner->id, 0, 400], [$GLOBALS['user']->id, 1, 8000]] as $i => [$payer, $status, $total]) {
        themeSave(Paylist::class, [
            'userid' => $payer, 'total' => $total, 'status' => $status, 'invoice_id' => 0, 'tradeno' => 'theme' . $i, 'gateway' => 'EPay', 'datetime' => 0,
        ]);
    }

    $ticket = themeSave(Ticket::class, [
        'title' => 'ticket', 'content' => [['comment_id' => 0, 'commenter_name' => 'theme', 'comment' => 'hello', 'datetime' => 0]],
        'userid' => $owner->id, 'datetime' => 0, 'status' => 'closed', 'type' => 'howto',
    ]);
    $page = fn (): string => (string) $this->get('/admin/ticket/' . $ticket . '/view')->getBody();

    expect($page())->toContain('href="/admin/user/' . $owner->id . '/edit"')->toContain('3（2035-06-07 08:09:10 到期）')
        ->toContain('3GB / 50GB')->toContain('30.50 元');

    $owner->kill();
    expect($page())->toContain('</html>')->toContain('hello')->not->toContain('累计付款')->not->toContain('/admin/user/' . $owner->id);
})->with('themes');

it('writes the next reset on the home page and on the order it follows', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $user = $GLOBALS['user'];
    $year = ['time' => 365, 'bandwidth' => 100, 'class' => 1, 'class_time' => 365, 'reset_days' => 30];
    [$older, $newer] = array_map(static function (int $days) use ($user, $year): int {
        $order = themeSave(Order::class, [
            'user_id' => $user->id, 'product_id' => 0, 'product_type' => 'tabp', 'product_name' => 'year', 'product_content' => $year, 'price' => 10,
            'status' => 'activated', 'create_time' => time(), 'update_time' => time(), 'next_reset_at' => time() + $days * 86400,
        ]);
        themeSave(Invoice::class, [
            'type' => 'product', 'user_id' => $user->id, 'order_id' => $order, 'price' => 10, 'content' => [], 'status' => 'paid_balance',
            'create_time' => time(), 'update_time' => time(), 'pay_time' => time(),
        ]);

        return $order;
    }, [2, 5]);
    $resets_at = (new Order())->find($newer)->next_reset_at;
    $order = fn (int $id): string => (string) $this->get('/user/order/' . $id . '/view')->getBody();
    $home = fn (): string => (string) $this->get('/user')->getBody();

    expect($order($newer))->toContain('下次重置流量')->toContain(date('Y-m-d H:i:s', $resets_at))
        ->and($order($older))->toContain('</html>')->not->toContain('下次重置流量')
        ->and($home())->toContain('>' . date('n 月 j 日', $resets_at) . '重置<');

    $user->class_expire = date('Y-m-d H:i:s', $resets_at - 86400);
    expect($order($newer))->toContain('</html>')->not->toContain('下次重置流量')
        ->and($home())->toContain('</html>')->not->toMatch('~日重置<~');
})->with('themes');

it('calls trading days for traffic what the site calls it', function (string $theme, bool $renamed, string $name, string $auto) {
    $user = $GLOBALS['user'] = themeUser($theme);
    $user->update(['u' => 1 << 30, 'auto_day_trade' => 1]);
    themeSave(Order::class, [
        'user_id' => $user->id, 'product_type' => 'tabp', 'status' => 'activated', 'create_time' => time(), 'update_time' => time(),
        'product_content' => ['time' => 365, 'bandwidth' => 500, 'class' => 1, 'class_time' => 365, 'reset_days' => 30],
        'next_reset_at' => time() + 21 * 86400,
    ]);

    foreach (['enable_day_trade' => 1, 'notify_limit_mode' => 'per', 'notify_limit_value' => 20] as $item => $value) {
        siteSetting($item, $value);
    }

    $current = new ReflectionProperty(Extension::class, 'site');
    $core = $current->getValue();

    if ($renamed) {
        $current->setValue(null, new class() extends Extension {
            public function dayTradeName(): string
            {
                return 'Top-up';
            }

            public function autoDayTradeName(): string
            {
                return 'Self-service';
            }
        });
    }

    ob_start();

    try {
        $home = (string) $this->get('/user')->getBody();
        $edit = (string) $this->get('/user/edit')->getBody();
        Cron::sendPaidUserUsageLimitNotification();
    } finally {
        ob_end_clean();
        $current->setValue(null, $core);
    }

    $button = Dom\HTMLDocument::createFromString($home, LIBXML_NOERROR)->querySelector('[hx-post="/user/trade_days"]');
    $mail = json_decode((new EmailQueue())->where('to_email', $user->email)->sole()->array);

    expect(trim($button->textContent))->toBe($name)
        ->and($button->getAttribute('hx-confirm'))
        ->toBe('等级到期时间会提前 23 天，流量增加 245 GB，用到下次重置流量为止。确定要' . $name . '吗？')
        ->and($edit)->toContain('>' . $auto . '</')->toContain('剩余流量不多时' . $auto . '：用掉一些等级天数，加一些流量。')
        ->and(str_contains($home . $edit, '换流量'))->toBe(! $renamed)
        ->and($mail->text)->toContain('按你的设置，已经' . $auto . '：用 23 天等级时间换了 245 GB 流量。');
})->with('themes')->with([
    'the core' => [false, '换流量', '自动换流量'],
    'a site with names of its own' => [true, 'Top-up', 'Self-service'],
]);

it('follows the color scheme of the system only when told to', function (string $theme) {
    $user = $GLOBALS['user'] = themeUser($theme);

    foreach (['/user', '/admin', '/admin/coupon', '/admin/docs/create'] as $page) {
        $follows = array_map(function (int $mode) use ($user, $page): bool {
            $user->is_dark_mode = $mode;

            return str_contains((string) $this->get($page)->getBody(), '(prefers-color-scheme: dark)');
        }, [0, 1, 2]);

        expect($follows)->toBe([false, false, true], $page);
    }
})->with('themes');

it('does not force the Tabler navbar dark in light mode', function () {
    $user = $GLOBALS['user'] = themeUser('tabler');
    $user->is_dark_mode = 0;

    foreach (['/user', '/admin'] as $page) {
        $body = (string) $this->get($page)->getBody();

        expect($body)->not->toContain('<header class="navbar navbar-expand-md navbar-overlap d-print-none" data-bs-theme="dark">', $page)
            ->and($body)->not->toContain('<body data-bs-theme="dark">', $page);
    }
});

it('uses theme surfaces for Tabler connection details', function () {
    $GLOBALS['user'] = themeUser('tabler');

    $body = (string) $this->get('/user')->getBody();

    expect($body)->toContain('background: var(--tblr-bg-surface-secondary);')
        ->and($body)->not->toContain('p-3 bg-light rounded');
});

it('keeps the dark styles in the stylesheet that the mode turns on', function () {
    foreach (glob(BASE_PATH . '/public/theme/material/css/*.css') as $file) {
        expect(str_contains(file_get_contents($file), '.dark'))->toBe(basename($file) === 'dark.css', $file);
    }
});

it('shows the balance and the limits on the home page', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);
    $GLOBALS['user']->update(['money' => 12.34, 'node_iplimit' => 3, 'node_speedlimit' => 50]);
    $home = fn (): string => (string) $this->get('/user')->getBody();

    expect($home())->toContain('12.34 元')->toContain('3 个')->toContain('50 Mbps')->toMatch('/(VIP|Lv\.) 1\b/');

    $GLOBALS['user']->update(['class' => 0, 'node_iplimit' => 0, 'node_speedlimit' => 0]);
    expect($home())->toMatch('/免费|普通用户/')->toMatch('/[不无]限制/')->not->toContain('0 个')->not->toContain('0 Mbps');
})->with('themes');

it('lists the formats people use', function (string $theme) {
    $GLOBALS['user'] = themeUser($theme);

    expect((string) $this->get('/user')->getBody())->toContain('/surge"')->not->toContain('json"')
        ->toMatch('~/loon">(?:<i [^>]*>send</i>)?\s*Loon\s*</button>~');
})->with('themes');

it('renders a page the theme lacks with another theme as a whole', function () {
    $theme = 'theme-test';
    $dir = BASE_PATH . '/local/views/' . $theme;
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/tos.tpl', '{include file="header.tpl"}');
    file_put_contents($dir . '/header.tpl', 'only-in-this-theme');
    $GLOBALS['user'] = themeUser($theme);

    try {
        $own = (string) $this->get('/tos')->getBody();
        $missing = (string) $this->get('/404')->getBody();
    } finally {
        unlink($dir . '/tos.tpl');
        unlink($dir . '/header.tpl');
        rmdir($dir);
    }

    expect($own)->toBe('only-in-this-theme')
        ->and($missing)->toContain('</html>')->not->toContain('only-in-this-theme');
});

it('uses the default theme for a user whose theme does not exist', function (string $stored) {
    siteSetting('theme', 'tabler');

    expect(View::getTheme(themeUser($stored)))->toBe('tabler');
})->with(['../', '../../', '', 'no-such-theme']);

it('names the pages each theme leaves to Tabler', function (string $theme) {
    $templates = static function (string $theme): array {
        $dir = BASE_PATH . '/resources/views/' . $theme . '/';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

        return array_map(static fn (SplFileInfo $file): string => substr($file->getPathname(), strlen($dir)), iterator_to_array($files, false));
    };
    $missing = array_diff($templates('tabler'), $templates($theme));

    if ($missing !== []) {
        fwrite(STDERR, $theme . ' lacks ' . implode(', ', $missing) . PHP_EOL);
    }

    expect($templates($theme))->not->toBeEmpty();
})->with('themes');

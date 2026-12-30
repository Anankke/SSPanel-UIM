<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldDatabase;
use App\Services\Import\OldGiftCard;
use App\Services\Import\OldTemplates;
use App\Services\Import\Xboard;
use App\Services\Purchase\Period;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Tests\Fixtures\OldPanel;
use Tests\Fixtures\OldV2board;

const XBOARD_NOW = 1798200000;

beforeEach(function () {
    $this->old = new OldV2board([
        'v2_user' => ['next_reset_at', 'device_limit'],
        'v2_plan' => ['prices', 'sell', 'device_limit'],
        'v2_server' => ['id', 'machine_id', 'enabled', 'rate_time_enable', 'rate_time_ranges', 'name', 'type'],
        'v2_server_machine' => ['id', 'token', 'is_active'],
        'v2_plugins' => ['id', 'type', 'is_enabled'],
        'v2_gift_card_template' => ['id', 'type', 'status', 'rewards', 'conditions', 'limits', 'special_config'],
        'v2_gift_card_code' => ['id', 'template_id', 'code', 'status', 'expires_at', 'usage_count', 'max_usage', 'created_at'],
    ]);
    $this->site = fn (array $settings = []): Xboard => new Xboard($this->old->db, $settings, XBOARD_NOW);
});

it('reads plans with prices in yuan', function () {
    $this->old->add('v2_plan', [
        'name' => 'VIP', 'transfer_enable' => 200, 'speed_limit' => 100, 'show' => 1, 'sell' => 1, 'renew' => 1, 'capacity_limit' => 0, 'device_limit' => 3,
        'prices' => '{"reset_traffic":5,"yearly":"99.9","monthly":10.55,"quarterly":0,"onetime":30}',
        'content' => "- {{transfer}} GB\n- {{speed}} Mbps，{{devices}} 台\n- 重置：{{reset_method}}",
    ], ['name' => 'not for sale', 'show' => 1, 'sell' => 0, 'renew' => 1, 'prices' => '[]', 'reset_traffic_method' => 2, 'content' => '{{devices}}']);
    [$vip, $other] = ($this->site)()->plans();

    expect(array_map(static fn (Period $period): array => [$period->days, $period->price], $vip->periods))->toBe([[30, '10.55'], [365, '99.90']])
        ->and($vip->reset_price)->toBe('5.00')
        ->and([$vip->lasting_price, $vip->is_sold, $vip->stock, $vip->device_limit, $vip->reset_days])->toBe(['30.00', true, 0, 3, 30])
        ->and($vip->description)->toBe("- 200 GB\n- 100 Mbps，3 台\n- 重置：按月")
        ->and([$other->periods, $other->lasting_price, $other->is_sold, $other->is_renewable, $other->stock, $other->reset_days])->toBe([[], null, false, true, -1, 0])
        ->and($other->description)->toBe('不限制');
});

it('reminds users only if the old site did', function (array $settings, string $days) {
    expect(($this->site)($settings)->settings()['expire_remind_days'])->toBe($days);
})->with([[[], '0'], [['remind_mail_enable' => '0'], '0'], [['remind_mail_enable' => '1'], '1']]);

it('reminds users of their traffic only where Xboard was told to', function (array $settings, string $mode) {
    expect(($this->site)($settings)->settings())->toMatchArray(['appName' => 'XBoard', 'notify_limit_mode' => $mode]);
})->with([[[], ''], [['remind_mail_enable' => '1'], 'per']]);

it('takes the logo along', function () {
    expect(($this->site)(['logo' => 'https://cdn.example.com/logo.png'])->settings()['site_logo'])->toBe('https://cdn.example.com/logo.png');
});

it('takes the time of the next reset as it is', function () {
    $account = ['email' => 'a@example.com', 'password' => 'x', 'uuid' => 'x', 'token' => 'x', 'balance' => 0];
    $this->old->add('v2_user', $account + ['expired_at' => XBOARD_NOW + 9, 'next_reset_at' => XBOARD_NOW + 5], $account + ['expired_at' => XBOARD_NOW + 9],
        $account + ['expired_at' => XBOARD_NOW - 9, 'next_reset_at' => XBOARD_NOW + 5]);

    expect(array_column(iterator_to_array(($this->site)()->users(), false), 'next_reset_at'))->toBe([XBOARD_NOW + 5, null, null]);
});

it('reads orders by the new names of the periods, and by the old ones that were left', function () {
    $this->old->add('v2_order', ...array_map(
        static fn (string $period): array => ['status' => 3, 'trade_no' => $period, 'period' => $period, 'total_amount' => 150],
        ['half_yearly', 'onetime', 'reset_traffic', 'month_price']
    ));
    $orders = iterator_to_array(($this->site)()->orders(), false);

    expect(array_map(static fn ($order): array => [$order->kind, $order->days, $order->price], $orders))
        ->toBe([['plan', 180, '1.50'], ['plan', 0, '1.50'], ['reset', 0, '1.50'], ['plan', 30, '1.50']]);
});

it('has the token in the path of its links', function (?string $setting, string $path) {
    expect(($this->site)(['subscribe_path' => $setting])->subscribePath())->toBe($path);
})->with([[null, '/s/{token}'], ['sub/me', '/sub/me/{token}']]);

it('brings the gift cards that one user can turn into whole yuan', function () {
    $template = static fn (array $set = []): array => $set + ['type' => 1, 'status' => 1, 'rewards' => '{"balance":1000,"transfer_enable":0}', 'conditions' => null, 'limits' => '[]'];
    $code = static fn (int $template, string $code, array $set = []): array => $set
        + ['template_id' => $template, 'code' => $code, 'status' => 0, 'usage_count' => 0, 'max_usage' => 1, 'created_at' => 7];
    $this->old->add('v2_gift_card_template',
        $template(),
        $template(['status' => 0]),
        $template(['rewards' => '{"balance":888}']),
        $template(['type' => 2, 'rewards' => '{"plan_id":1}']),
        $template(['conditions' => '{"new_user_only":true,"new_user_max_days":7}']),
        $template(['limits' => '{"max_use_per_user":1}']),
        $template(['special_config' => '{"festival_bonus":1.5}']),
        $template(['rewards' => '{"balance":1000,"invite_reward_rate":0.2}']),
        $template(['conditions' => '{"new_user_only":false,"new_user_max_days":7}', 'special_config' => '{"festival_bonus":1}']),
    );
    $this->old->add('v2_gift_card_code',
        $code(1, 'GCPLAIN'), $code(1, 'GCLAST', ['max_usage' => 3, 'usage_count' => 2, 'status' => 1]), $code(9, 'GCDEFAULTS'),
        $code(1, 'used', ['usage_count' => 1, 'status' => 1]), $code(1, 'expired', ['expires_at' => 5]), $code(1, 'off', ['status' => 3]), $code(2, 'template off'),
        $code(1, 'twice', ['max_usage' => 2]), $code(3, 'cents'), $code(4, 'plan'), $code(5, 'new users'), $code(6, 'limited'), $code(7, 'festival'), $code(8, 'inviter'),
    );
    $site = ($this->site)();

    expect($site->giftCards())->toEqual([new OldGiftCard('gcplain', 10, 7), new OldGiftCard('gclast', 10, 7), new OldGiftCard('gcdefaults', 10, 7)])
        ->and($site->leftBehind())->toBe(['礼品卡（只能用一次、不限条件、送整元余额的才带）' => 7]);
});

it('tells what only Xboard has and does not come along', function () {
    $this->old->db->getSchemaBuilder()->drop('v2_server');
    $panel = new OldPanel($this->old->db);
    $panel->addXboardNode('vmess', []);
    $this->old->add('v2_plugins', ['type' => 'feature', 'is_enabled' => 1], ['type' => 'payment', 'is_enabled' => 1], ['type' => 'feature', 'is_enabled' => 0]);
    $site = ($this->site)(['surplus_enable' => '0', 'email_host' => 'smtp.example.com']);

    expect(array_values($site->leftBehind()))->toBe([1]);
});

it('brings the rates by time of day to a site with the same clock', function (string $time_zone, array $ranges, int $left, int $warnings) {
    $this->old->db->getSchemaBuilder()->drop('v2_server');
    $panel = new OldPanel($this->old->db);
    $day = ['start' => '08:00', 'end' => '18:30', 'rate' => '0.5'];
    $panel->addXboardNode('vmess', ['rate_time_enable' => 1, 'rate_time_ranges' => [$day, ['start' => '23:00', 'end' => '02:00', 'rate' => 3]]]);
    $panel->addXboardNode('vmess', ['rate_time_enable' => 0, 'rate_time_ranges' => [$day]]);
    $before = date_default_timezone_get();
    date_default_timezone_set($time_zone);

    try {
        $site = ($this->site)();

        expect(array_column($site->nodes(), 'rate_ranges', 'id'))->toBe([1 => $ranges, 2 => []])
            ->and(array_sum($site->leftBehind()))->toBe($left)
            ->and(preg_grep('/^节点 vmess 1 的倍率时段 23:00-02:00 /u', $site->warnings()))->toHaveCount($warnings);
    } finally {
        date_default_timezone_set($before);
    }
})->with([
    ['Asia/Singapore', [['start' => '08:00', 'end' => '18:30', 'rate' => 0.5]], 0, 1],
    ['UTC', [], 1, 0],
]);

it('brings the token of the machine that runs a node', function () {
    $this->old->db->getSchemaBuilder()->drop('v2_server');
    $panel = new OldPanel($this->old->db);
    $panel->addXboardNode('vmess', ['machine_id' => 3, 'show' => 0]);
    $panel->addXboardNode('trojan', ['machine_id' => 3]);
    $panel->addXboardNode('vmess', ['machine_id' => 3, 'enabled' => 0]);
    $panel->addXboardNode('vmess', ['machine_id' => 4]);
    $panel->addXboardNode('vmess', []);
    $this->old->add('v2_server_machine', ['id' => 3, 'token' => 'three', 'is_active' => 1], ['id' => 4, 'token' => 'four', 'is_active' => 0]);
    $key = ['deployment' => 'xboard/machine-3', 'verifier' => hash('sha256', 'three')];

    expect(array_column(($this->site)()->nodes(), 'own_key', 'id'))->toEqual([1 => $key, 2 => $key, 3 => null, 4 => null, 5 => null]);
});

it('asks for the same Turnstile', function () {
    $keys = ['captcha_type' => 'turnstile', 'turnstile_site_key' => 'site', 'turnstile_secret_key' => 'secret'];

    expect(($this->site)($keys + ['captcha_enable' => '1'])->settings())->toMatchArray(['captcha_provider' => 'turnstile', 'turnstile_sitekey' => 'site',
        'turnstile_secret' => 'secret', 'enable_reg_captcha' => '1', 'enable_reset_password_captcha' => '1'])
        ->and(($this->site)($keys)->settings()['enable_reg_captcha'])->toBe('0')
        ->and(($this->site)(['captcha_enable' => '1', 'captcha_type' => 'recaptcha-v3'])->settings())->not->toHaveKey('captcha_provider');
});

it('turns off what Xboard kept from a machine', function () {
    $this->old->db->getSchemaBuilder()->drop('v2_server');
    $panel = new OldPanel($this->old->db);
    $panel->addXboardNode('vmess', ['enabled' => 0, 'machine_id' => 3]);
    $panel->addXboardNode('vmess', ['enabled' => 0]);
    $panel->addXboardNode('vmess', ['machine_id' => 3]);
    $site = ($this->site)();

    expect(array_column($site->nodes(), 'is_off', 'id'))->toBe([1 => true, 2 => false, 3 => false])
        ->and(implode("\n", $site->warnings()))->toContain('加回那台机器：vmess 1')->toContain('改成「停用」：vmess 2');
});

it('takes the template of the new core before that of the old one', function (array $templates, OldTemplates $own) {
    expect((new Xboard($this->old->db, [], XBOARD_NOW, $templates))->templates())->toEqual($own);
})->with([
    'the same for all' => [['clash' => 'mine', 'clashmeta' => 'mine', 'stash' => 'mine', 'surge' => ''], new OldTemplates('mine')],
    'one for each' => [
        ['clash' => 'old', 'clashmeta' => 'new', 'stash' => 'other', 'singbox' => '{}'],
        new OldTemplates('new', stash: 'other', others: ['旧内核的 Clash', 'sing-box']),
    ],
    'groups of sing-box that take some of the nodes' => [
        ['singbox' => '{"outbounds":[{"type":"selector","tag":"HK","include":"HK|香港","exclude":"/x2/","outbounds":["auto"]},{"type":"urltest","tag":"auto"},{"type":"direct"}]}'],
        new OldTemplates(sing_box: ['outbounds' => [
            ['outbounds' => ['auto', '{nodes:~^(?!.*(?:x2))(?=.*(?i:HK|香港))~us}'], 'type' => 'selector', 'tag' => 'HK'],
            ['outbounds' => ['{nodes}'], 'type' => 'urltest', 'tag' => 'auto'],
            ['type' => 'direct'],
        ]]),
    ],
    'one for an old sing-box' => [
        ['singbox' => '{"dns":{"servers":[{"address":"1.1.1.1"}]},"outbounds":[{"type":"selector","tag":"all"}]}'],
        new OldTemplates(others: ['sing-box']),
    ],
    'a group of sing-box with something to fall back on' => [
        ['singbox' => '{"outbounds":[{"type":"selector","tag":"HK","include":"HK","fallback":"auto"}]}'],
        new OldTemplates(others: ['sing-box']),
    ],
    'only for the old one' => [['clash' => 'old'], new OldTemplates('old')],
]);

describe('its database', function () {
    beforeEach(function () {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('xboard');
        mkdir($this->directory . '/.docker/.data', 0700, true);
        $this->file = $this->directory . '/.docker/.data/database.sqlite';
        $this->env = "DB_CONNECTION=sqlite\nDB_DATABASE=.docker/.data/database.sqlite\n";
        file_put_contents($this->directory . '/.env', $this->env);
        $this->fill = function (array $migrations, array $settings): void {
            touch($this->file);
            $manager = new DB();
            $manager->addConnection(['driver' => 'sqlite', 'database' => $this->file]);
            $db = $manager->getConnection();
            $db->getSchemaBuilder()->create('migrations', static fn (Blueprint $table) => $table->text('migration'));
            $db->getSchemaBuilder()->create('v2_settings', static function (Blueprint $table): void {
                $table->text('name');
                $table->text('value');
            });
            $db->getSchemaBuilder()->create('v2_subscribe_templates', static function (Blueprint $table): void {
                $table->text('name');
                $table->text('content')->nullable();
            });
            $db->table('v2_subscribe_templates')->insert([['name' => 'surge', 'content' => '[Proxy]'], ['name' => 'stash', 'content' => null]]);
            $db->table('migrations')->insert(array_map(static fn (string $name): array => ['migration' => $name], $migrations));

            foreach ($settings as $name => $value) {
                $db->table('v2_settings')->insert(['name' => $name, 'value' => $value]);
            }
        };
    });

    afterEach(function () {
        (new Filesystem())->deleteDirectory($this->directory);
    });

    it('is a file, with the settings in it', function () {
        ($this->fill)(['2026_04_22_000001_normalize_trojan_tls_settings'], ['server_token' => '0123', 'subscribe_path' => 'mine']);
        $site = OldDatabase::open($this->directory);

        expect($site)->toBeInstanceOf(Xboard::class)
            ->and([$site->serverToken(), $site->subscribePath()])->toBe(['0123', '/mine/{token}'])
            ->and($site->templates())->toEqual(new OldTemplates(surge: '[Proxy]'));

        rename($this->file, $this->directory . '/database.sqlite');

        expect(OldDatabase::open($this->directory)->serverToken())->toBe('0123');
    });

    it('sends mail as .env says until somebody has filled that in', function (array $settings, array $mail) {
        ($this->fill)(['2026_04_22_000001_normalize_trojan_tls_settings'], $settings);
        (new SQLite3($this->file))->exec('CREATE TABLE v2_payment (id INTEGER)');
        file_put_contents($this->directory . '/.env', $this->env . "MAIL_HOST=smtp.env.test\nMAIL_PORT=465\nMAIL_USERNAME=null\nMAIL_FROM_ADDRESS=a@env.test\n");

        expect(OldDatabase::open($this->directory)->settings())->toMatchArray($mail);
    })->with([
        [[], ['smtp_host' => 'smtp.env.test', 'smtp_port' => '465', 'smtp_username' => '', 'smtp_sender' => 'a@env.test', 'smtp_ssl' => '1']],
        [['email_host' => 'smtp.site.test', 'email_port' => '25'], ['smtp_host' => 'smtp.site.test', 'smtp_port' => '25', 'smtp_sender' => '', 'smtp_ssl' => '0']],
    ]);

    it('has to be of a recent version', function () {
        ($this->fill)(['2025_01_05_131425_create_v2_server_table'], []);

        expect(fn () => OldDatabase::open($this->directory))->toThrow(ImportRefused::class, '更新到最新版');
    });

    it('comes with what the running site has not put into the file yet', function () {
        ($this->fill)(['2026_04_22_000001_normalize_trojan_tls_settings'], []);
        $running = new SQLite3($this->file);
        $running->exec('PRAGMA journal_mode=WAL');
        $running->exec("INSERT INTO v2_settings (name, value) VALUES ('server_token', 'latest')");

        expect(OldDatabase::open($this->directory)->serverToken())->toBe('latest');

        mkdir($this->directory . '/copy');
        copy($this->directory . '/.env', $this->directory . '/copy/.env');
        copy($this->file, $this->directory . '/copy/database.sqlite');
        ob_start();
        OldDatabase::open($this->directory . '/copy');

        expect(ob_get_clean())->toContain('database.sqlite-wal');

        copy($this->file . '-shm', $this->directory . '/copy/database.sqlite-shm');

        expect(fn () => OldDatabase::open($this->directory . '/copy'))->toThrow(ImportRefused::class, '-wal 没有一起拷来');
    });

    it('has to be there', function () {
        expect(fn () => OldDatabase::open($this->directory))->toThrow(ImportRefused::class, '读不到旧站的 .docker/.data/database.sqlite');
    });
});

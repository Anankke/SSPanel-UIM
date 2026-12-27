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
        'v2_server' => ['id', 'machine_id', 'enabled', 'rate_time_enable', 'type'],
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

it('reminds users only if the old site did', function (array $settings, string $days, array $left) {
    $this->old->add('v2_user', ['remind_expire' => 0]);
    $site = ($this->site)($settings);

    expect($site->settings()['expire_remind_days'])->toBe($days)
        ->and(array_values($site->leftBehind()))->toBe($left);
})->with([[[], '0', []], [['remind_mail_enable' => '0'], '0', []], [['remind_mail_enable' => '1'], '1', [1]]]);

it('reminds users of their traffic only where Xboard was told to', function (array $settings, string $mode) {
    expect(($this->site)($settings)->settings())->toMatchArray(['appName' => 'XBoard', 'notify_limit_mode' => $mode]);
})->with([[[], ''], [['remind_mail_enable' => '1'], 'per']]);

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
    $panel->addXboardNode('vmess', ['machine_id' => 1, 'rate_time_enable' => 1]);
    $panel->addXboardNode('vmess', ['machine_id' => 1, 'enabled' => 0]);
    $this->old->add('v2_plugins', ['type' => 'feature', 'is_enabled' => 1], ['type' => 'payment', 'is_enabled' => 1], ['type' => 'feature', 'is_enabled' => 0]);
    $site = ($this->site)(['surplus_enable' => '0']);

    expect(array_values($site->leftBehind()))->toBe([1, 1])
        ->and($site->warnings())->toHaveCount(1)
        ->and($site->warnings()[0])->toStartWith('1 个节点');
});

it('takes the template of the new core before that of the old one', function (array $templates, OldTemplates $own) {
    expect((new Xboard($this->old->db, [], XBOARD_NOW, $templates))->templates())->toEqual($own);
})->with([
    'the same for all' => [['clash' => 'mine', 'clashmeta' => 'mine', 'stash' => 'mine', 'surge' => ''], new OldTemplates('mine')],
    'one for each' => [
        ['clash' => 'old', 'clashmeta' => 'new', 'stash' => 'other', 'singbox' => '{}'],
        new OldTemplates('new', others: ['旧内核的 Clash', 'Stash', 'sing-box']),
    ],
    'only for the old one' => [['clash' => 'old'], new OldTemplates('old')],
]);

describe('its database', function () {
    beforeEach(function () {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('xboard');
        mkdir($this->directory . '/.docker/.data', 0700, true);
        $this->file = $this->directory . '/.docker/.data/database.sqlite';
        file_put_contents($this->directory . '/.env', "DB_CONNECTION=sqlite\nDB_DATABASE=.docker/.data/database.sqlite\n");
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

    it('has to be of a recent version', function () {
        ($this->fill)(['2025_01_05_131425_create_v2_server_table'], []);

        expect(fn () => OldDatabase::open($this->directory))->toThrow(ImportRefused::class, '更新到最新版');
    });

    it('has to be there', function () {
        expect(fn () => OldDatabase::open($this->directory))->toThrow(ImportRefused::class, '读不到旧站的 .docker/.data/database.sqlite');
    });
});

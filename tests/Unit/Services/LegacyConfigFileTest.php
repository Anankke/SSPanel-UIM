<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use App\Services\LegacyConfigFile;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    (new Config())->whereIn('item', ['appName', 'enable_kill', 'jump_delay', 'mail_filter_list', 'notify_limit_mode', 'theme'])->delete();
    $this->env = $_ENV;
    $_ENV = [
        ...$_ENV,
        'appName' => 'My Panel',
        'enable_kill' => true,
        'jump_delay' => 5,
        'mail_filter_list' => ['a.example', 'b.example'],
        'notify_limit_mode' => false,
        'reg_mode' => 'not a setting that the file ever had',
    ];
    shippedSettings([]);
    $this->import = function (): string {
        ob_start();
        (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();

        return ob_get_clean();
    };
});

afterEach(function () {
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

function legacySettings(): array
{
    return array_map(Config::obtain(...), ['appName', 'enable_kill', 'jump_delay', 'mail_filter_list', 'notify_limit_mode', 'theme']);
}

const LEGACY_SETTINGS = ['My Panel', true, 5, ['a.example', 'b.example'], '', 'tabler'];

it('goes by .config.php until the settings are in the table, and by the table from then on', function () {
    expect(legacySettings())->toBe(LEGACY_SETTINGS)
        ->and(Config::obtain('reg_mode'))->not->toContain('not a setting');

    ($this->import)();
    $_ENV['appName'] = 'Changed in the file';
    shippedSettings([]);
    $output = ($this->import)();

    expect(legacySettings())->toBe(LEGACY_SETTINGS)
        ->and($output)->toContain('.config.php 里的 appName、')->toContain('已不起作用');
});

it('moves the settings of .config.php into the table when xcat Update asks for it', function () {
    ($this->import)();
    Config::set('appName', 'From an upgrade that was rolled back');

    expect(LegacyConfigFile::adopt())->toContain('appName', 'enable_kill')->not->toContain('theme', 'reg_mode')
        ->and(legacySettings())->toBe(LEGACY_SETTINGS);

    $_ENV = $this->env;
    shippedSettings([]);
    expect(legacySettings())->toBe(LEGACY_SETTINGS);
});

it('leaves the login tied to address and device on a site that has users and did not say so', function () {
    $binding = ['enable_login_bind_ip', 'enable_login_bind_device'];
    $import = function () use ($binding): array {
        (new Config())->whereIn('item', $binding)->delete();
        shippedSettings([]);
        ($this->import)();

        return array_map(Config::obtain(...), $binding);
    };
    unset($_ENV['enable_login_bind_ip'], $_ENV['enable_login_bind_device']);

    nodeApiUser();
    expect($import())->toBe([true, true]);

    $_ENV['enable_login_bind_device'] = false;
    expect($import())->toBe([true, false]);

    unset($_ENV['enable_login_bind_device']);
    User::query()->delete();
    expect($import())->toBe([false, false]);
});

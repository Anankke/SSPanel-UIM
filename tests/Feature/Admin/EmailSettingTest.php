<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;

require_once __DIR__ . '/../../../app/predefine.php';

beforeEach(function () {
    DB::connection()->beginTransaction();

    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();

    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('keeps the Mailkube settings out of the public config', function () {
    expect(array_intersect(
        array_keys(Config::getPublicConfig()),
        ['mailkube_api_key', 'mailkube_from']
    ))->toBeEmpty();
});

it('saves the Mailkube settings from the email settings page', function () {
    $changes = [
        'email_driver' => 'mailkube',
        'mailkube_api_key' => 'mk_test_key',
        'mailkube_from' => 'Panel <panel@example.com>',
    ];
    // The page posts every email setting as the string its input holds.
    $form = array_map(
        static fn (bool|int|string $value): string => is_bool($value) === true ? (string) (int) $value : (string) $value,
        Config::getClass('email')
    );

    $response = $this->post('/admin/setting/email', array_merge($form, $changes));

    expect(json_decode((string) $response->getBody(), true))->toMatchArray(['ret' => 1]);

    foreach ($changes as $item => $value) {
        expect(Config::obtain($item))->toBe($value);
    }

    expect((int) Config::obtain('mail_settings_changed_at'))->toEqualWithDelta(time(), 5);
});

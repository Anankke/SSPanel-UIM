<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use App\Services\Mail;

require_once __DIR__ . '/../../../app/predefine.php';

beforeEach(function () {
    DB::connection()->beginTransaction();

    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();

    Config::set('email_driver', 'mailkube');
    Config::set('mailkube_api_key', 'mk_test_key');
    Config::set('mailkube_from', 'SSPanel <noreply@example.com>');

    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;

    [$this->server, $this->serverPipes, $this->serverPort] =
        startTestServer(BASE_PATH . '/tests/Fixtures/mailkube-router.php');
    putenv('MAILKUBE_BASE_URL=http://127.0.0.1:' . $this->serverPort . '/mta/v1/');
});

afterEach(function () {
    putenv('MAILKUBE_BASE_URL');
    stopTestServer($this->server, $this->serverPipes);

    if (is_file(emailSettingStubLog($this->serverPort))) {
        unlink(emailSettingStubLog($this->serverPort));
    }

    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

function emailSettingStubLog(int $port): string
{
    return sys_get_temp_dir() . '/mailkube-stub-' . $port . '.log';
}

function emailSettingStubRequests(int $port): array
{
    return array_map(
        static fn (string $line): array => json_decode($line, true),
        file(emailSettingStubLog($port), FILE_IGNORE_NEW_LINES)
    );
}

it('keeps the Mailkube settings out of the public config', function () {
    expect(array_intersect(
        array_keys(Config::getPublicConfig()),
        ['mailkube_api_key', 'mailkube_from', 'mailkube_user_agent']
    ))->toBeEmpty();
});

it('sends the admin test email through the Mailkube API', function () {
    $response = $this->post('/admin/setting/test/email', ['recipient' => 'user@example.com']);

    expect(json_decode((string) $response->getBody(), true))
        ->toMatchArray(['ret' => 1, 'msg' => '测试邮件发送成功']);

    $requests = emailSettingStubRequests($this->serverPort);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]['method'])->toBe('POST')
        ->and($requests[0]['path'])->toBe('/mta/v1/emails')
        ->and($requests[0]['authorization'])->toBe('Bearer mk_test_key')
        ->and($requests[0]['user_agent'])->toEndWith(' sspanel-uim/' . VERSION)
        ->and($requests[0]['body'])->toEqual([
            'from' => 'SSPanel <noreply@example.com>',
            'to' => 'user@example.com',
            'subject' => '测试邮件',
            'html' => Mail::genHtml('test.tpl', []),
        ]);
});

it('reports the error the Mailkube API returns on the test email', function () {
    Config::set('mailkube_api_key', 'mk_revoked_key');

    $response = $this->post('/admin/setting/test/email', ['recipient' => 'user@example.com']);

    expect(json_decode((string) $response->getBody(), true))
        ->toMatchArray(['ret' => 0, 'msg' => '测试邮件发送失败 API key is invalid.']);
});

it('saves the Mailkube settings from the email settings page', function () {
    Config::set('email_driver', 'resend');
    $changes = [
        'email_driver' => 'mailkube',
        'mailkube_api_key' => 'mk_test_key',
        'mailkube_from' => 'Panel <panel@example.com>',
        'mailkube_user_agent' => 'my-panel/2.0',
    ];
    // The page posts every email setting as the string its input holds.
    $form = array_map(
        static fn (bool|int|string $value): string => (string) (is_bool($value) ? (int) $value : $value),
        Config::getClass('email')
    );

    $response = $this->post('/admin/setting/email', array_merge($form, $changes));

    expect(json_decode((string) $response->getBody(), true))->toMatchArray(['ret' => 1]);

    foreach ($changes as $item => $value) {
        expect(Config::obtain($item))->toBe($value);
    }

    $this->post('/admin/setting/test/email', ['recipient' => 'user@example.com']);
    $requests = emailSettingStubRequests($this->serverPort);

    expect($requests[0]['user_agent'])->toEndWith(' my-panel/2.0')
        ->and($requests[0]['body']['from'])->toBe('Panel <panel@example.com>');
});

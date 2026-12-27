<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\Config;
use App\Models\SysLog;
use App\Models\User;
use App\Services\DB;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\MailLab;

function mailFailureActAs(bool $admin): void
{
    $user = new User();
    $user->isLogin = $admin;
    $user->is_admin = $admin ? 1 : 0;
    $GLOBALS['user'] = $user;
}

function mailFailureUser(): string
{
    $user = new User();
    $user->email = 'mail-failure-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->user_name = 'mail failure';
    $user->pass = 'x';
    $user->api_token = bin2hex(random_bytes(16));
    $user->port = random_int(20000, 60000);
    $user->passwd = bin2hex(random_bytes(8));
    $user->uuid = Ramsey\Uuid\Uuid::uuid4()->toString();
    $user->save();

    return $user->email;
}

/**
 * Breaks sending: nothing listens on the SMTP port, or the driver raises an Error over a setting of the wrong type.
 */
function mailFailureBreak(string $how): void
{
    $driver = $how === 'exception' ? 'smtp' : 'resend';

    foreach (MailLab::job($driver, MailLab::closedPort())['config'] as $item => $value) {
        Config::set($item, $value);
    }

    if ($how === 'error') {
        (new Config())->where('item', 'resend_from')->update(['type' => 'array', 'value' => '[]']);
    }
}

function mailFailureBody(ResponseInterface $response): array
{
    expect($response->getStatusCode())->toBe(200);

    return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    $this->previousUser = $GLOBALS['user'] ?? null;

    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();
    Config::set('email_request_ip_limit', 1000);
    Config::set('reg_email_verify', 1);
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('tells the admin why the test mail was not sent', function (string $how) {
    mailFailureBreak($how);
    mailFailureActAs(true);

    $body = mailFailureBody($this->post('/admin/setting/test/email', ['recipient' => 'user@example.com']));
    $log = (new SysLog())->orderBy('id', 'desc')->first();

    expect($body['ret'])->toBe(0)
        ->and($body['msg'])->toStartWith('测试邮件发送失败 ')
        ->and(strlen($body['msg']))->toBeGreaterThan(strlen('测试邮件发送失败 '))
        ->and($log->channel)->toBe('admin')
        ->and($log->message)->toContain(substr($body['msg'], strlen('测试邮件发送失败 ')));
})->with(['exception', 'error']);

it('tests the settings of the form, saved or not', function () {
    Config::set('email_driver', 'none');
    mailFailureActAs(true);
    $form = [...MailLab::job('smtp', MailLab::closedPort())['config'], 'smtp_password' => 'not-saved-yet'];

    $body = mailFailureBody($this->post('/admin/setting/test/email', ['recipient' => 'user@example.com', ...$form]));

    expect($body['msg'])->toStartWith('测试邮件发送失败 ')
        ->and(Config::obtain('email_driver'))->toBe('none')
        ->and(Config::obtain('smtp_password'))->toBe('')
        ->and((int) Config::obtain('mail_failures'))->toBe(0);

    foreach ($form as $item => $value) {
        Config::set($item, $value);
    }

    mailFailureBody($this->post('/admin/setting/test/email', ['recipient' => 'user@example.com', ...$form]));
    expect((int) Config::obtain('mail_failures'))->toBe(1);
});

it('answers a password reset the same whether the address is unknown or the mail was not sent', function (string $how) {
    mailFailureBreak($how);
    mailFailureActAs(false);
    $unknown = mailFailureBody($this->post('/password/reset', ['email' => 'nobody-' . bin2hex(random_bytes(6)) . '@example.com']));
    $logged = (new SysLog())->where('channel', 'auth')->count();
    $email = mailFailureUser();

    expect(mailFailureBody($this->post('/password/reset', ['email' => $email])))->toBe($unknown)
        ->and((new SysLog())->where('channel', 'auth')->count())->toBe($logged + 1)
        ->and((new SysLog())->orderBy('id', 'desc')->first()->message)->toContain($email);
})->with(['exception', 'error']);

it('tells a new user that the verification mail was not sent', function (string $how) {
    mailFailureBreak($how);
    mailFailureActAs(false);
    $email = 'new-' . bin2hex(random_bytes(6)) . '@example.com';

    expect(mailFailureBody($this->post('/auth/send', ['email' => $email])))
        ->toBe(['ret' => 0, 'msg' => '邮件发送失败，请联系网站管理员。'])
        ->and((new SysLog())->orderBy('id', 'desc')->first()->message)->toContain($email);
})->with(['exception', 'error']);

it('lists the failure in the system log', function () {
    mailFailureBreak('exception');
    mailFailureActAs(true);
    $this->post('/admin/setting/test/email', ['recipient' => '收件人']);

    $rows = mailFailureBody($this->post('/admin/syslog/ajax', [
        'draw' => '1',
        'start' => '0',
        'length' => '10',
        'search' => ['value' => ''],
    ]))['syslogs']['data'];

    expect($rows[0]['channel'])->toBe('管理员')
        ->and($rows[0]['level'])->toBe('NOTICE')
        ->and($rows[0]['message'])->toStartWith('邮件发送失败 (test');
});

it('says so when the site has no mail service', function () {
    Config::set('email_driver', 'none');
    mailFailureActAs(true);
    $test = mailFailureBody($this->post('/admin/setting/test/email', ['recipient' => 'user@example.com']));
    mailFailureActAs(false);
    $code = mailFailureBody($this->post('/auth/send', ['email' => 'no-mail-' . bin2hex(random_bytes(6)) . '@example.com']));

    expect($test['ret'])->toBe(0)
        ->and($test['msg'])->toContain('没有选择邮件服务')
        ->and($code['ret'])->toBe(0)
        ->and($code['msg'])->toContain('没有配置发信');
});

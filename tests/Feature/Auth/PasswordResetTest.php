<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\View;
use Illuminate\Database\MySqlConnection;
use Psr\Http\Message\ResponseInterface;
use Tests\Fixtures\MailLab;

const PASSWORD_LINK_EXPIRED = '这个重置链接已经失效或用过，请重新发送邮件';

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = null;
    $this->lab = new MailLab();
    $this->port = $this->lab->serve(['type' => 'smtp']);

    foreach (MailLab::job('smtp', $this->port)['config'] + ['email_request_ip_limit' => 1000] as $item => $value) {
        Config::set($item, $value);
    }
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    $this->lab->close();
    DB::connection()->rollBack();
});

it('sends the reset link to the address on the account', function (string $written) {
    if ($written === 'exámple.com' && ! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Only MariaDB and MySQL take á for a.');
    }

    $address = paymentUser('0')->email;
    $redis = (new Cache())->initRedis();
    $before = $redis->keys('password_reset:*');

    $response = $this->post('/password/reset', ['email' => str_replace('example.com', $written, $address)]);
    $links = array_values(array_diff($redis->keys('password_reset:*'), $before));

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(1)
        ->and(array_map($redis->get(...), $links))->toBe([$address])
        ->and($this->lab->events($this->port))->toBe(['connection', "delivered {$address}"]);
})->with(['example.com', 'EXAMPLE.com', 'exámple.com']);

it('says that a link no longer works and offers another one', function (string $theme) {
    Config::set('theme', $theme);
    View::$beginTime = microtime(true);
    $expired = $this->get('/password/token/no-such-token');

    expect($expired->getStatusCode())->toBe(200)
        ->and((string) $expired->getBody())->toContain(PASSWORD_LINK_EXPIRED)->toContain('hx-post="/password/reset"')
        ->and((string) $this->get('/password/reset')->getBody())->toContain('</html>')->not->toContain(PASSWORD_LINK_EXPIRED);
})->with(['tabler', 'material']);

it('replaces the connection password and UUID together with the subscription link', function (bool $forced) {
    Config::set('enable_forced_replacement', (int) $forced);
    $user = paymentUser('0');
    $user->passwd = bin2hex(random_bytes(8));
    $user->save();
    $token = bin2hex(random_bytes(32));
    $redis = (new Cache())->initRedis();
    $redis->setex('password_reset:' . $token, 60, $user->email);
    $reset = fn (): ResponseInterface => $this->post('/password/token', [
        'token' => $token,
        'password' => 'a new password',
        'confirm_password' => 'a new password',
    ]);
    $done = $reset();

    expect(json_decode((string) $done->getBody(), true)['ret'])->toBe(1)
        ->and($done->getHeaderLine('HX-Redirect'))->toBe('/auth/login')
        ->and(json_decode((string) $reset()->getBody(), true))->toBe(['ret' => 0, 'msg' => PASSWORD_LINK_EXPIRED]);

    $after = User::find($user->id);

    expect($after->passwd !== $user->passwd)->toBe($forced)
        ->and($after->uuid !== $user->uuid)->toBe($forced)
        ->and($after->api_token)->not->toBe($user->api_token);
})->with(['replacement on' => true, 'replacement off' => false]);

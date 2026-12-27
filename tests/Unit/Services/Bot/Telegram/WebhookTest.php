<?php

declare(strict_types=1);

use App\Controllers\Admin\Setting\ImController;
use App\Models\Config;
use App\Services\Bot\Telegram\Webhook;
use App\Services\DB;
use App\Services\Health;
use App\Services\View;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Tests\Fixtures\TelegramApiSpy;

const WEBHOOK_HERE = 'https://panel.example/callback/telegram';

function webhookSave(array $changes): array
{
    $form = [...Config::where('class', 'im')->pluck('value', 'item')->all(), 'group_id_allowed_to_join' => '', ...$changes];
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))->createServerRequest('POST', '/admin/setting/im')->withParsedBody($form);
    $response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

    return json_decode((string) (new ImController())->save($request, $response, [])->getBody(), true);
}

function webhookReset(): array
{
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))->createServerRequest('POST', '/admin/setting/im/reset_webhook_token/telegram');
    $response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

    return json_decode((string) (new ImController())->resetWebhookToken($request, $response, ['type' => 'telegram'])->getBody(), true);
}

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    TelegramApiSpy::install();
    $this->env = $_ENV;
    $_ENV['baseUrl'] = $_ENV['callbackUrl'] = 'https://panel.example';
    $this->user = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new App\Models\User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->theme = 'tabler';
    View::$beginTime = microtime(true);
});

afterEach(function () {
    $_ENV = $this->env;
    $GLOBALS['user'] = $this->user;
    DB::connection()->rollBack();
    Config::reload();
});

it('sets the bot up when its token is saved', function () {
    $result = webhookSave(['telegram_token' => ' ' . TelegramApiSpy::TOKEN . ' ', 'telegram_bot' => '_bot', 'telegram_chatid' => '-5']);

    expect($result['ret'])->toBe(1)
        ->and($result['msg'])->toStartWith('保存成功，Telegram 机器人已接到本站')
        ->and($result['data'])->toBe([
            'telegram_token' => TelegramApiSpy::TOKEN,
            'telegram_webhook_token' => TelegramApiSpy::$webhookSecret,
            'telegram_bot' => 'test_bot',
        ])
        ->and(TelegramApiSpy::$webhookUrl)->toBe(WEBHOOK_HERE)
        ->and(TelegramApiSpy::$webhookSecret)->toMatch('/^[0-9a-f]{32}$/')
        ->and(Config::obtain('telegram_webhook_token'))->toBe(TelegramApiSpy::$webhookSecret)
        ->and(Health::telegram())->toBe(['status' => 'ok', 'text' => '已接到本站']);

    TelegramApiSpy::$calls = [];
    // From a page that was opened before
    $again = webhookSave(['telegram_webhook_token' => '', 'telegram_bot' => '_bot']);

    expect($again)->toBe(['ret' => 1, 'msg' => '保存成功', 'data' => $result['data']])
        ->and(TelegramApiSpy::$calls)->toBe([]);
});

it('says what went wrong and saves the rest', function (array $telegram, string $token, string $url, string $why) {
    foreach ($telegram as $property => $value) {
        TelegramApiSpy::$$property = $value;
    }

    $_ENV['callbackUrl'] = $url;
    $result = webhookSave(['telegram_token' => $token, 'slack_channel_id' => 'C1']);

    expect($result['ret'])->toBe(1)
        ->and($result['msg'])->toStartWith('保存成功，但 Telegram 机器人没有接好：')->toContain($why)
        ->and(Config::obtain('telegram_token'))->toBe($token)
        ->and(Config::obtain('telegram_webhook_token'))->toBe('')
        ->and(Config::obtain('slack_channel_id'))->toBe('C1')
        ->and(Health::telegram()['status'])->toBe('warning')
        ->and(Health::telegram()['text'])->toContain($why);
})->with([
    'wrong token' => [[], '123456:wrong', 'https://panel.example', 'Telegram 不认这个 Bot Token'],
    'unreachable' => [['reachable' => false], TelegramApiSpy::TOKEN, 'https://panel.example', '连不上 api.telegram.org'],
    'no https' => [[], TelegramApiSpy::TOKEN, 'http://panel.example', 'http://panel.example/callback/telegram 不是 https'],
    'address refused' => [['refusal' => 'Bad Request: bad webhook: Failed to resolve host'], TelegramApiSpy::TOKEN, 'https://panel.example', 'Failed to resolve host'],
    'bot of another program' => [['webhookUrl' => 'https://shop.example/hook'], TelegramApiSpy::TOKEN, 'https://panel.example', '接在 shop.example 上'],
]);

it('connects the bot of a site that never did, once', function (string $secret) {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Config::set('telegram_webhook_token', $secret);

    expect(Webhook::isUnknown())->toBeTrue()
        ->and(Health::telegram()['status'])->toBe('ok');

    Webhook::adopt();

    expect(TelegramApiSpy::$webhookUrl)->toBe(WEBHOOK_HERE)
        ->and(TelegramApiSpy::$webhookSecret)->toBe(Config::obtain('telegram_webhook_token'))
        ->and(TelegramApiSpy::$webhookSecret)->toMatch($secret === '' ? '/^[0-9a-f]{32}$/' : "/^{$secret}$/")
        ->and(Config::obtain('telegram_bot'))->toBe('test_bot')
        ->and(Webhook::isUnknown())->toBeFalse()
        ->and(Health::telegram())->toBe(['status' => 'ok', 'text' => '已接到本站']);
})->with(['', 'old-secret']);

it('leaves a bot that sends somewhere as it is', function (string $url, string $status) {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Config::set('telegram_webhook_token', 'old-secret');
    TelegramApiSpy::$webhookUrl = $url;
    Webhook::adopt();

    expect(TelegramApiSpy::$calls)->toBe(['getMe', 'getWebhookInfo'])
        ->and(TelegramApiSpy::$webhookUrl)->toBe($url)
        ->and(Webhook::isUnknown())->toBeFalse()
        ->and(Health::telegram()['status'])->toBe($status)
        ->and(Health::telegram()['text'])->not->toContain('old-secret');
})->with([
    'here' => [WEBHOOK_HERE, 'ok'],
    'here, connected by an earlier release' => [WEBHOOK_HERE . '?token=old-secret', 'ok'],
    'elsewhere' => ['https://shop.example/hook', 'warning'],
]);

it('leaves a bot whose messages another program polls', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    TelegramApiSpy::$polled = true;
    Webhook::adopt();

    expect(TelegramApiSpy::$calls)->not->toContain('setWebhook')
        ->and(Webhook::isUnknown())->toBeFalse()
        ->and(Config::obtain('telegram_webhook_token'))->toBe('')
        ->and(Health::telegram()['text'])->toContain('有别的程序在用 getUpdates')
        ->and(Webhook::connect(true))->toBe('')
        ->and(TelegramApiSpy::$webhookUrl)->toBe(WEBHOOK_HERE);
});

it('does not try again by itself', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    TelegramApiSpy::$reachable = false;
    Webhook::adopt();

    expect(Webhook::isUnknown())->toBeFalse()
        ->and(Health::telegram()['status'])->toBe('warning')
        ->and(Health::telegram()['text'])->toContain('连不上');
});

it('does not ask Telegram while it cannot keep the answer', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Config::where('item', 'telegram_webhook')->delete();
    Config::reload();
    Webhook::adopt();

    expect(TelegramApiSpy::$calls)->toBe([]);
});

it('takes the bot of another program only when told to', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    TelegramApiSpy::$webhookUrl = 'https://shop.example/hook';

    expect(Webhook::connect())->toContain('接在 shop.example 上')
        ->and(TelegramApiSpy::$webhookUrl)->toBe('https://shop.example/hook')
        ->and(Webhook::connect(true))->toBe('')
        ->and(TelegramApiSpy::$webhookUrl)->toBe(WEBHOOK_HERE);
});

it('says so when the callback address has changed', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Webhook::connect();
    $_ENV['callbackUrl'] = 'https://hooks.example';

    expect(Health::telegram()['status'])->toBe('warning')
        ->and(Health::telegram()['text'])->toContain('接在 panel.example 上')->toContain('https://hooks.example/callback/telegram')
        ->and(Webhook::connect(true))->toBe('')
        ->and(Health::telegram()['status'])->toBe('ok');
});

it('keeps the secret until Telegram has the new one', function () {
    Config::set('telegram_token', TelegramApiSpy::TOKEN);
    Config::set('telegram_webhook_token', 'old-secret');
    TelegramApiSpy::$webhookUrl = WEBHOOK_HERE . '?token=old-secret';
    TelegramApiSpy::$reachable = false;

    expect(webhookReset()['ret'])->toBe(0)
        ->and(Config::obtain('telegram_webhook_token'))->toBe('old-secret');

    TelegramApiSpy::$reachable = true;

    expect(webhookReset()['ret'])->toBe(1)
        ->and(TelegramApiSpy::$webhookUrl)->toBe(WEBHOOK_HERE)
        ->and(TelegramApiSpy::$webhookSecret)->not->toBe('old-secret')
        ->and(Config::obtain('telegram_webhook_token'))->toBe(TelegramApiSpy::$webhookSecret);
});

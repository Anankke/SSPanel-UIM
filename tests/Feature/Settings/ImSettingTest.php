<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Controllers\Admin\Setting\ImController;
use App\Models\Config;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\View;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Slim\Http\Response;

function imSettingResponse(): Response
{
    $factory = new HttpFactory();

    return (new DecoratedResponseFactory($factory, $factory))->createResponse();
}

function imSettingShownGroups(): string
{
    $request = (new DecoratedServerRequestFactory(new HttpFactory()))->createServerRequest('GET', '/admin/setting/im');
    $page = (string) (new ImController())->index($request, imSettingResponse(), [])->getBody();
    preg_match('/id="group_id_allowed_to_join"[^>]*\svalue="([^"]*)"/', $page, $matches);

    return $matches[1];
}

function imSettingSaveGroups(string $groups): array
{
    $form = Config::where('class', 'im')->pluck('value', 'item')->all();
    $form['group_id_allowed_to_join'] = $groups;
    $request = (new DecoratedServerRequestFactory(new HttpFactory()))
        ->createServerRequest('POST', '/admin/setting/im')
        ->withParsedBody($form);

    return json_decode((string) (new ImController())->save($request, imSettingResponse(), [])->getBody(), true);
}

beforeEach(function () {
    DB::connection()->beginTransaction();
    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    $user = new User();
    $user->isLogin = true;
    $user->theme = 'tabler';
    $user->email = 'im-setting@example.com';
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    View::$beginTime = $this->previousBeginTime;
    DB::connection()->rollBack();
});

dataset('stored_groups', [
    'integer IDs' => ['[-1001234567890,-1009876543210]', '-1001234567890,-1009876543210', [-1001234567890, -1009876543210]],
    'string IDs' => ['["-1001234567890"]', '-1001234567890', [-1001234567890]],
    'a single ID saved without brackets' => ['-1001234567890', '-1001234567890', [-1001234567890]],
    'empty list' => ['[]', '', []],
    'the word an earlier version saved' => ['Array', '', []],
    'empty string' => ['', '', []],
]);

it('shows the allowed Telegram groups as a comma separated list', function (string $stored, string $shown) {
    Config::set('group_id_allowed_to_join', $stored);

    expect(imSettingShownGroups())->toBe($shown);
})->with('stored_groups');

it('keeps the allowed Telegram groups when the page is saved unchanged', function (string $stored, string $shown, array $groups) {
    Config::set('group_id_allowed_to_join', $stored);

    expect(Config::obtain('group_id_allowed_to_join'))->toEqual($groups)
        ->and(imSettingSaveGroups(imSettingShownGroups())['ret'])->toBe(1)
        ->and(Config::obtain('group_id_allowed_to_join'))->toBe($groups);
})->with('stored_groups');

it('accepts spaces around the allowed Telegram groups', function () {
    expect(imSettingSaveGroups(' -1001234567890, -1009876543210 ')['ret'])->toBe(1)
        ->and(Config::obtain('group_id_allowed_to_join'))->toBe([-1001234567890, -1009876543210]);
});

it('refuses an allowed Telegram group that is not an integer and names it', function () {
    Config::set('group_id_allowed_to_join', [-1001234567890]);

    $result = imSettingSaveGroups('-1009876543210,@my_group');

    expect($result['ret'])->toBe(0)
        ->and($result['msg'])->toContain('@my_group')
        ->and($result['msg'])->not->toContain('-1009876543210')
        ->and(Config::obtain('group_id_allowed_to_join'))->toBe([-1001234567890]);
});

it('offers the ID of the group the bot was last asked in', function (string $theme) {
    $GLOBALS['user']->theme = $theme;
    $redis = (new Cache())->initRedis();
    $page = function (): string {
        $request = (new DecoratedServerRequestFactory(new HttpFactory()))->createServerRequest('GET', '/admin/setting/im');

        return (string) (new ImController())->index($request, imSettingResponse(), [])->getBody();
    };

    $redis->del('telegram_group');
    expect($page())->not->toContain('填入「');

    $redis->set('telegram_group', '{"id":-1001234567890,"title":"Panel <b>"}');
    expect($page())->toContain('填入「Panel &lt;b&gt;」')->toContain('data-id="-1001234567890"');
    $redis->del('telegram_group');
})->with(['tabler', 'material']);

it('reads the active payment gateways as they were saved', function (array $gateways) {
    Config::set('payment_gateway', $gateways);

    expect(Config::obtain('payment_gateway'))->toBe($gateways)
        ->and(Config::getClass('billing')['payment_gateway'])->toBe($gateways)
        ->and(Config::getPublicConfig()['payment_gateway'])->toBe($gateways);
})->with([
    'two gateways' => [['f2f', 'epay']],
    'none' => [[]],
]);

it('reads the Slack channel ID as it was saved', function () {
    Config::set('slack_channel_id', 'C0123ABCD');

    expect(Config::obtain('slack_channel_id'))->toBe('C0123ABCD');
});

<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Controllers\Admin\Setting\CronController;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    $this->sqlMode = DB::connection()->selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
    DB::connection()->beginTransaction();
    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();

    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
    DB::connection()->statement('SET SESSION sql_mode = ?', [$this->sqlMode]);
});

it('saves the cron settings and leaves the time of the last daily job alone', function (string $sqlMode) {
    DB::connection()->statement('SET SESSION sql_mode = ?', [$sqlMode]);
    Config::set('last_daily_job_time', 1700000000);

    $form = Config::where('class', 'cron')->where('item', '!=', 'last_daily_job_time')->pluck('type', 'item')
        ->map(static fn (string $type): string => $type === 'bool' ? '1' : '5')
        ->all();
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/admin/setting/cron')
        ->withParsedBody($form);
    $response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

    $result = json_decode((string) (new CronController())->save($request, $response, [])->getBody(), true);

    expect($result)->toBe(['ret' => 1, 'msg' => '保存成功'])
        ->and(Config::where('class', 'cron')->whereIn('item', array_keys($form))->pluck('value', 'item')->all())->toEqual($form)
        ->and(Config::obtain('last_daily_job_time'))->toBe(1700000000);
})->with([
    'strict SQL mode' => 'STRICT_TRANS_TABLES',
    'non-strict SQL mode' => '',
]);

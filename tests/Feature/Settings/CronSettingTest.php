<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Controllers\Admin\Setting\CronController;
use App\Models\Config;
use App\Models\User;
use App\Services\DB;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Database\MySqlConnection;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    $this->hasSqlMode = DB::connection() instanceof MySqlConnection;
    $this->sqlMode = $this->hasSqlMode ? DB::connection()->selectOne('SELECT @@SESSION.sql_mode AS mode')->mode : null;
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

    if ($this->hasSqlMode) {
        DB::connection()->statement('SET SESSION sql_mode = ?', [$this->sqlMode]);
    }
});

it('saves the cron settings', function (string $sqlMode) {
    if ($this->hasSqlMode) {
        DB::connection()->statement('SET SESSION sql_mode = ?', [$sqlMode]);
    }

    $form = Config::where('class', 'cron')->pluck('type', 'item')
        ->map(static fn (string $type): string => $type === 'bool' ? '1' : '5')
        ->all();
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/admin/setting/cron')
        ->withParsedBody($form);
    $response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

    $result = json_decode((string) (new CronController())->save($request, $response, [])->getBody(), true);

    expect($result)->toBe(['ret' => 1, 'msg' => '保存成功'])
        ->and(Config::where('class', 'cron')->whereIn('item', array_keys($form))->pluck('value', 'item')->all())->toEqual($form);
})->with([
    'strict SQL mode' => 'STRICT_TRANS_TABLES',
    'non-strict SQL mode' => '',
]);

<?php

declare(strict_types=1);

use App\Command\Tool;
use App\Models\Config;
use App\Services\Captcha;
use App\Services\DB;

const GEETEST_RESULT = ['lot_number' => 'lot', 'captcha_output' => 'output', 'pass_token' => 'token', 'gen_time' => '1700000000'];

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    ob_start();
    (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
    ob_end_clean();
    Config::set('captcha_provider', 'geetest');

    $this->previousProxy = getenv('HTTPS_PROXY');
    putenv('HTTPS_PROXY=http://127.0.0.1:1');
});

afterEach(function () {
    putenv($this->previousProxy === false ? 'HTTPS_PROXY' : 'HTTPS_PROXY=' . $this->previousProxy);
    DB::connection()->rollBack();
});

it('fails the GeeTest check instead of throwing', function (array $param) {
    expect(Captcha::verify($param))->toBeFalse();
})->with([
    'result as htmx sends it, GeeTest unreachable' => [['geetest' => json_encode(GEETEST_RESULT)]],
    'result as an array, GeeTest unreachable' => [['geetest' => GEETEST_RESULT]],
    'nothing sent' => [[]],
    'not solved yet' => [['geetest' => '']],
    'not JSON' => [['geetest' => 'abc']],
    'JSON but not an object' => [['geetest' => '"abc"']],
    'field missing' => [['geetest' => json_encode(array_diff_key(GEETEST_RESULT, ['pass_token' => '']))]],
    'field missing in an array' => [['geetest' => array_diff_key(GEETEST_RESULT, ['lot_number' => ''])]],
    'field not a string' => [['geetest' => json_encode(['lot_number' => ['a']] + GEETEST_RESULT)]],
]);

it('fails the check when the browser sends no result', function (string $provider) {
    Config::set('captcha_provider', $provider);

    expect(Captcha::verify([]))->toBeFalse();
})->with(['turnstile', 'hcaptcha', 'recaptcha_enterprise']);

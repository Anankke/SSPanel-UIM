<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = paymentUser('0')->refresh();
    $this->user->isLogin = true;
    $GLOBALS['user'] = $this->user;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('shows the switches of the reminders that the site sends', function (string $theme, string $days, string $mode) {
    Config::set('expire_remind_days', $days);
    Config::set('notify_limit_mode', $mode);
    $this->user->theme = $theme;
    $html = (string) $this->get('/user/edit')->getBody();

    expect(str_contains($html, 'id="remind-expire" type="checkbox" checked') || str_contains($html, 'id="remind-expire" class="form-check-input" type="checkbox" checked'))->toBe($days !== '0')
        ->and(str_contains($html, 'id="remind-traffic"'))->toBe($mode !== '')
        ->and(str_contains($html, '/user/edit/reminders'))->toBe($days !== '0' || $mode !== '');
})->with(['tabler', 'material'])->with([['3', 'per'], ['3', ''], ['0', 'mb'], ['0', '']]);

it('turns one off and leaves the other', function () {
    $this->post('/user/edit/reminders', ['remind_traffic' => '0']);
    expect($this->user->fresh()->only(['remind_expire', 'remind_traffic']))->toBe(['remind_expire' => 1, 'remind_traffic' => 0]);

    $this->post('/user/edit/reminders', ['remind_expire' => '0', 'remind_traffic' => '1']);
    expect($this->user->fresh()->only(['remind_expire', 'remind_traffic']))->toBe(['remind_expire' => 0, 'remind_traffic' => 1]);
});

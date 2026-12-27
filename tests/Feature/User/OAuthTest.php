<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = User::find(paymentUser('0')->id);
    $GLOBALS['user']->isLogin = true;
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('sends the page to the service', function (string $service, string $address) {
    expect($this->post('/oauth/' . $service)->getHeaderLine('HX-Redirect'))->toStartWith($address);
})->with([
    ['slack', 'https://slack.com/openid/connect/authorize?'],
    ['discord', 'https://discord.com/api/oauth2/authorize?'],
]);

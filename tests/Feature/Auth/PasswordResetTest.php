<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\Cache;
use App\Services\DB;
use Tests\Fixtures\MailLab;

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
    $address = paymentUser('0')->email;
    $redis = (new Cache())->initRedis();
    $before = $redis->keys('password_reset:*');

    $response = $this->post('/password/reset', ['email' => str_replace('example.com', $written, $address)]);
    $links = array_values(array_diff($redis->keys('password_reset:*'), $before));

    expect(json_decode((string) $response->getBody(), true)['ret'])->toBe(1)
        ->and(array_map($redis->get(...), $links))->toBe([$address])
        ->and($this->lab->events($this->port))->toBe(['connection', "delivered {$address}"]);
})->with(['example.com', 'EXAMPLE.com', 'exámple.com']);

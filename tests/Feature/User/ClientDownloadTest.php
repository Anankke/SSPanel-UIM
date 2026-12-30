<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Config\ClientConfig;
use App\Services\DB;

beforeEach(function () {
    $this->previousEnv = $_ENV;
    $this->previousUser = $GLOBALS['user'] ?? null;
    DB::connection()->beginTransaction();

    siteSetting('enable_r2_client_download', true);
    siteSetting('r2_bucket_name', 'clients');
    siteSetting('r2_account_id', 'account');
    siteSetting('r2_access_key_id', 'key');
    siteSetting('r2_access_key_secret', 'secret');

    $user = new User();
    $user->isLogin = true;
    $GLOBALS['user'] = $user;
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->previousEnv;
    $GLOBALS['user'] = $this->previousUser;
});

it('sends every client download link of the user page to R2', function () {
    foreach (array_merge(...array_values(ClientConfig::getClients('', '', true)['clients'])) as $client) {
        if ($client['isAppStore'] || $client['downloadUrl'] === '') {
            continue;
        }

        $response = $this->get($client['downloadUrl']);

        expect($response->getStatusCode())->toBe(302)
            ->and($response->getHeaderLine('Location'))
            ->toStartWith('https://clients.account.r2.cloudflarestorage.com/' . basename($client['downloadUrl']) . '?');
    }
});

it('hands Shadowrocket the subscription link in base64', function () {
    $clients = array_column(ClientConfig::getClients('https://sub.test/sub/token', '星 港', false)['clients']['iOS'], null, 'name');

    expect($clients['Shadowrocket']['importUrl'])
        ->toBe('shadowrocket://add/sub://aHR0cHM6Ly9zdWIudGVzdC9zdWIvdG9rZW4vY2xhc2g?remark=%E6%98%9F%20%E6%B8%AF');
});

it('hands Loon the subscription link as a list of nodes', function () {
    $clients = array_column(ClientConfig::getClients('https://sub.test/sub/token', '星 港', false)['clients']['iOS'], null, 'name');

    expect($clients['Loon']['importUrl'])->toBe('loon://import?nodelist=https%3A%2F%2Fsub.test%2Fsub%2Ftoken%2Floon');
});

it('recommends a client for every system that one can download', function () {
    foreach (ClientConfig::getClients('', '', false)['clients'] as $clients) {
        expect($clients[0]['downloadUrl'])->not->toBe('');
    }
});

it('does not sign links for files missing from clients.json', function () {
    expect($this->get('/user/clients/SFM.zip')->getStatusCode())->toBe(404);
});

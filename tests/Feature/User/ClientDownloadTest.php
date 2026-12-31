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

it('hands every client the whole link, with what it asks for', function () {
    $link = 'https://sub.test/sub/token';

    foreach (array_merge(...array_values(ClientConfig::getClients($link, '星 港', false, '?only=HK-JP-3.5x-native')['clients'])) as $client) {
        if ($client['importUrl'] === '') {
            continue;
        }

        $url = $client['importUrl'];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);
        $given = match (true) {
            str_starts_with($url, 'shadowrocket://') => base64_decode(strtr(explode('?', substr($url, 25))[0], '-_', '+/')),
            str_starts_with($url, 'hiddify://') => explode('#', substr($url, 17))[0],
            default => $parameters['url'] ?? $parameters['nodelist'],
        };

        expect($given)->toMatch('~^' . preg_quote($link) . '/(clash|singbox|loon)\?only=HK-JP-3\.5x-native$~', $client['name']);
    }
});

it('puts what the link asks for where a template of a site ends the link', function (string $template, string $url) {
    $config = new ReflectionProperty(ClientConfig::class, 'config');
    $before = $config->getValue();
    $config->setValue(null, ['icons' => [], 'clients' => [
        ['name' => 'Own', 'description' => '', 'format' => 'clash', 'importUrl' => $template, 'platforms' => ['iOS' => []]],
    ]]);

    try {
        [$asked, $all] = array_map(
            static fn (string $query): string => ClientConfig::getClients('https://sub.test/sub/token', 'Star', false, $query)['clients']['iOS'][0]['importUrl'],
            ['?only=HK-3x', '']
        );
    } finally {
        $config->setValue(null, $before);
    }

    parse_str((string) parse_url($asked, PHP_URL_QUERY), $parameters);

    expect($parameters['url'])->toBe($url)
        ->and($parameters['name'] ?? 'Star')->toBe('Star')
        ->and($all)->toBe(strtr($template, ['{sub}' => 'https://sub.test/sub/token', '{name}' => 'Star']));
})->with([
    'the link for all clients' => ['own://import?url={sub}&name={name}', 'https://sub.test/sub/token?only=HK-3x'],
    'that link at the end' => ['own://import?url={sub}', 'https://sub.test/sub/token?only=HK-3x'],
    'a format with a hyphen' => ['own://import?url={sub}/clash-meta&name={name}', 'https://sub.test/sub/token/clash-meta?only=HK-3x'],
    'a link with a parameter' => ['own://import?name={name}&url={sub}?flag=clash', 'https://sub.test/sub/token?only=HK-3x&flag=clash'],
    'a link with a parameter that is encoded' => ['own://import?url={sub}%3Fflag%3Dclash&name={name}', 'https://sub.test/sub/token?only=HK-3x&flag=clash'],
    'a format that is encoded' => ['own://import?url={sub}/my%20clash&name={name}', 'https://sub.test/sub/token/my clash?only=HK-3x'],
    'a link before the name' => ['own://import?url={sub}/clash#{name}', 'https://sub.test/sub/token/clash?only=HK-3x'],
]);

it('recommends a client for every system that one can download', function () {
    foreach (ClientConfig::getClients('', '', false)['clients'] as $clients) {
        expect($clients[0]['downloadUrl'])->not->toBe('');
    }
});

it('does not sign links for files missing from clients.json', function () {
    expect($this->get('/user/clients/SFM.zip')->getStatusCode())->toBe(404);
});

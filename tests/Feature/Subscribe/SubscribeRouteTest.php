<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Link;
use App\Models\SubscribeLog;
use App\Services\AccountStanding;
use App\Services\DB;

beforeEach(function () {
    $this->env = $_ENV;
    \App\Services\AppProfile::get('Clash_Config');
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('subscribe_log', 1);
    Config::set('notify_new_subscribe', 0);
    $this->previousAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $this->user = paymentUser('0');
    $this->user->u = 1;
    $this->user->d = 2;
    $this->user->transfer_enable = 100;
    $this->user->class_expire = '2030-01-02 03:04:05';
    $this->user->save();
    $this->token = bin2hex(random_bytes(8));
    $link = new Link();
    $link->userid = $this->user->id;
    $link->token = $this->token;
    $link->save();

    $this->details = 'upload=1; download=2; total=100; expire=' . strtotime('2030-01-02 03:04:05');
    $this->refused = ['ret' => 0, 'msg' => '订阅链接无效'];
});

afterEach(function () {
    $_ENV = $this->env;
    $_SERVER['REMOTE_ADDR'] = $this->previousAddress;
    DB::connection()->rollBack();
});

it('answers a subscription with its content type and the usage of the user', function (string $format, string $type) {
    $response = $this->get('/sub/' . $this->token . '/' . $format, ['User-Agent' => 'pest']);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('Content-Type'))->toBe($type)
        ->and($response->getHeaderLine('Subscription-Userinfo'))->toBe($this->details)
        ->and($response->getHeaderLine('Cache-Control'))->toBe('private, no-store')
        ->and($response->hasHeader('Content-Disposition'))->toBe(in_array($format, ['clash', 'surge', 'surfboard'], true))
        ->and($response->hasHeader('Profile-Update-Interval'))->toBe($format === 'clash')
        ->and($response->hasHeader('Profile-Web-Page-Url'))->toBe($format === 'clash');

    $log = (new SubscribeLog())->where('user_id', $this->user->id)->get();

    expect($log)->toHaveCount(1)
        ->and($log[0]->type)->toBe($format)
        ->and($log[0]->request_user_agent)->toBe('pest');
})->with([
    ['json', 'application/json'],
    ['clash', 'application/yaml'],
    ['sip008', 'application/json'],
    ['singbox', 'application/json'],
    ['v2rayjson', 'application/json'],
    ['sip002', 'text/plain'],
    ['ss', 'text/plain'],
    ['v2ray', 'text/plain'],
    ['trojan', 'text/plain'],
    ['hysteria2', 'text/plain'],
    ['links', 'text/plain'],
    ['surge', 'text/plain'],
    ['surfboard', 'text/plain'],
    ['quantumultx', 'text/plain'],
    ['loon', 'text/plain'],
]);

it('finds the format for a link without one', function (string $client, string $format, string $flag = '') {
    unset($_ENV['Stash_Config'], $_ENV['Stash_Group_Indexes'], $_ENV['Stash_Group_Config']);
    $response = $this->get('/sub/' . $this->token . $flag, ['User-Agent' => $client]);

    expect($response->getStatusCode())->toBe(200)
        ->and((new SubscribeLog())->where('user_id', $this->user->id)->value('type'))->toBe($format);
})->with([
    ['Surge iOS/3400', 'surge'],
    ['Surge Mac/2534', 'surge'],
    ['Surfboard/2.24.5 (com.getsurfboard; build:1; Android 34)', 'surfboard'],
    ['Quantumult%20X/1.5.2 (iPhone14,2; iOS 17.0)', 'quantumultx'],
    ['clash-verge/v2.4.0', 'clash'],
    ['Stash/2.7.1 Clash/1.9.0', 'clash'],
    ['SFI/1.12.0 (Build 1; sing-box 1.12.0)', 'singbox'],
    ['Shadowrocket/2070', 'links'],
    ['Loon/762 CFNetwork/1410.0.3', 'loon'],
    ['Mozilla/5.0', 'links'],
    ['Mozilla/5.0', 'surge', '?flag=surge'],
    ['Mozilla/5.0', 'quantumultx', '?flag=quantumult-x'],
    ['Mozilla/5.0', 'loon', '?flag=loon'],
]);

it('gives Stash the template that the site has for it', function () {
    $_ENV['Stash_Config'] = ['mode' => 'rule'];
    $_ENV['Stash_Group_Indexes'] = [];
    $_ENV['Stash_Group_Config'] = ['proxy-groups' => [['name' => 'all', 'type' => 'select', 'proxies' => ['{nodes:/no such node/}']]]];

    try {
        $profile = yaml_parse((string) $this->get('/sub/' . $this->token, ['User-Agent' => 'Stash/2.7.1 Clash/1.9.0'])->getBody());
    } finally {
        unset($_ENV['Stash_Config'], $_ENV['Stash_Group_Indexes'], $_ENV['Stash_Group_Config']);
    }

    expect($profile['mode'])->toBe('rule')
        ->and($profile['proxy-groups'][0]['proxies'])->toBe(['REJECT'])
        ->and($this->get('/sub/' . $this->token . '/stash')->getBody()->getContents())->not->toContain('mode: rule');
});

it('sends Surge back to where the profile came from', function () {
    $profile = (string) $this->get('/sub/' . $this->token, ['User-Agent' => 'Surge iOS/3400'])->getBody();
    preg_match('/^#!MANAGED-CONFIG (\S+)/', $profile, $match);
    $link = parse_url($match[1]);
    $again = $this->get($link['path'], ['User-Agent' => 'pest', 'Host' => $link['host']]);

    expect((string) $again->getBody())->toBe($profile);
});

it('names the profile after the site', function (string $format, string $extension) {
    Config::set('appName', '星港 Net');

    expect($this->get('/sub/' . $this->token . '/' . $format)->getHeaderLine('Content-Disposition'))
        ->toBe("attachment; filename*=UTF-8''%E6%98%9F%E6%B8%AF%20Net" . $extension);
})->with([['clash', ''], ['surge', '.conf'], ['surfboard', '.conf']]);

it('tells Clash how often to update', function () {
    Config::set('subscribe_update_interval', 2);

    expect($this->get('/sub/' . $this->token . '/clash')->getHeaderLine('Profile-Update-Interval'))->toBe('2');
});

it('refuses an unknown format, an unknown token, another host and a banned user', function () {
    $refused = function (string $path, array $headers = []): bool {
        $response = $this->get($path, $headers);

        return json_decode((string) $response->getBody(), true) === $this->refused
            && $response->getHeaderLine('Cache-Control') === 'private, no-store';
    };

    expect($refused('/sub/' . $this->token . '/unknown'))->toBeTrue()
        ->and($refused('/sub/unknown/clash'))->toBeTrue()
        ->and($refused('/sub/unknown'))->toBeTrue()
        ->and($refused('/sub/' . $this->token, ['Host' => 'other.example.com']))->toBeTrue()
        ->and($refused('/sub/' . $this->token . '/clash', ['Host' => 'other.example.com']))->toBeTrue();

    AccountStanding::ban($this->user->id);

    expect($refused('/sub/' . $this->token . '/clash'))->toBeTrue();

    siteSetting('Subscribe', false);

    expect($refused('/sub/' . $this->token . '/clash'))->toBeTrue()
        ->and((new SubscribeLog())->where('user_id', $this->user->id)->count())->toBe(0);
});

it('tells a client that updates too often how long to wait', function (string $limit) {
    Config::set('enable_rate_limit', 1);
    Config::set('rate_limit_sub_ip', 9);
    Config::set('rate_limit_sub', 9);
    Config::set($limit, 2);
    $_SERVER['REMOTE_ADDR'] = '2001:db8::' . bin2hex(random_bytes(2));
    $path = '/sub/' . $this->token . '/clash';
    $statuses = [];

    foreach ([1, 2, 3] as $_) {
        $request = $this->createRequest('GET', $path, ['REMOTE_ADDR' => $_SERVER['REMOTE_ADDR']]);
        $response = $this->app->handle($request);
        $statuses[] = $response->getStatusCode();
    }

    $wait = $response->getHeaderLine('Retry-After');

    expect($statuses)->toBe([200, 200, 429])
        ->and((int) $wait)->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and((string) $response->getBody())->toBe('{"ret":0,"msg":"订阅更新得太频繁，请 ' . $wait . ' 秒后再试"}')
        ->and($response->getHeaderLine('Cache-Control'))->toBe('private, no-store')
        ->and((new SubscribeLog())->where('user_id', $this->user->id)->count())->toBe(2);
})->with(['rate_limit_sub_ip', 'rate_limit_sub']);

it('logs as much of the client name as the log has room for', function (string $character) {
    $response = $this->get('/sub/' . $this->token . '/json', ['User-Agent' => str_repeat($character, 2000)]);

    expect($response->getStatusCode())->toBe(200)
        ->and(mb_strlen((new SubscribeLog())->where('user_id', $this->user->id)->value('request_user_agent')))
        ->toBeGreaterThan(0)
        ->toBeLessThanOrEqual(1024);
})->with(['a', '<']);

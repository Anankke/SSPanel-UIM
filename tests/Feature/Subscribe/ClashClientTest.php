<?php

declare(strict_types=1);

use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Subscribe;

beforeEach(function () {
    $this->env = $_ENV;
    $this->server = $_SERVER;
    DB::connection()->beginTransaction();
    importTestSettings();
    AppProfile::get('Clash_Config');
});

afterEach(function () {
    DB::connection()->rollBack();
    $_ENV = $this->env;
    $_SERVER = $this->server;
    $_GET = [];
});

it('gives a Clash client only the types that its version knows', function (string $client, array $types, string $flag = '') {
    $user = nodeApiUser();

    foreach ([14, 16, 17] as $sort) {
        nodeApiNode($sort, ['offset_port_node' => 443]);
    }

    $_SERVER['HTTP_USER_AGENT'] = $client;
    $_GET['flag'] = $flag;
    $profile = yaml_parse(Subscribe::getContent($user, 'clash'));

    expect(array_column($profile['proxies'], 'type'))->toEqualCanonicalizing($types)
        ->and($profile['proxy-groups'][1]['proxies'])->toBe(array_column($profile['proxies'], 'name'));
})->with(function () {
    $none = ['trojan'];
    $mieru = ['trojan', 'mieru'];
    $all = ['trojan', 'mieru', 'anytls'];

    return [
        ['clash.meta/v1.18.10', $none],
        ['clash.meta/v1.19.2', $mieru],
        ['mihomo/1.19.3', $all],
        ['clash.meta', $all],
        ['clash.meta/alpha-de19f92', $all],
        ['clash-verge/v2.0.2', $none],
        ['clash-verge/v2.1.2', $mieru],
        ['clash-verge/v2.4.0', $all],
        ['FlClash/v0.8.70 clash-verge Platform/android', $none],
        ['FlClash/v0.8.76 clash-verge Platform/windows', $mieru],
        ['FlClash/v0.8.90 clash-verge Platform/android', $all],
        ['ClashMetaForAndroid/2.11.2.Meta', $none],
        ['ClashMetaForAndroid/2.11.7.Meta', $all],
        ['ClashX Meta/1.4.9 (com.metacubex.ClashX.meta; build:1; macOS 15.0.0) Alamofire/5.9.1', $mieru],
        ['clash-nyanpasu/v1.6.1', $none],
        ['clash-nyanpasu/v2.0.1', $all],
        ['ClashMi/1.0.20 platform/ios ClashMeta/1.19.20; mihomo/1.19.20', $all],
        ['Stash/3.1.0 Clash/1.9.0', ['trojan', 'anytls']],
        ['ClashforWindows/0.20.39', $none],
        ['ClashX/1.118.0 (com.west2online.ClashX; build:1.118.0; macOS 13.0.0) Alamofire/5.4.4', $none],
        ['Mozilla/5.0', $all],
        ['Mozilla/5.0', $none, 'mihomo/1.18.0'],
    ];
});

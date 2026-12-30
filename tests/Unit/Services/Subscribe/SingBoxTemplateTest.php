<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\AppProfile;
use App\Services\DB;
use App\Services\Subscribe\SingBox;

beforeEach(function () {
    DB::init();
});

it('puts the nodes where the template says, or in its first two groups', function (array $groups, array $filled, array $blocks = []) {
    AppProfile::get('SingBox_Config');
    $env = $_ENV;
    $_ENV['SingBox_Config'] = ['outbounds' => array_map(static fn (array $group): array => ['outbounds' => $group], $groups)];
    $nodes = collect(['HK 1', 'JP 1'])->map(static fn (string $name): Node => (new Node())->forceFill(
        ['name' => $name, 'sort' => 14, 'server' => 'example.com', 'custom_config' => '{"offset_port_node":443,"host":"example.com"}']
    ));

    try {
        $config = json_decode((new SingBox($nodes))->getContent((new User())->forceFill(['id' => 1, 'uuid' => 'uuid'])), true);
    } finally {
        $_ENV = $env;
    }

    expect(array_column(array_slice($config['outbounds'], 0, count($groups)), 'outbounds'))->toBe($filled)
        ->and(array_column($config['outbounds'], 'tag'))->toBe([...$blocks, 'HK 1', 'JP 1']);
})->with([
    'without a word' => [[['auto'], [], ['mine']], [['auto', 'HK 1', 'JP 1'], ['HK 1', 'JP 1'], ['mine']]],
    'with one' => [[['mine'], ['{nodes:/HK/}'], ['mine', '{nodes}']], [['mine'], ['HK 1'], ['mine', 'HK 1', 'JP 1']]],
    'for nodes that are not there' => [[['{nodes:/US/}'], ['mine', '{nodes:/US/}']], [['没有符合的节点'], ['mine']], ['没有符合的节点']],
]);

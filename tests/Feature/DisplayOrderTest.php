<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Node;
use App\Models\Product;
use App\Models\User;
use App\Services\DB;
use App\Services\Purchase\Content;
use App\Services\Subscribe;
use App\Services\View;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('enable_v2board_api', 1);
    Config::set('enable_rate_limit', 0);
    View::$beginTime = microtime(true);
    $this->previousUser = $GLOBALS['user'] ?? null;
    Node::query()->update(['type' => 0]);
    Product::query()->update(['status' => 0]);

    $user = paymentUser('0');
    $user->update(['class' => 2, 'class_expire' => '2099-01-02 03:04:05']);
    $this->user = User::find($user->id);
    $this->user->isLogin = true;
    $GLOBALS['user'] = $this->user;

    $this->fetch = fn (string $path): array => array_column(json_decode(
        (string) $this->get('/api/v1/user' . $path, ['Authorization' => $this->user->api_token])->getBody(),
        true
    )['data'], 'name');
    $this->page = function (string $path, string $theme): array {
        $this->user->theme = $theme;
        preg_match_all('/Place [a-d]/', (string) $this->get($path)->getBody(), $found);

        return array_values(array_unique($found[0]));
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('lists nodes in the order of the site, then by name', function (array $places, array $nodes, array $page) {
    foreach ($places as $name => [$display_order, $class]) {
        nodeApiNode(14, [], ['name' => 'Place ' . $name, 'display_order' => $display_order, 'node_class' => $class]);
    }

    $names = static fn (array $letters): array => array_map(static fn (string $letter): string => 'Place ' . $letter, $letters);

    expect(Subscribe::getUserNodes($this->user)->pluck('name')->all())->toBe($names($nodes))
        ->and(($this->fetch)('/server/fetch'))->toBe($names($nodes))
        ->and(($this->page)('/user/server', 'tabler'))->toBe($names($page))
        ->and(($this->page)('/user/server', 'material'))->toBe($names($page));
})->with([
    'nobody set one' => [['c' => [0, 1], 'a' => [0, 1], 'b' => [0, 1]], ['a', 'b', 'c'], ['a', 'b', 'c']],
    'the page shows one class after the other' => [['a' => [3, 1], 'b' => [1, 2], 'c' => [-1, 1], 'd' => [3, 1]], ['c', 'b', 'a', 'd'], ['c', 'a', 'd', 'b']],
]);

it('lists products in the order of the site, then by number', function (array $places, array $products) {
    foreach ($places as $name => $display_order) {
        Product::query()->create([
            'type' => 'tabp', 'name' => 'Place ' . $name, 'price' => 10, 'status' => 1, 'stock' => -1, 'display_order' => $display_order,
            'content' => Content::of('tabp', ['time' => 30, 'class_time' => 30, 'bandwidth' => 100, 'class' => 1])->toJson('tabp'),
            'limit' => json_encode(['class_required' => '', 'node_group_required' => '', 'new_user_required' => 0]),
        ]);
    }

    $names = array_map(static fn (string $letter): string => 'Place ' . $letter, $products);

    expect(($this->fetch)('/plan/fetch'))->toBe($names)
        ->and(($this->page)('/user/product', 'tabler'))->toBe($names)
        ->and(($this->page)('/user/product', 'material'))->toBe($names);
})->with([
    'nobody set one' => [['c' => 0, 'a' => 0, 'b' => 0], ['c', 'a', 'b']],
    'set' => [['a' => 2, 'b' => 1, 'c' => 2, 'd' => -1], ['d', 'b', 'a', 'c']],
]);

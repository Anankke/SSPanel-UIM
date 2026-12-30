<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;

    $this->name = 'JPN-' . bin2hex(random_bytes(6)) . ' ';
    $this->send = function (string $method, string $uri, string $name, bool $shown = true): int {
        $response = $this->$method($uri, [
            'name' => $name,
            'server' => 'node.example.com',
            'node_group' => '0',
            'node_class' => '0',
            'node_speedlimit' => '0',
            'node_bandwidth_limit' => '0',
            'bandwidthlimit_resetday' => '1',
            'sort' => '14',
            'type' => $shown ? 'true' : 'false',
        ]);

        return json_decode((string) $response->getBody(), true)['ret'];
    };
    $this->names = fn (): array => (new Node())->where('type', 1)
        ->where('name', 'like', $this->name . '%')
        ->orderBy('id')
        ->pluck('name')
        ->all();
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('refuses the name of another shown node', function () {
    // The database may take the two flags for the same text.
    [$first, $other] = [$this->name . '🇯🇵', $this->name . '🇭🇰'];

    expect(($this->send)('post', '/admin/node', $first))->toBe(1)
        ->and(($this->send)('post', '/admin/node', $first))->toBe(0)
        ->and(($this->send)('post', '/admin/node', $first, false))->toBe(1)
        ->and(($this->send)('post', '/admin/node', $other))->toBe(1);

    [$shown, $hidden, $last] = (new Node())->orderBy('id', 'desc')->limit(3)->pluck('id')->reverse()->values()->all();

    expect(($this->send)('put', '/admin/node/' . $hidden, $first))->toBe(0)
        ->and(($this->send)('put', '/admin/node/' . $last, $first))->toBe(0)
        ->and(($this->send)('put', '/admin/node/' . $shown, $first))->toBe(1)
        ->and(($this->names)())->toBe([$first, $other]);
});

it('gives every copy of a node a name of its own', function () {
    ($this->send)('post', '/admin/node', $this->name);
    $id = (new Node())->max('id');

    $this->post('/admin/node/' . $id . '/copy');
    $this->post('/admin/node/' . $id . '/copy');

    expect(($this->names)())->toBe([
        $this->name,
        $this->name . ' (副本)',
        $this->name . ' (副本) (副本)',
    ]);
});

it('does not take a copy for the server that the node reports from', function () {
    ($this->send)('post', '/admin/node', $this->name);
    $node = Node::query()->findOrFail((new Node())->max('id'));
    $node->node_heartbeat = time();
    $node->online = 0;
    $node->online_user = 7;
    $node->gfw_block = 1;
    $node->save();

    $this->post('/admin/node/' . $node->id . '/copy');
    $copy = Node::query()->findOrFail((new Node())->max('id'));

    expect($copy->id)->not->toBe($node->id)
        ->and($copy->only(['node_heartbeat', 'online', 'online_user', 'gfw_block']))->toBe([
            'node_heartbeat' => 0,
            'online' => 1,
            'online_user' => 0,
            'gfw_block' => 0,
        ]);
});

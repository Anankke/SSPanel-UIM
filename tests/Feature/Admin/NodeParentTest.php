<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;
use App\Services\Node\NodeService;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $admin = new User();
    $admin->isLogin = true;
    $admin->is_admin = 1;
    $GLOBALS['user'] = $admin;

    $this->landing = nodeApiNode(14);
    $this->entry = nodeApiNode(14);
    $this->put = function (Node $node, array $fields): int {
        $response = $this->put('/admin/node/' . $node->id, $fields + [
            'name' => $node->name,
            'server' => 'node.example.com',
            'node_group' => '0',
            'node_class' => '0',
            'node_speedlimit' => '0',
            'node_bandwidth_limit' => '0',
            'bandwidthlimit_resetday' => '1',
            'sort' => '14',
            'type' => 'true',
        ]);

        return json_decode((string) $response->getBody(), true)['ret'];
    };
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

it('has the place in the lists that the form gives it', function () {
    expect(($this->put)($this->entry, ['display_order' => '-3']))->toBe(1)
        ->and($this->entry->refresh()->display_order)->toBe(-3);
});

it('is online when its landing node is', function () {
    expect(($this->put)($this->entry, ['parent_id' => (string) $this->landing->id]))->toBe(1);

    $other = nodeApiNode(14);
    NodeService::beat($this->landing);

    expect($this->entry->refresh()->getNodeOnlineStatus())->toBe(1)
        ->and($other->refresh()->getNodeOnlineStatus())->toBe(0);
});

it('has to end at a node with a backend', function () {
    expect(($this->put)($this->entry, ['parent_id' => (string) $this->entry->id]))->toBe(0)
        ->and(($this->put)($this->entry, ['parent_id' => '999999999']))->toBe(0)
        ->and(($this->put)($this->entry, ['parent_id' => (string) $this->landing->id]))->toBe(1);

    $third = nodeApiNode(14);

    expect(($this->put)($third, ['parent_id' => (string) $this->entry->id]))->toBe(0)
        ->and(($this->put)($this->landing, ['parent_id' => (string) $third->id]))->toBe(0)
        ->and(($this->put)($this->entry, []))->toBe(1)
        ->and($this->entry->refresh()->parent_id)->toBe($this->landing->id)
        ->and(($this->put)($this->entry, ['parent_id' => '0']))->toBe(1)
        ->and($this->entry->refresh()->parent_id)->toBe(0);
});

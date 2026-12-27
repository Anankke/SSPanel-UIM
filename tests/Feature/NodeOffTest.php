<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\Analytics;
use App\Services\DB;
use App\Services\Node\NodeService;
use App\Services\Node\TrafficDelta;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();
    Node::query()->delete();
    $this->user = nodeApiUser();
    $this->off = nodeApiNode(14, [], ['name' => 'off', 'type' => Node::OFF, 'node_heartbeat' => time()]);
    $this->hidden = nodeApiNode(14, [], ['name' => 'hidden', 'type' => Node::HIDDEN, 'node_heartbeat' => time()]);
    $this->shown = nodeApiNode(14, [], ['name' => 'shown', 'node_heartbeat' => time()]);
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('gives a node that is off to nobody', function () {
    expect(NodeService::servedUsers($this->off))->toBe([])
        ->and($this->off->refresh()->getNodeOnlineStatus())->toBe(1)
        ->and(NodeService::claimDevice($this->off, $this->user->id, '192.0.2.1'))->toBeFalse()
        ->and(array_column(NodeService::servedUsers($this->hidden), 'id'))->toContain($this->user->id)
        ->and(NodeService::nodesOf($this->user)->pluck('name')->all())->toBe(['shown'])
        ->and([Analytics::getTotalNode(), Analytics::getAliveNode()])->toBe([2, 2]);
});

it('bills what goes through a node that is off', function () {
    NodeService::recordTraffic($this->off, [new TrafficDelta($this->user->id, 10, 20)]);

    expect($this->user->refresh()->only(['u', 'd']))->toBe(['u' => 10, 'd' => 20])
        ->and($this->off->refresh()->node_bandwidth)->toBe(30);
});

it('takes the relays of a node away with it', function () {
    nodeApiNode(14, [], ['name' => 'relay', 'parent_id' => $this->off->id]);
    nodeApiNode(14, [], ['name' => 'relay of shown', 'parent_id' => $this->shown->id]);

    expect(NodeService::shownNodes()->orderBy('id')->pluck('name')->all())->toBe(['shown', 'relay of shown']);

    $this->off->update(['type' => Node::HIDDEN]);

    expect(NodeService::shownNodes()->orderBy('id')->pluck('name')->all())->toBe(['shown', 'relay', 'relay of shown']);
});

it('is set in the form of a node, that of 26.4 too', function (?string $sent, int $type) {
    $previous = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = new User();
    $GLOBALS['user']->isLogin = true;
    $GLOBALS['user']->is_admin = 1;
    $form = [
        'name' => 'changed', 'server' => '192.0.2.1', 'node_group' => '0', 'node_class' => '0', 'node_speedlimit' => '0', 'traffic_rate' => '1',
        'node_bandwidth_limit' => '0', 'bandwidthlimit_resetday' => '1', 'sort' => '14', 'type' => $sent, 'custom_config' => '{}',
    ];

    try {
        expect(json_decode((string) $this->put('/admin/node/' . $this->off->id, $form)->getBody(), true)['msg'])->toBe('修改成功')
            ->and($this->off->refresh()->type)->toBe($type);
    } finally {
        $GLOBALS['user'] = $previous;
    }
})->with([['2', Node::OFF], ['1', Node::SHOWN], ['0', Node::HIDDEN], ['true', Node::SHOWN], ['false', Node::HIDDEN]]);

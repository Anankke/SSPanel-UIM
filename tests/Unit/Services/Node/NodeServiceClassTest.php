<?php

declare(strict_types=1);

use App\Models\Node;
use App\Models\User;
use App\Services\DB;
use App\Services\Node\NodeService;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('keeps a user of a negative class off the free nodes', function () {
    $nodes = [];

    foreach ([0, -1] as $class) {
        $node = new Node();
        $node->name = 'class ' . $class;
        $node->password = bin2hex(random_bytes(16));
        $node->node_class = $class;
        $node->save();
        $nodes[$class] = $node->id;
    }

    $user = new User();
    $user->email = 'isolated-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->user_name = 'isolated';
    $user->pass = '';
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = Uuid::uuid4()->toString();
    $user->api_token = bin2hex(random_bytes(16));
    $user->port = 20000;
    $user->class = -1;
    $user->class_expire = '2099-12-31 00:00:00';
    $user->save();
    $user = User::find($user->id);

    expect($user->class)->toBe(-1)
        ->and(NodeService::nodesOf($user)->whereIn('id', $nodes)->pluck('id')->all())->toBe([$nodes[-1]])
        ->and(NodeService::usersOf(Node::find($nodes[0]))->pluck('id')->all())->not->toContain($user->id)
        ->and(NodeService::usersOf(Node::find($nodes[-1]))->pluck('id')->all())->toContain($user->id);
});

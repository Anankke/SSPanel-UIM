<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\Node;
use App\Models\User;
use App\Services\DB;
use App\Services\Node\NodeService;
use Ramsey\Uuid\Uuid;

beforeEach(function () {
    Node::where('name', 'Traffic Validation Node')->delete();
    User::where('email', 'LIKE', 'traffic-validation-%@example.com')->delete();

    $this->node = new Node();
    $this->node->name = 'Traffic Validation Node';
    $this->node->server = 'validation.example.com';
    $this->node->password = bin2hex(random_bytes(32));
    $this->node->type = 1;
    $this->node->sort = 14;
    $this->node->node_class = 0;
    $this->node->node_group = 0;
    $this->node->traffic_rate = 1;
    $this->node->is_dynamic_rate = 0;
    $this->node->save();

    $this->postTraffic = fn (array $data, string $query = '', array $body = []) => $this->post(
        '/mod_mu/users/traffic?node_id=' . $this->node->id . '&key=' . $_ENV['muKey'] . $query,
        ['data' => $data] + $body
    );
});

afterEach(function () {
    DB::table('node_traffic_report')->delete();
    Node::where('name', 'Traffic Validation Node')->delete();
    User::where('email', 'LIKE', 'traffic-validation-%@example.com')->delete();
});

function trafficValidationUser(int $u = 0, int $d = 0): User
{
    $user = new User();
    $user->email = 'traffic-validation-' . bin2hex(random_bytes(6)) . '@example.com';
    $user->user_name = 'traffic-validation-' . bin2hex(random_bytes(4));
    $user->pass = '';
    $user->passwd = bin2hex(random_bytes(16));
    $user->uuid = Uuid::uuid4()->toString();
    $user->api_token = bin2hex(random_bytes(16));
    $user->port = random_int(10000, 60000);
    $user->u = $u;
    $user->d = $d;
    $user->transfer_enable = 1099511627776;
    $user->node_iplimit = 0;
    $user->node_speedlimit = 0;
    $user->node_group = 0;
    $user->class = 0;
    $user->is_banned = 0;
    $user->save();

    return $user;
}

it('rejects the batch when one entry has a negative u', function () {
    $userA = trafficValidationUser(100, 200);
    $userB = trafficValidationUser(300, 400);
    $nodeBefore = Node::find($this->node->id);

    $response = ($this->postTraffic)([
        ['user_id' => $userA->id, 'u' => 1000, 'd' => 2000],
        ['user_id' => $userB->id, 'u' => -1, 'd' => 500],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    expect($body['ret'])->toBe(0)
        ->and($body['msg'])->toBe('Invalid data.')
        ->and(User::find($userA->id)->u)->toBe(100)
        ->and(User::find($userA->id)->d)->toBe(200)
        ->and(User::find($userB->id)->u)->toBe(300)
        ->and(User::find($userB->id)->d)->toBe(400)
        ->and(Node::find($this->node->id)->node_bandwidth)->toBe($nodeBefore->node_bandwidth);
});

it('rejects the batch when d is negative', function () {
    $user = trafficValidationUser(100, 200);

    $response = ($this->postTraffic)([
        ['user_id' => $user->id, 'u' => 1000, 'd' => -2000],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    expect($body['ret'])->toBe(0)
        ->and($body['msg'])->toBe('Invalid data.')
        ->and(User::find($user->id)->u)->toBe(100)
        ->and(User::find($user->id)->d)->toBe(200);
});

it('rejects the batch when u is a non numeric string', function () {
    $user = trafficValidationUser(100, 200);

    $response = ($this->postTraffic)([
        ['user_id' => $user->id, 'u' => 'abc', 'd' => 500],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    expect($body['ret'])->toBe(0)
        ->and($body['msg'])->toBe('Invalid data.')
        ->and(User::find($user->id)->u)->toBe(100)
        ->and(User::find($user->id)->d)->toBe(200);
});

it('accepts numeric strings like before', function () {
    $user = trafficValidationUser(100, 200);

    $response = ($this->postTraffic)([
        ['user_id' => $user->id, 'u' => '12', 'd' => '34'],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    expect($body['ret'])->toBe(1)
        ->and($body['msg'])->toBe('ok')
        ->and(User::find($user->id)->u)->toBe(112)
        ->and(User::find($user->id)->d)->toBe(234);
});

it('treats missing and null u or d as zero', function () {
    $user = trafficValidationUser(100, 200);

    $response = ($this->postTraffic)([
        ['user_id' => $user->id, 'd' => 5],
        ['user_id' => $user->id, 'u' => null, 'd' => null],
    ]);

    $body = json_decode((string) $response->getBody(), true);

    expect($body['ret'])->toBe(1)
        ->and(User::find($user->id)->u)->toBe(100)
        ->and(User::find($user->id)->d)->toBe(205);
});

it('records a report once however often the node sends it', function (string $query, array $body) {
    $user = trafficValidationUser();
    $traffic = [['user_id' => $user->id, 'u' => 10, 'd' => 20]];

    $first = ($this->postTraffic)($traffic, $query, $body);
    $second = ($this->postTraffic)($traffic, $query, $body);

    expect((string) $first->getBody())->toBe('{"ret":1,"msg":"ok"}')
        ->and((string) $second->getBody())->toBe('{"ret":1,"msg":"ok"}')
        ->and(User::find($user->id)->transfer_total)->toBe(30)
        ->and(Node::find($this->node->id)->node_bandwidth)->toBe(30);
})->with([
    'report_id in the query' => ['&report_id=trf_20261113T162300123Z_pid48213_batch17', []],
    'report_id in the body' => ['', ['report_id' => '9f86d081884c7d659a2feaa0c55ad015']],
]);

it('records every report without a report_id or with another one', function () {
    $user = trafficValidationUser();
    $traffic = [['user_id' => $user->id, 'u' => 10, 'd' => 20]];

    foreach (['', '', '&report_id=a', '&report_id=b'] as $query) {
        ($this->postTraffic)($traffic, $query);
    }

    expect(User::find($user->id)->transfer_total)->toBe(120);
});

it('keeps report ids of different nodes apart', function () {
    $other = $this->node->replicate();
    $other->password = bin2hex(random_bytes(32));
    $other->save();
    $user = trafficValidationUser();

    foreach ([$this->node, $other] as $node) {
        $this->post(
            '/mod_mu/users/traffic?node_id=' . $node->id . '&key=' . $_ENV['muKey'] . '&report_id=same',
            ['data' => [['user_id' => $user->id, 'u' => 10, 'd' => 20]]]
        );
    }

    expect(User::find($user->id)->transfer_total)->toBe(60);
});

it('records the retry of a report that failed halfway', function () {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite stores any number, so nothing fails.');
    }

    $user = trafficValidationUser(0, PHP_INT_MAX);
    $traffic = [['user_id' => $user->id, 'u' => 10, 'd' => 1.0E+19]];

    expect(($this->postTraffic)($traffic, '&report_id=retry')->getStatusCode())->toBe(500);

    $traffic[0]['d'] = 0;
    ($this->postTraffic)($traffic, '&report_id=retry');

    expect(User::find($user->id)->u)->toBe(10);
});

it('rejects a malformed report_id', function (string $query) {
    $user = trafficValidationUser();

    $response = ($this->postTraffic)([['user_id' => $user->id, 'u' => 10, 'd' => 20]], $query);

    expect((string) $response->getBody())->toBe('{"ret":0,"msg":"Invalid report_id."}')
        ->and(User::find($user->id)->transfer_total)->toBe(0);
})->with(['&report_id=', '&report_id=a%20b', '&report_id=a%0A', '&report_id[]=a', '&report_id=' . str_repeat('a', 65)]);

it('counts the users of a report as online', function (array $extra, int $online) {
    $user = trafficValidationUser();
    ($this->postTraffic)([['user_id' => $user->id, 'u' => 1, 'd' => 1]]);

    ($this->postTraffic)($extra);

    expect(Node::find($this->node->id)->online_user)->toBe($online);
})->with([
    'no user' => [[], 0],
    'only the entry without a user' => [[['user_id' => 0, 'u' => 0, 'd' => 0]], 0],
]);

it('keeps the online users of a node when a draining process reports', function () {
    [$userA, $userB] = [trafficValidationUser(), trafficValidationUser()];
    $row = static fn (User $user): array => ['user_id' => $user->id, 'u' => 10, 'd' => 20];
    ($this->postTraffic)([$row($userA), $row($userB)]);

    $response = ($this->postTraffic)([$row($userA)], '&draining=1');

    $node = Node::find($this->node->id);
    expect((string) $response->getBody())->toBe('{"ret":1,"msg":"ok"}')
        ->and($node->online_user)->toBe(2)
        ->and($node->node_bandwidth)->toBe(90)
        ->and(User::find($userA->id)->transfer_total)->toBe(60);
});

it('records a report once when a draining process sends it again', function () {
    $user = trafficValidationUser();
    $traffic = [['user_id' => $user->id, 'u' => 10, 'd' => 20]];

    ($this->postTraffic)($traffic, '&report_id=handover');
    ($this->postTraffic)($traffic, '&report_id=handover&draining=1');

    expect(User::find($user->id)->transfer_total)->toBe(30)
        ->and(Node::find($this->node->id)->node_bandwidth)->toBe(30);
});

it('forgets reports after three days', function () {
    DB::table('node_traffic_report')->insert([
        ['node_id' => $this->node->id, 'report_id' => 'old', 'applied_at_s' => time() - 86400 * 3 - 10],
        ['node_id' => $this->node->id, 'report_id' => 'recent', 'applied_at_s' => time() - 86400 * 3 + 10],
    ]);

    NodeService::forgetOldTrafficReports();

    expect(DB::table('node_traffic_report')->pluck('report_id')->all())->toBe(['recent']);
});

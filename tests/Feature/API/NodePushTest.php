<?php

declare(strict_types=1);

/**
 * @group database
 * @group feature
 * @group api
 */

use App\Models\Config;
use App\Models\DetectRule;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\User;
use App\Services\Cache;
use App\Services\DB;
use App\Services\Entitlement;
use App\Services\Extension;
use App\Services\Health;
use App\Services\Node\AliveIp;
use App\Services\Node\NodeCredential;
use App\Services\Node\NodePush;
use App\Services\Node\NodeService;
use App\Services\Node\PushNotice;
use App\Services\Node\PushStatus;
use App\Services\Node\TrafficDelta;
use Tests\Fixtures\Site;

const PUSH_USERS = '/api/v1/server/UniProxy/user';
const PUSH_CONFIG = '/api/v1/server/UniProxy/config';

beforeEach(function () {
    DB::connection()->beginTransaction();
    // SQLite gives the numbers of nodes again after a rollback
    $redis = (new Cache())->initRedis();
    $redis->del($redis->keys('node_online:*'));
    DetectRule::query()->delete();
    User::query()->delete();
    OnlineLog::query()->delete();
    (new Cache())->initRedis()->del('node_push');

    $this->node = nodeApiNode(14, ['offset_port_node' => '8443', 'host' => 'cdn.example.com'], ['node_speedlimit' => 100]);
    $this->push = new NodePush(static function (): void {
    });
    $this->told = [];
    $this->closed = false;
    $this->join = function (array $query): void {
        $this->push->join(
            1,
            $this->createRequest('GET', '/ws/node')->withQueryParams($query + ['token' => $_ENV['muKey']]),
            function (string $message): bool {
                $this->told[] = json_decode($message, true);

                return true;
            },
            function (?string $message): void {
                $this->closed = true;

                if ($message !== null) {
                    $this->told[] = json_decode($message, true);
                }
            }
        );
    };
    // What is said from one round to the next, as [event, data] without the number of the node
    $this->hear = function (): array {
        $this->told = [];
        $this->push->compare();

        return array_map(static fn (array $message): array => [$message['event'], array_diff_key($message['data'], ['node_id' => 0])], $this->told);
    };
    $this->read = fn (string $path, ?Node $node = null): array => json_decode((string) $this->get(
        $path . '?' . http_build_query(['node_id' => ($node ?? $this->node)->id, 'token' => $_ENV['muKey']])
    )->getBody(), true);
    $this->handshake = fn (array $body): array => json_decode(
        (string) $this->post('/api/v2/server/handshake', $body + ['token' => $_ENV['muKey']])->getBody(),
        true
    )['websocket'];
});

afterEach(function () {
    (new Cache())->initRedis()->del('node_push');
    DB::connection()->rollBack();
    Config::reload();
});

describe('the handshake', function () {
    it('offers the push while its process runs', function () {
        PushStatus::alive(0);

        expect(($this->handshake)(['node_id' => $this->node->id]))->toBe(['enabled' => true, 'ws_url' => 'wss://test.example.com/ws/node', 'replaces_pull' => true]);
    });

    it('says which node it is where the node has the number of another site', function () {
        siteSetting('uniproxy_node_ids', ['trojan:900001' => $this->node->id]);
        PushStatus::alive(0);

        expect(($this->handshake)(['node_id' => 900001, 'node_type' => 'trojan'])['ws_url'])->toBe('wss://test.example.com/ws/node?node=' . $this->node->id);
        ($this->join)(['node_id' => '900001', 'node' => (string) $this->node->id]);
        expect($this->told[0]['data'])->toBe(['node_id' => $this->node->id]);
    });

    it('leaves the node to polling once the process is gone', function (Closure $gone) {
        PushStatus::alive(3);
        $gone();

        expect(($this->handshake)(['node_id' => $this->node->id]))->toBe(['enabled' => false]);
    })->with([
        'stopped' => [fn () => (new Cache())->initRedis()->del('node_push')],
        'killed' => [fn () => (new Cache())->initRedis()->set('node_push', json_encode(['time' => time() - 31, 'nodes' => 3]))],
    ]);

    it('is soon forgotten when it stops, and is no failure until then', function () {
        PushStatus::alive(3);
        PushStatus::stopped();

        expect((new Cache())->initRedis()->ttl('node_push'))->toBeBetween(15, 20)->and(Health::nodePush()['节点推送']['status'])->toBe('ok');
    });

    it('leaves the node to polling without Redis', function () {
        $port = $_ENV['redis_port'];
        $_ENV['redis_port'] = 1;

        try {
            expect(($this->handshake)(['node_id' => $this->node->id]))->toBe(['enabled' => false])
                ->and(Health::nodePush())->toBe([]);
        } finally {
            $_ENV['redis_port'] = $port;
        }
    });
});

describe('a node', function () {
    beforeEach(function () {
        $this->user = nodeApiUser(['node_speedlimit' => 50, 'node_iplimit' => 3]);
        $this->other = nodeApiUser();
        ($this->join)(['node_id' => $this->node->id]);
    });

    it('gets the table that polling gives, then nothing while nothing changes', function () {
        expect($this->told[0]['event'])->toBe('auth.success')
            ->and(($this->hear)())->toBe([['sync.users', ['users' => ($this->read)(PUSH_USERS)['users']]]])
            ->and($this->told[0]['data']['node_id'])->toBe($this->node->id)
            ->and(($this->hear)())->toBe([]);
    });

    it('hears of what changes about a user', function (array $change, array $said) {
        ($this->hear)();
        $this->user->update($change);

        expect(($this->hear)())->toBe([['sync.user.delta', ['action' => 'add', 'users' => [
            [...['id' => $this->user->id, 'uuid' => $this->user->uuid, 'speed_limit' => 50, 'device_limit' => 3], ...$said],
        ]]]])->and(($this->hear)())->toBe([]);
    })->with([
        'speed' => [['node_speedlimit' => 20], ['speed_limit' => 20]],
        'UUID' => [['uuid' => '6a5b1b6e-1c3f-4d53-9d62-1a0f3a0d7c11'], ['uuid' => '6a5b1b6e-1c3f-4d53-9d62-1a0f3a0d7c11']],
        'devices' => [['node_iplimit' => 9], ['device_limit' => 9]],
    ]);

    it('hears who may not use it any more, and who may again', function (array $out, array $in) {
        ($this->hear)();
        $this->user->update($out);
        expect(($this->hear)())->toBe([['sync.user.delta', ['action' => 'remove', 'users' => [['id' => $this->user->id]]]]]);

        $this->user->update($in);
        [[$event, $data]] = ($this->hear)();
        expect([$event, $data['action'], array_column($data['users'], 'id')])->toBe(['sync.user.delta', 'add', [$this->user->id]]);
    })->with([
        'banned' => [['account_standing' => 'banned_manual'], ['account_standing' => 'active']],
        'out of traffic' => [['transfer_enable' => 0], ['transfer_enable' => 1099511627776]],
    ]);

    it('hears of settings that are saved while the process runs', function () {
        siteSetting('keep_connect', false);
        $this->user->update(['transfer_enable' => 0]);
        ($this->hear)();
        siteSetting('keep_connect', true);

        expect(($this->hear)()[0][1]['users'][0]['speed_limit'])->toBe(1);
    });

    it('has everybody taken away when it is turned off', function () {
        ($this->hear)();
        $this->node->update(['type' => Node::OFF]);

        expect(($this->hear)())->toBe([
            ['sync.user.delta', ['action' => 'add', 'users' => ($this->read)(PUSH_USERS)['users']]],
            ['sync.user.delta', ['action' => 'remove', 'users' => [['id' => $this->user->id], ['id' => $this->other->id]]]],
        ]);
    });

    it('gets the config that polling gives when that changes', function () {
        ($this->hear)();
        $this->node->update(['custom_config' => json_encode(['offset_port_node' => '9443', 'host' => 'cdn.example.com'])]);

        expect(($this->hear)())->toBe([['sync.config', ['config' => ($this->read)(PUSH_CONFIG)]]]);
    });

    it('stays online by what it says, written once a minute', function () {
        ($this->hear)();
        $this->push->heard(1, "{\"event\":\"pong\"}");
        expect($this->node->refresh()->node_heartbeat)->toBeGreaterThan(time() - 5);

        $this->node->update(['node_heartbeat' => 1]);
        $this->push->heard(1, "{\"event\":\"pong\"}");
        expect($this->node->refresh()->node_heartbeat)->toBe(1);
    });

    it('is let go when its key is no longer good', function (Closure $close, string $message) {
        ($this->hear)();
        $close($this->node);

        expect(($this->hear)())->toBe([['error', ['message' => $message]]])
            ->and($this->closed)->toBeTrue()
            ->and($this->push->nodeCount())->toBe(0);
    })->with([
        'site key closed for the node' => [fn (Node $node) => NodeCredential::legacyClose($node->id), 'Invalid request.'],
        'node interface turned off' => [fn () => siteSetting('webAPI', false), 'Invalid request.'],
        'node deleted' => [fn (Node $node) => $node->delete(), 'Node not found.'],
    ]);
});

it('gives nodes of the same class one table, each with its own limit and kind of password', function () {
    $user = nodeApiUser(['node_speedlimit' => 200]);
    $nodes = [
        $this->node,
        nodeApiNode(14, ['offset_port_node' => '8444', 'host' => 'cdn.example.com']),
        nodeApiNode(1, ['offset_port_node' => '8388', 'method' => '2022-blake3-aes-128-gcm', 'server_key' => 'MDEyMzQ1Njc4OWFiY2RlZg==']),
        nodeApiNode(14, ['offset_port_node' => '8445', 'host' => 'cdn.example.com'], ['node_class' => 5]),
    ];

    foreach ($nodes as $id => $node) {
        $this->push->join($id, $this->createRequest('GET', '/ws/node')->withQueryParams(['token' => $_ENV['muKey'], 'node_id' => $node->id]), function (string $message): bool {
            $this->told[] = json_decode($message, true);

            return true;
        }, fn () => null);
    }

    ($this->hear)();
    expect(array_column(array_column($this->told, 'data'), 'users', 'node_id'))->toBe(array_combine(
        array_column($nodes, 'id'),
        array_map(fn (Node $node): array => ($this->read)(PUSH_USERS, $node)['users'], $nodes)
    ))->and($this->push->nodeCount())->toBe(4);
    $user->update(['node_speedlimit' => 30]);
    ($this->hear)();
    expect(array_column(array_column($this->told, 'data'), 'node_id'))->toBe([$nodes[0]->id, $nodes[1]->id, $nodes[2]->id]);
});

it('refuses who polling refuses', function (array $query, string $message) {
    ($this->join)($query + ['node_id' => $this->node->id]);

    expect($this->told[0]['event'])->toBe('error')->and($this->told[0]['data'])->toBe(['message' => $message])
        ->and($this->closed)->toBeTrue()->and($this->push->nodeCount())->toBe(0);
})->with([
    'wrong token' => [['token' => 'wrong'], 'Invalid request.'],
    'no such node' => [['node_id' => 999999999], 'Node not found.'],
]);

it('lets a node go that does not take what it is sent', function () {
    $closed = false;
    $this->push->join(1, $this->createRequest('GET', '/ws/node')->withQueryParams(['token' => $_ENV['muKey'], 'node_id' => $this->node->id]), fn (): bool => false, function () use (&$closed): void {
        $closed = true;
    });

    expect($closed)->toBeTrue()->and($this->push->nodeCount())->toBe(0);
});

it('tells a machine which nodes it has, and serves each of them', function () {
    $second = nodeApiNode(11, ['offset_port_node' => '8444']);
    nodeApiUser();
    $issue = fn (Node $node) => NodeCredential::issue($node->id, 'xboard/machine-3', 'node', hash('sha256', 'three'), time());
    $issue($this->node);
    ($this->join)(['machine_id' => '3', 'token' => 'three']);
    expect(array_column(($this->hear)(), 0))->toBe(['sync.users']);

    $issue($second);
    $said = ($this->hear)();
    expect($said[0])->toBe(['sync.nodes', ['nodes' => [
        ['id' => $this->node->id, 'type' => 'trojan', 'name' => $this->node->name],
        ['id' => $second->id, 'type' => 'vmess', 'name' => $second->name],
    ]]])->and($said[1][0])->toBe('sync.users')->and($this->told[1]['data']['node_id'])->toBe($second->id);

    NodeCredential::revokeByDeployment('xboard/machine-3', $this->node->id, 'node', time());
    expect(($this->hear)())->toBe([['sync.nodes', ['nodes' => [['id' => $second->id, 'type' => 'vmess', 'name' => $second->name]]]]]);

    NodeCredential::revokeByDeployment('xboard/machine-3', $second->id, 'node', time());
    expect(($this->hear)())->toBe([['sync.nodes', ['nodes' => []]]])->and($this->closed)->toBeFalse();
});

describe('the notice that something changed', function () {
    beforeEach(function () {
        siteSetting('traffic_log', false);
        $this->user = nodeApiUser(['transfer_enable' => 1000]);
        PushNotice::send();
    });

    it('is due after a change that nodes see', function (Closure $change) {
        $change($this->user, $this->node);

        expect(PushNotice::send())->toBeTrue()->and(PushNotice::send())->toBeFalse();
    })->with([
        'user banned' => [fn (User $user) => $user->update(['account_standing' => 'banned_manual'])],
        'user added' => [fn () => nodeApiUser()],
        'user deleted' => [fn (User $user) => $user->delete()],
        'traffic given' => [fn (User $user) => Entitlement::addTraffic($user->id, 1)],
        'traffic of everybody cleared' => [fn () => Entitlement::clearUsage()],
        'check-in' => [fn (User $user) => Entitlement::checkIn($user->id, 1)],
        'user out of traffic' => [fn (User $user, Node $node) => NodeService::recordTraffic($node, [new TrafficDelta($user->id, 400, 600)])],
        'node out of traffic' => [function (User $user, Node $node) {
            $node->update(['node_bandwidth_limit' => 500]);
            PushNotice::send();
            NodeService::recordTraffic($node, [new TrafficDelta($user->id, 400, 100)]);
        }],
        'node changed' => [fn (User $user, Node $node) => $node->update(['node_class' => 2])],
        'audit rule added' => [fn () => (new DetectRule(['name' => 'a', 'text' => 'a', 'regex' => 'a', 'type' => 1]))->save()],
        'node key' => [fn (User $user, Node $node) => NodeCredential::issue($node->id, 'xboard/machine-3', 'node', hash('sha256', 'three'), time())],
        'node key revoked' => [function (User $user, Node $node) {
            NodeCredential::issue($node->id, 'xboard/machine-3', 'node', hash('sha256', 'three'), time());
            PushNotice::send();
            NodeCredential::revokeByDeployment('xboard/machine-3', null, null, time());
        }],
        'site key closed' => [fn (User $user, Node $node) => NodeCredential::legacyClose($node->id)],
        'setting' => [fn () => Config::set('keep_connect', '1')],
    ]);

    it('is not due after what happens all the time', function (Closure $change) {
        $change($this->user, $this->node);

        expect(PushNotice::send())->toBeFalse();
    })->with([
        'traffic' => [fn (User $user, Node $node) => NodeService::recordTraffic($node, [new TrafficDelta($user->id, 400, 599)])],
        'heartbeat' => [fn (User $user, Node $node) => NodeService::beat($node)],
        'login' => [fn (User $user) => $user->update(['last_login_time' => time()])],
    ]);
});

describe('the addresses that a node reports', function () {
    beforeEach(function () {
        ($this->join)(['node_id' => $this->node->id]);
        $this->user = nodeApiUser(['node_iplimit' => 1]);
        $this->other = nodeApiUser();
        ($this->hear)();
        $this->say = fn (array $devices, ?int $node_id = null): bool => $this->push->heard(1, json_encode([
            'event' => 'report.devices',
            'data' => $node_id === null ? (object) $devices : ['node_id' => $node_id, 'devices' => (object) $devices],
        ]));
        $this->rows = fn (): array => OnlineLog::query()->where('last_time', '>', time() - NodeService::ALIVE_WINDOW)->orderBy('ip')->get()
            ->map(fn (OnlineLog $row): array => [$row->user_id, $row->ip, $row->node_id])->all();
        $this->counts = static function (): array {
            $counts = NodeService::aliveCounts();
            ksort($counts);

            return $counts;
        };
        $this->pass = fn (int $seconds) => OnlineLog::query()->decrement('last_time', $seconds);
        // What the site is given, by the minutes that $do ends
        $this->given = function (Closure $do): array {
            $site = new class() extends Extension {
                public array $given = [];

                public function aliveIpsRecorded(Node $node, array $ips, int $now): void
                {
                    foreach ($ips as $alive) {
                        $this->given[] = "{$node->id}: {$alive->user_id} {$alive->ip}";
                    }
                }
            };
            $use = Closure::bind(static function (?Extension $site): void {
                self::$site = $site;
            }, null, Extension::class);
            $minutes = [];
            $core = Extension::get();
            $use($site);

            try {
                $do(function () use ($site, &$minutes): void {
                    $minutes[] = $site->given;
                    $site->given = [];
                });
            } finally {
                $use($core);
            }

            return $minutes;
        };
    });

    it('are kept, and looked at once for who has too many', function () {
        expect(($this->say)([$this->other->id => ['203.0.113.5']]))->toBeFalse()
            ->and(($this->say)([$this->user->id => ['203.0.113.5', '203.0.113.6']]))->toBeTrue()
            ->and(($this->counts)())->toBe([$this->user->id => 2, $this->other->id => 1])
            ->and(($this->hear)())->toBe([['sync.user.delta', ['action' => 'remove', 'users' => [['id' => $this->user->id]]]]]);
    });

    it('are written only when they have changed, and last as long as the node is connected', function () {
        ($this->say)([$this->user->id => ['203.0.113.5'], $this->other->id => ['2001:db8::1']]);
        ($this->pass)(60);
        $written = OnlineLog::query()->max('last_time');
        ($this->say)([$this->other->id => ['2001:db8::1'], $this->user->id => ['203.0.113.5']]);
        expect(OnlineLog::query()->max('last_time'))->toBe($written);

        $this->push->renewDevices();
        ($this->pass)(60);
        expect(NodeService::aliveCounts())->toHaveCount(2);
        $this->push->leave(1);
        $this->push->renewDevices();
        ($this->pass)(60);
        expect(NodeService::aliveCounts())->toBe([]);
    });

    it('are given to the site once a minute, however often others come and go', function () {
        $minutes = ($this->given)(function (Closure $minute): void {
            ($this->say)([$this->user->id => ['203.0.113.5']]);
            $minute();

            foreach (range(1, 3) as $_) {
                ($this->pass)(60);
                $this->push->renewDevices();
                ($this->say)([$this->user->id => ['203.0.113.5'], $this->other->id => ['203.0.113.6']]);
                ($this->say)([$this->user->id => ['203.0.113.5']]);
                $minute();
            }
        });
        $stays = "{$this->node->id}: {$this->user->id} 203.0.113.5";
        $comes = "{$this->node->id}: {$this->other->id} 203.0.113.6";

        expect($minutes)->toBe([[$stays], [$stays, $comes], [$stays, $comes], [$stays, $comes]]);
    });

    it('end with those who have left', function () {
        ($this->say)([$this->user->id => ['203.0.113.5'], $this->other->id => ['203.0.113.6']]);
        ($this->pass)(1);
        ($this->say)([$this->other->id => ['203.0.113.6']]);
        ($this->pass)(60);
        $this->push->renewDevices();
        ($this->pass)(60);
        expect(NodeService::aliveCounts())->toBe([$this->other->id => 1]);

        ($this->say)([]);
        $this->push->renewDevices();
        ($this->pass)(60);
        expect(NodeService::aliveCounts())->toBe([]);
    });

    it('may also come over HTTP, where the node says a change only once', function () {
        PushStatus::alive(1);
        $report = fn (array $body) => $this->post('/api/v2/server/report', $body + ['token' => $_ENV['muKey'], 'node_id' => $this->node->id, 'status' => ['cpu' => 1]]);
        $online = function (): array {
            ($this->pass)(100);
            $this->push->renewDevices();

            return ($this->counts)();
        };

        ($this->say)([$this->user->id => ['203.0.113.5']]);
        $report(['online' => [$this->user->id => 1]]);
        expect($online())->toBe([$this->user->id => 1]);

        $report(['alive' => [$this->other->id => ['203.0.113.6']], 'online' => [$this->other->id => 1]]);
        expect($online())->toBe([$this->other->id => 1]);

        ($this->say)([$this->user->id => ['203.0.113.5']]);
        expect($online())->toBe([$this->user->id => 1]);

        $report([]);
        expect($online())->toBe([]);
    });

    it('last as long as a node that polls reports them, changed or not', function (bool $runs) {
        $runs ? PushStatus::alive(0) : (new Cache())->initRedis()->del('node_push');
        $this->push->leave(1);
        $report = fn (array $body) => $this->post('/api/v2/server/report', $body + ['token' => $_ENV['muKey'], 'node_id' => $this->node->id, 'status' => ['cpu' => 1]]);
        $minutes = function (array $body) use ($report): array {
            foreach (range(1, 3) as $_) {
                ($this->pass)(60);
                $report($body);
            }

            ($this->pass)(60);

            return ($this->counts)();
        };
        $both = [$this->user->id => 1, $this->other->id => 1];
        $alive = [$this->user->id => ['203.0.113.5'], $this->other->id => ['203.0.113.6']];

        expect($minutes(['alive' => $alive, 'online' => $both]))->toBe($both)
            ->and($minutes(['online' => $both]))->toBe($both)
            ->and($minutes([]))->toBe([])
            ->and($minutes(['online' => $both]))->toBe([]);
    })->with(['while the push runs' => [true], 'without it' => [false]]);

    it('are not lost with Redis', function () {
        ($this->say)([$this->user->id => ['203.0.113.5']]);
        (new Cache())->initRedis()->del('node_online:' . $this->node->id);
        ($this->pass)(100);
        $this->push->renewDevices();

        expect(NodeService::aliveCounts())->toBe([$this->user->id => 1])
            ->and((new Cache())->initRedis()->exists('node_online:' . $this->node->id))->toBe(1);
    });

    it('stay with each node that a user is on', function () {
        $second = nodeApiNode(14, ['offset_port_node' => '8444', 'host' => 'cdn.example.com']);
        $this->push->join(
            2,
            $this->createRequest('GET', '/ws/node')->withQueryParams(['token' => $_ENV['muKey'], 'node_id' => $second->id]),
            fn (): bool => true,
            fn () => null
        );
        $here = json_encode(['event' => 'report.devices', 'data' => (object) [$this->user->id => ['203.0.113.5']]]);
        $minutes = ($this->given)(function (Closure $minute) use ($here): void {
            $this->push->heard(1, $here);
            $this->push->heard(2, $here);
            $minute();

            foreach (range(1, 3) as $_) {
                ($this->pass)(60);
                $this->push->renewDevices();
                $minute();
            }

            $this->push->heard(2, json_encode(['event' => 'report.devices', 'data' => (object) []]));
            ($this->pass)(100);
            $this->push->renewDevices();
            $minute();
        });
        $said = fn (Node $node): string => "{$node->id}: {$this->user->id} 203.0.113.5";
        $both = [$said($this->node), $said($second)];

        expect($minutes)->toBe([$both, $both, $both, $both, [$said($this->node)]])
            ->and(NodeService::aliveCounts())->toBe([$this->user->id => 1]);
    });

    it('belong to the node of the machine that they came from', function () {
        $second = nodeApiNode(11, ['offset_port_node' => '8444']);
        foreach ([$this->node, $second] as $node) {
            NodeCredential::issue($node->id, 'xboard/machine-3', 'node', hash('sha256', 'three'), time());
        }
        ($this->join)(['machine_id' => '3', 'token' => 'three']);
        ($this->say)([$this->user->id => ['203.0.113.5']], $second->id);
        ($this->say)([$this->user->id => ['203.0.113.6']], 999999999);
        ($this->say)([$this->user->id => ['203.0.113.7']]);

        expect(($this->rows)())->toBe([[$this->user->id, '::ffff:203.0.113.5', $second->id]]);
    });
});

it('tells of audit rules that only the other interface has', function () {
    ($this->join)(['node_id' => $this->node->id]);
    ($this->hear)();
    (new DetectRule(['name' => 'a', 'text' => 'a', 'regex' => 'abcd', 'type' => 2]))->save();

    expect(array_column(($this->hear)(), 0))->toBe(['sync.config']);
});

it('is in the system status only where it was started', function () {
    expect(Health::checks())->not->toHaveKey('节点推送');
    PushStatus::alive(2);
    expect(Health::checks()['节点推送']['status'])->toBe('ok');
    (new Cache())->initRedis()->set('node_push', json_encode(['time' => time() - 60, 'nodes' => 2]));
    expect(Health::checks()['节点推送']['status'])->toBe('warning');
});

it('says why it does not start where a function of pcntl is turned off', function (string $function) {
    $site = new Site();
    exec('cd ' . escapeshellarg($site->path) . ' && timeout 10 ' . escapeshellarg(PHP_BINARY) . ' -d disable_functions=' . $function . ' xcat NodePush 127.0.0.1:0 2>&1', $output, $code);
    $site->remove();

    expect(implode(PHP_EOL, $output))->toBe('命令行的 PHP 没有 pcntl 扩展，或者它的函数被 disable_functions 关掉了，节点推送起不来')->and($code)->toBe(1);
})->with(['pcntl_signal', 'pcntl_signal_dispatch', 'pcntl_alarm', 'pcntl_fork', 'pcntl_wait']);

<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Config;
use App\Models\Node;
use App\Services\DB;
use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use function array_column;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function array_unique;
use function count;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;
use function strlen;
use function time;
use const JSON_THROW_ON_ERROR;

/**
 * 推送进程里不管网络的那一半：谁连着、告诉过它什么、现在该告诉它什么
 */
final class NodePush
{
    // 节点一连上自己也拉一次用户表，这一份可能比推过的旧，却晚到；Xboard-Node 等它最多 30 秒，过后整份再发一次才盖得掉
    public const REPEAT_AFTER = 35;
    // 短于两次 ping 的间隔，只回 pong 的才赶得上每次都写
    private const BEAT_EVERY = 50;
    // Two pings without an answer
    private const LOST_AFTER = 120;
    // 几百个节点同时连回来时，一轮最多排这么多字节，剩下的等下一轮，不然内存装不下
    private const FULL_TABLES_AT_ONCE = 64 * 1024 * 1024;

    /** @var array<int, PushPeer> */
    private array $peers = [];

    /** @var array<int, Node> */
    private array $nodes = [];

    /** @var array<string, UserTable> 键见 UniProxyFormat::usersKey() */
    private array $tables = [];

    private OnlineSnapshots $online;
    private ?string $access = null;
    private int $budget = 0;

    /**
     * @param Closure(string): void $log
     */
    public function __construct(private readonly Closure $log)
    {
        $this->online = new OnlineSnapshots();
    }

    /**
     * @param int $id 这条连接的编号
     * @param Closure(string): bool $send
     * @param Closure(?string): void $close
     */
    public function join(int $id, ServerRequestInterface $request, Closure $send, Closure $close): void
    {
        $peer = new PushPeer($request, $send, $close);

        try {
            $this->admit($peer);
        } catch (NodeRefused $e) {
            $close(self::message('error', ['message' => $e->getMessage()]));

            return;
        }

        $this->peers[$id] = $peer;
        ($this->log)('connected: node ' . implode(', ', $peer->node_ids));
        $this->send($id, self::message('auth.success', $peer->nodes === null
            ? ['node_id' => $peer->node_ids[0]]
            : ['node_ids' => $peer->node_ids]));
    }

    public function leave(int $id): void
    {
        if (isset($this->peers[$id])) {
            ($this->log)('disconnected: node ' . implode(', ', $this->peers[$id]->node_ids));
            unset($this->peers[$id]);
        }
    }

    /**
     * 连着推送时节点不再来拉，在线时间靠它说的话记；按机器连的 Xboard-Node 不发 node.status，只回 ping，所以说什么都算
     *
     * @return bool 要不要马上比一遍
     */
    public function heard(int $id, string $message): bool
    {
        $peer = $this->peers[$id] ?? null;

        if ($peer === null) {
            return false;
        }

        $peer->heard_at = time();

        if ($peer->heard_at - $peer->beaten_at >= self::BEAT_EVERY) {
            $peer->beaten_at = $peer->heard_at;

            foreach ($this->nodesOf($peer) as $node) {
                NodeService::beat($node);
            }
        }

        $said = json_decode($message, true);

        return is_array($said) && ($said['event'] ?? null) === 'report.devices' && $this->recordDevices($peer, $said['data'] ?? null);
    }

    /**
     * 没有新的在线地址，就是上一份还算数
     */
    public function renewDevices(): void
    {
        $nodes = [];

        foreach ($this->peers as $peer) {
            $nodes += $this->nodesOf($peer);
        }

        $this->online->renew($nodes);
    }

    public function ping(): void
    {
        foreach ($this->peers as $id => $peer) {
            if (time() - $peer->heard_at > self::LOST_AFTER) {
                $this->drop($id, null);
            } else {
                $this->send($id, self::message('ping'));
            }
        }
    }

    /**
     * 连着几个节点
     */
    public function nodeCount(): int
    {
        return count(array_unique(array_merge(...array_column($this->peers, 'node_ids'))));
    }

    /**
     * 和上次告诉节点的比一遍，变了的发出去
     *
     * @return bool 是不是都说到了，不是的话还要再来一遍
     */
    public function compare(): bool
    {
        Config::reload();

        if ($this->peers === []) {
            $this->tables = [];

            return true;
        }

        $this->nodes = Node::all()->sortBy('id')->keyBy('id')->all();
        $this->checkAccess();
        $routes = UniProxyFormat::routes();
        $rules = NodeService::auditRules()->toJson();
        $last = $this->tables;
        $this->tables = [];
        $served = [];
        $this->budget = self::FULL_TABLES_AT_ONCE;

        foreach ($this->peers as $id => $peer) {
            $nodes = $this->nodesOf($peer);
            $this->tellNodes($id, $peer, $nodes);

            foreach ($nodes as $node) {
                $key = UniProxyFormat::usersKey($node);
                // 没有用户时拿来顶替的那个，每个节点不一样
                $key .= ($served[NodeService::audience($node)] ??= NodeService::currentUsers($node)) === [] ? ':' . $node->id : '';
                $this->tables[$key] ??= self::table($node, $served[NodeService::audience($node)], $last[$key] ?? null);
                $config = json_encode(UniProxyFormat::config($node, $routes), JSON_THROW_ON_ERROR);
                // 走 /mod_mu 的把 sync.config 当通知，它们从自己的接口取的比 $config 里的多
                $settings = $config . $node->custom_config . $node->server . $node->node_speedlimit . $rules;
                $this->tell($id, $peer, $node, $this->tables[$key], $config, $settings);
            }
        }

        return $this->budget > 0;
    }

    /**
     * @param mixed $data 按机器连的写成 {node_id, devices}，别的也可以只有 devices 那一层
     */
    private function recordDevices(PushPeer $peer, mixed $data): bool
    {
        $wrapped = is_array($data) && isset($data['devices']);
        $node_id = $peer->nodes === null ? $peer->node_ids[0] : (int) ($data['node_id'] ?? 0);
        $node = $this->nodesOf($peer)[$node_id] ?? null;
        $ips = UniProxyFormat::aliveIps($wrapped ? $data['devices'] : $data);

        return $node !== null && $ips !== null && $this->online->replace($node, $ips);
    }

    /**
     * 钥匙、节点或相关设置变了，就让每个连着的重新过一遍鉴权
     *
     * @throws Throwable 数据库出错时，下一轮再来
     */
    private function checkAccess(): void
    {
        $access = json_encode([
            Config::obtain('webAPI'),
            Config::obtain('checkNodeIp'),
            array_map(static fn (Node $node): array => [$node->legacy_mu_allowed, $node->ipv4, $node->ipv6], $this->nodes),
            DB::table('node_credential')->orderBy('id')->get(['id', 'node_id', 'purpose', 'revoked_at']),
        ], JSON_THROW_ON_ERROR);

        if ($access === $this->access) {
            return;
        }

        foreach ($this->peers as $id => $peer) {
            try {
                $this->admit($peer);
            } catch (NodeRefused $e) {
                $this->drop($id, self::message('error', ['message' => $e->getMessage()]));
            }
        }

        $this->access = $access;
    }

    /**
     * @throws NodeRefused
     */
    private function admit(PushPeer $peer): void
    {
        $query = $peer->request->getQueryParams();
        $key = $query['token'] ?? null;

        if (isset($query['machine_id'])) {
            $nodes = NodeAuth::machineNodes($peer->request, $key);
            $peer->nodes ??= UniProxyFormat::nodes($nodes);
        } else {
            // node 是握手时写进地址的，见 UniProxy::pushUrl()
            $nodes = array_filter([NodeAuth::authenticate($peer->request, $key, $query['node'] ?? $query['node_id'] ?? null)->node]);

            if (UniProxyFormat::nodes($nodes) === []) {
                throw new NodeRefused('Node not found.');
            }
        }

        $peer->node_ids = array_column($nodes, 'id');
        // 比第一遍之前它就可能开口
        $this->nodes += array_column($nodes, null, 'id');
    }

    /**
     * @return array<int, Node>
     */
    private function nodesOf(PushPeer $peer): array
    {
        return array_filter(
            array_intersect_key($this->nodes, array_flip($peer->node_ids)),
            static fn (Node $node): bool => NodeSpec::of($node)->protocol() !== null
        );
    }

    /**
     * @param array<int, Node> $nodes
     */
    private function tellNodes(int $id, PushPeer $peer, array $nodes): void
    {
        $peer->told = array_intersect_key($peer->told, $nodes);

        if ($peer->nodes === null) {
            return;
        }

        $list = UniProxyFormat::nodes($nodes);

        if ($list !== $peer->nodes) {
            $peer->nodes = $list;
            $this->send($id, self::message('sync.nodes', ['nodes' => $list]));
        }
    }

    private function tell(int $id, PushPeer $peer, Node $node, UserTable $table, string $config, string $settings): void
    {
        $told = $peer->told[$node->id] ?? null;

        if ($this->budget > 0 && ($told === null || ! $told->repeated && time() - $told->since >= self::REPEAT_AFTER)) {
            $this->budget -= strlen($table->json());

            if ($told !== null) {
                $this->send($id, self::about($node, 'sync.config', '"config":' . $config));
            }

            $this->send($id, self::about($node, 'sync.users', '"users":' . $table->json()));
            $peer->told[$node->id] = new PushedNode($table, $settings, $told->since ?? time(), $told !== null);

            return;
        }

        if ($told === null) {
            return;
        }

        if ($told->settings !== $settings) {
            $told->settings = $settings;
            $this->send($id, self::about($node, 'sync.config', '"config":' . $config));
        }

        if ($told->table !== $table) {
            foreach ($table->changesFrom($told->table) as $action => $users) {
                if ($users !== null) {
                    $this->send($id, self::about($node, 'sync.user.delta', '"action":"' . $action . '","users":' . $users));
                }
            }

            $told->table = $table;
        }
    }

    private function send(int $id, string $message): void
    {
        $peer = $this->peers[$id] ?? null;

        if ($peer !== null && ! ($peer->send)($message)) {
            $this->drop($id, null);
        }
    }

    private function drop(int $id, ?string $message): void
    {
        $peer = $this->peers[$id];
        $this->leave($id);
        ($peer->close)($message);
    }

    /**
     * @param list<\stdClass> $served
     */
    private static function table(Node $node, array $served, ?UserTable $last): UserTable
    {
        $users = array_column(UniProxyFormat::users($node, $served), null, 'id');

        return $last !== null && $last->users === $users ? $last : new UserTable($users);
    }

    /**
     * @param string $fields 编好的 JSON，不带外面的花括号
     */
    private static function about(Node $node, string $event, string $fields): string
    {
        return '{"event":"' . $event . '","data":{"node_id":' . $node->id . ',' . $fields . '},"timestamp":' . time() . '}';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function message(string $event, array $data = []): string
    {
        return json_encode(['event' => $event, 'data' => (object) $data, 'timestamp' => time()], JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Services\Import\OldNode;
use App\Services\Import\OldSite;
use App\Services\Import\OldTemplates;
use App\Services\Import\OldTrial;
use App\Services\Import\OldUser;
use App\Services\Import\V2boardNodes;
use App\Services\Import\XboardNodes;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use PDO;
use Psr\Http\Message\RequestInterface;

/**
 * A V2Board or Xboard site: node tables in memory, and what it answers to back ends and clients.
 */
final class OldPanel implements OldSite
{
    public const TOKEN = 'old-server-token';
    private const TYPES = ['hysteria' => 'hysteria2'];

    public readonly Connection $db;

    /**
     * @var array<string, array{config: array<string, mixed>, proxy: array<string, mixed>|null, group_ids: list<int>, name: string}>
     */
    public array $answers = [];

    /**
     * @var array<int, OldUser>
     */
    public array $users = [];

    public string $path = '/api/v1/client/subscribe';

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? new SQLiteConnection(new PDO('sqlite::memory:'));
    }

    /**
     * @param string $type as the table is called after v2_server_
     * @param array<string, mixed> $row arrays become JSON
     * @param array<string, mixed> $config what UniProxy/config gives for it
     * @param array<string, mixed>|null $proxy what a Clash subscription has for it, {uuid} stands for that of the user
     */
    public function addNode(string $type, array $row, array $config = [], ?array $proxy = null): void
    {
        $table = 'v2_server_' . $type;
        $count = $this->db->getSchemaBuilder()->hasTable($table) ? $this->db->table($table)->count() : 0;
        $row += [
            'id' => $count + 1, 'group_id' => ['1'], 'parent_id' => null, 'name' => $type . ' ' . ($count + 1), 'host' => 'old.example.com',
            'port' => '443', 'server_port' => 10443, 'rate' => '1', 'show' => 1, 'sort' => $count, 'created_at' => 1650086401,
        ];
        $this->insert($table, $row);
        $this->answers[(self::TYPES[$type] ?? $type) . ':' . $row['id']] = self::answers($row, $row['group_id'], $config, $proxy);
    }

    /**
     * As addNode, for an Xboard.
     */
    public function addXboardNode(string $type, array $row, array $config = [], ?array $proxy = null): void
    {
        $count = $this->db->getSchemaBuilder()->hasTable('v2_server') ? $this->db->table('v2_server')->count() : 0;
        $row += [
            'id' => $count + 1, 'type' => $type, 'code' => null, 'group_ids' => ['1'], 'parent_id' => null, 'name' => $type . ' ' . ($count + 1),
            'host' => 'old.example.com', 'port' => '443', 'server_port' => 10443, 'rate' => '1.00', 'show' => 1, 'sort' => $count, 'machine_id' => null,
            'enabled' => 1, 'created_at' => '2022-04-16 13:20:01', 'custom_outbounds' => null, 'custom_routes' => null, 'cert_config' => null,
            'rate_time_enable' => 0, 'rate_time_ranges' => null, 'transfer_enable' => null, 'u' => 0, 'd' => 0, 'protocol_settings' => [],
        ];
        $this->insert('v2_server', $row);
        $this->ensureTable('v2_server_machine', ['id', 'token', 'is_active']);
        $answers = self::answers($row, $row['group_ids'], $config, $proxy);
        $type = self::TYPES[$type] ?? $type;
        $this->answers[$type . ':' . $row['id']] = $answers;

        if ($row['code'] !== null) {
            $this->answers[$type . ':' . $row['code']] = $answers;
            $this->answers[':' . $row['code']] ??= $answers;
        }
    }

    public function addUser(int $id, int $group_id, array $attributes = []): OldUser
    {
        $uuid = sprintf('00000000-0000-4000-8000-%012d', $id);

        return $this->users[$id] = new OldUser(...$attributes + [
            'id' => $id, 'email' => 'old' . $id . '@example.com', 'password_hash' => 'x', 'uuid' => $uuid, 'subscribe_token' => 'token' . $id,
            'balance' => '1.50', 'commission' => '0.25', 'up' => 0, 'down' => 0, 'traffic' => 1 << 30, 'plan_id' => 1, 'group_id' => $group_id,
            'expires_at' => time() + 86400, 'next_reset_at' => null, 'speed_limit' => 0, 'device_limit' => 0, 'renews' => false,
            'is_banned' => false, 'is_admin' => false, 'is_staff' => false, 'invited_by' => null, 'telegram_id' => null, 'remark' => '',
            'registered_at' => 1650000000, 'last_login_at' => 0, 'last_used_at' => 0,
        ]);
    }

    public function http(): Client
    {
        return new Client(['base_uri' => 'http://old.test', 'http_errors' => false, 'handler' => fn (RequestInterface $request) => Create::promiseFor(
            $this->answer($request)
        )]);
    }

    public function users(): iterable
    {
        return $this->users;
    }

    public function settings(): array
    {
        return [];
    }

    public function plans(): array
    {
        return [];
    }

    public function orders(): iterable
    {
        return [];
    }

    /**
     * @return list<OldNode>
     */
    public function nodes(): array
    {
        return $this->nodeRows()->all();
    }

    public function trial(): ?OldTrial
    {
        return null;
    }

    public function addresses(): array
    {
        return [];
    }

    public function lostNodes(): array
    {
        return $this->nodeRows()->lost();
    }

    public function coupons(): array
    {
        return [];
    }

    public function giftCards(): array
    {
        return [];
    }

    public function inviteCodes(): array
    {
        return [];
    }

    public function tickets(): iterable
    {
        return [];
    }

    public function notices(): array
    {
        return [];
    }

    public function articles(): array
    {
        return [];
    }

    public function commissions(): iterable
    {
        return [];
    }

    public function templates(): OldTemplates
    {
        return new OldTemplates();
    }

    public function obstacles(): array
    {
        return [];
    }

    public function leftBehind(): array
    {
        return $this->nodeRows()->leftBehind();
    }

    public function warnings(): array
    {
        return [];
    }

    public function subscribePath(): string
    {
        return $this->path;
    }

    public function serverToken(): string
    {
        return self::TOKEN;
    }

    private function nodeRows(): V2boardNodes
    {
        return $this->db->getSchemaBuilder()->hasTable('v2_server') ? XboardNodes::of($this->db, time()) : V2boardNodes::of($this->db);
    }

    private static function answers(array $row, array $group_ids, array $config, ?array $proxy): array
    {
        return [
            'config' => $config + ['server_port' => $row['server_port'], 'base_config' => ['push_interval' => 60, 'pull_interval' => 60]],
            'proxy' => $proxy === null || $row['show'] !== 1
                ? null
                : $proxy + ['name' => $row['name'], 'server' => $row['host'], 'port' => (int) $row['port'], 'udp' => true],
            'group_ids' => array_map(intval(...), $group_ids),
            'name' => $row['name'],
        ];
    }

    private function insert(string $table, array $row): void
    {
        $this->ensureTable($table, array_keys($row));
        $this->db->table($table)->insert(array_map(static fn (mixed $value): mixed => is_array($value) ? json_encode($value) : $value, $row));
    }

    private function answer(RequestInterface $request): Response
    {
        parse_str($request->getUri()->getQuery(), $query);
        $path = $request->getUri()->getPath();

        if ($path === '/healthz') {
            return new Response(404);
        }

        $token = str_contains($this->path, '{token}') ? substr($path, strrpos($path, '/') + 1) : $query['token'] ?? '';

        foreach ($this->users as $user) {
            if ($user->subscribe_token === $token && $path === strtr($this->path, ['{token}' => $token])) {
                return new Response(200, [], match ($query['flag']) {
                    'meta' => yaml_emit(['proxies' => $this->proxies($user)], YAML_UTF8_ENCODING),
                    'surge', 'surfboard' => $this->surge($user),
                    'quantumult%20x' => $this->quantumultX($user),
                });
            }
        }

        $node = $this->answers[($query['node_type'] ?? '') . ':' . $query['node_id']] ?? null;

        if ($query['token'] !== self::TOKEN || $node === null) {
            return new Response(500, [], json_encode(['message' => $node === null ? 'server is not exist' : 'token is error']));
        }

        return new Response(200, [], json_encode(str_ends_with($path, '/user') ? ['users' => $this->usersOf($node['group_ids'])] : $node['config']));
    }

    /**
     * @param list<int> $group_ids
     */
    private function usersOf(array $group_ids): array
    {
        return array_values(array_map(static fn (OldUser $user): array => [
            'id' => $user->id, 'uuid' => $user->uuid, 'speed_limit' => $user->speed_limit ?: null,
        ], array_filter($this->users, static fn (OldUser $user): bool => in_array($user->group_id, $group_ids, true) && ! $user->is_banned
            && $user->up + $user->down < $user->traffic && ($user->expires_at === null || $user->expires_at >= time()))));
    }

    private function proxies(OldUser $user): array
    {
        $proxies = [];

        foreach (array_column($this->answers, null, 'name') as $node) {
            if ($node['proxy'] !== null && in_array($user->group_id, $node['group_ids'], true)) {
                $proxies[] = json_decode(strtr(json_encode($node['proxy']), [
                    '{uuid}' => $user->uuid,
                    '{uuid16}' => base64_encode(substr($user->uuid, 0, 16)),
                ]), true);
            }
        }

        return $proxies;
    }

    /**
     * What V2Board 1.7.4 has for all three, which is the type of a node and nothing of how to get there.
     */
    private function lines(OldUser $user, callable $line): string
    {
        $lines = array_map(static fn (array $proxy): string => in_array($proxy['type'], ['vmess', 'trojan'], true)
            || $proxy['type'] === 'ss' && ! str_starts_with($proxy['cipher'], '2022-')
                ? $line($proxy) . "\r\n"
                : '', $this->proxies($user));

        return implode('', $lines);
    }

    private function surge(OldUser $user): string
    {
        return "[General]\r\nloglevel = notify\r\n[Proxy]\r\n" . $this->lines($user, static fn (array $proxy): string => $proxy['name'] . '='
            . $proxy['type'] . ',' . $proxy['server'] . ',' . $proxy['port'] . ',' . match ($proxy['type']) {
                'ss' => 'encrypt-method=' . $proxy['cipher'] . ',password=' . $proxy['password'],
                'vmess' => 'username=' . $proxy['uuid'] . ',vmess-aead=true',
                'trojan' => 'password=' . $proxy['password'],
            } . ',tfo=true,udp-relay=true') . "\r\n[Proxy Group]\r\nProxy = select, auto\r\n";
    }

    private function quantumultX(OldUser $user): string
    {
        return base64_encode($this->lines($user, static fn (array $proxy): string => match ($proxy['type']) {
            'ss' => 'shadowsocks=' . $proxy['server'] . ':' . $proxy['port'] . ',method=' . $proxy['cipher'] . ',password=' . $proxy['password'],
            'vmess' => 'vmess=' . $proxy['server'] . ':' . $proxy['port'] . ',method=chacha20-poly1305,password=' . $proxy['uuid'],
            'trojan' => 'trojan=' . $proxy['server'] . ':' . $proxy['port'] . ',password=' . $proxy['password'] . ',over-tls=true',
        } . ',fast-open=true,udp-relay=true,tag=' . $proxy['name']));
    }

    /**
     * @param list<string> $columns
     */
    private function ensureTable(string $table, array $columns): void
    {
        $schema = $this->db->getSchemaBuilder();

        if (! $schema->hasTable($table)) {
            $schema->create($table, static fn (Blueprint $blueprint) => $blueprint->integer('id')->primary());
        }

        $missing = array_diff($columns, $schema->getColumnListing($table));
        $missing === [] || $schema->table($table, static function (Blueprint $blueprint) use ($missing): void {
            foreach ($missing as $column) {
                in_array($column, ['id', 'parent_id', 'machine_id', 'rate_time_enable', 'enabled', 'is_active'], true)
                    ? $blueprint->integer($column)->nullable()
                    : $blueprint->text($column)->nullable();
            }
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Config;
use App\Models\Node;
use App\Services\DB;
use App\Services\Extension;
use App\Services\RateLimit;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;
use Throwable;
use function hash_equals;
use function in_array;
use function intdiv;
use function is_scalar;
use function is_string;
use function syslog;
use function time;
use const LOG_WARNING;

/**
 * 节点接口唯一的鉴权处：请求能以哪个节点的身份做事只看这里的 $node
 */
final readonly class NodeAuth
{
    /**
     * @param Node|null $node 全站 muKey 的请求没带节点号或节点不存在，或者管几个节点的密钥没带节点号时为 null
     */
    private function __construct(public ?Node $node, public string $purpose)
    {
    }

    /**
     * @param mixed $key 请求里的密钥，原样传入
     * @param mixed $node_id 请求里的节点号，原样传入，没有时为 null
     * @param bool $heartbeat 这个接口给只能报心跳的密钥用
     */
    public static function authenticate(
        ServerRequestInterface $request,
        #[SensitiveParameter]
        mixed $key,
        mixed $node_id,
        bool $heartbeat = false
    ): self {
        return self::limited(
            $request,
            static fn (string $ip): self => self::verify($request, $ip, $key, $node_id, $heartbeat)
        );
    }

    /**
     * 按机器连的后端该起哪些节点。回空的它会全部停掉，所以没见过的密钥要拒绝，都撤销了才是空的
     *
     * @return array<int, Node>
     */
    public static function machineNodes(ServerRequestInterface $request, #[SensitiveParameter] mixed $key): array
    {
        return self::limited($request, static function (string $ip) use ($request, $key): array {
            self::checkSite($request, $key);
            $rows = NodeCredential::find($key)->where('purpose', NodeCredential::PURPOSE_NODE);

            if ($rows->isEmpty()) {
                throw self::refuse('key_invalid', null);
            }

            self::checkIp($ip);

            return (new Node())->whereIn('id', $rows->whereNull('revoked_at')->pluck('node_id'))->orderBy('id')->get()->all();
        });
    }

    /**
     * @template T
     *
     * @param callable(string): T $verify
     *
     * @return T
     */
    private static function limited(ServerRequestInterface $request, callable $verify): mixed
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? '';
        $limit = Config::obtain('enable_rate_limit') ? new RateLimit() : null;

        // 超过限额的 IP 不再验密钥
        if ($limit?->isNodeIpRefused($ip)) {
            throw new NodeRefused('Invalid request.');
        }

        try {
            return $verify($ip);
        } catch (NodeRefused $e) {
            $limit?->checkRateLimit('webapi_ip', $ip);

            throw $e;
        }
    }

    private static function verify(
        ServerRequestInterface $request,
        string $ip,
        #[SensitiveParameter]
        mixed $key,
        mixed $node_id,
        bool $heartbeat
    ): self {
        self::checkSite($request, $key);

        [$auth, $used] = $_ENV['muKey'] !== '' && hash_equals($_ENV['muKey'], $key)
            ? self::bySiteKey($node_id)
            : self::byCredential($key, $node_id);

        self::checkIp($ip);

        if ($auth->purpose !== NodeCredential::PURPOSE_NODE && ! $heartbeat) {
            throw self::refuse('purpose_not_allowed', $auth->node->id);
        }

        if ($used !== null) {
            self::noteUse(...$used);
        }

        if ($auth->node !== null) {
            Extension::get()->nodeRequest($auth->node, $request);
        }

        return $auth;
    }

    private static function checkSite(ServerRequestInterface $request, #[SensitiveParameter] mixed $key): void
    {
        if (! is_string($key) || $key === '' || ! Config::obtain('webAPI') ||
            'https://' . $request->getHeaderLine('Host') !== $_ENV['webAPIUrl']
        ) {
            throw new NodeRefused('Invalid request.');
        }
    }

    private static function checkIp(string $ip): void
    {
        if (Config::obtain('checkNodeIp') && ! in_array($ip, ['127.0.0.1', '::1', '0:0:0:0:0:0:0:1'], true) &&
            ! (new Node())->where('ipv4', $ip)->orWhere('ipv6', $ip)->exists()
        ) {
            throw new NodeRefused('Invalid request IP.');
        }
    }

    /**
     * @return array{self, array{string, int, string, ?int}|null}
     */
    private static function bySiteKey(mixed $node_id): array
    {
        $node = is_scalar($node_id) ? (new Node())->find($node_id) : null;

        if ($node === null) {
            return [new self(null, NodeCredential::PURPOSE_NODE), null];
        }

        if ($node->legacy_mu_allowed === 0) {
            throw self::refuse('legacy_closed', $node->id);
        }

        return [
            new self($node, NodeCredential::PURPOSE_NODE),
            ['node', $node->id, 'legacy_mu_last_used_at', $node->legacy_mu_last_used_at],
        ];
    }

    /**
     * @return array{self, array{string, int, string, ?int}|null}
     */
    private static function byCredential(#[SensitiveParameter] string $key, mixed $node_id): array
    {
        $rows = NodeCredential::find($key);

        if ($rows->isEmpty()) {
            throw self::refuse('key_invalid', null);
        }

        $active = $rows->whereNull('revoked_at');

        if ($node_id === null && $active->count() > 1) {
            return [new self(null, NodeCredential::PURPOSE_NODE), null];
        }

        $row = $node_id === null
            ? $active->first() ?? $rows->first()
            : $rows->first(static fn (object $row): bool => is_scalar($node_id) && (string) $row->node_id === (string) $node_id);

        if ($row === null) {
            throw self::refuse('credential_other_node', (int) $rows->first()->node_id);
        }

        $owner = (int) $row->node_id;

        if ($row->revoked_at !== null) {
            throw self::refuse('credential_revoked', $owner);
        }

        $node = (new Node())->find($owner);

        if ($node === null) {
            throw self::refuse('node_not_found', $owner);
        }

        return [
            new self($node, $row->purpose),
            ['node_credential', (int) $row->id, 'last_used_at', $row->last_used_at === null ? null : (int) $row->last_used_at],
        ];
    }

    /**
     * 一分钟最多写一次，时间只往后走；写不进去不影响请求
     */
    private static function noteUse(string $table, int $id, string $column, ?int $last): void
    {
        $minute = intdiv(time(), 60) * 60;

        if ($last !== null && $last >= $minute) {
            return;
        }

        try {
            DB::table($table)->where('id', $id)
                ->where(static fn ($query) => $query->whereNull($column)->orWhere($column, '<', $minute))
                ->update([$column => $minute]);
        } catch (Throwable $e) {
            syslog(LOG_WARNING, 'node_auth_last_used_write_failed table=' . $table . ' ' . $e::class);
        }
    }

    private static function refuse(string $reason, ?int $node_id): NodeRefused
    {
        syslog(LOG_WARNING, 'node_auth_refused node=' . ($node_id ?? '-') . ' reason=' . $reason);

        return new NodeRefused('Invalid request.');
    }
}

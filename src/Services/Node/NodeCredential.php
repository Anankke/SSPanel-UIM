<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Node;
use App\Services\DB;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use SensitiveParameter;
use stdClass;
use function count;
use function hash;
use function hash_equals;
use function in_array;
use function preg_match;
use function str_starts_with;
use function strlen;

/**
 * 每份部署一把节点密钥，管几个节点就有几行，面板只存 SHA-256；整把撤销的不再启用，关掉的全站 muKey 通道不再打开
 */
final class NodeCredential
{
    public const PURPOSE_NODE = 'node';
    /** 只能拉用户列表报心跳，拿到的是空表 */
    public const PURPOSE_TEST_HEARTBEAT = 'test_heartbeat';
    private const PURPOSES = [self::PURPOSE_NODE, self::PURPOSE_TEST_HEARTBEAT];
    private const DEPLOYMENT_PATTERN = '~\A[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._@-]*\z~';
    private const DEPLOYMENT_PREFIX_PATTERN = '~\A[A-Za-z0-9][A-Za-z0-9._-]*/\z~';
    private const DEPLOYMENT_MAX_LENGTH = 128;

    /**
     * @return Collection<int, stdClass> 这把密钥的每一行，撤销的也在
     */
    public static function find(#[SensitiveParameter] string $key): Collection
    {
        return self::findByVerifier(hash('sha256', $key));
    }

    /**
     * 同一校验值对同一节点、部署、用途再签一次回 unchanged；同一部署在用的 node 密钥可以再签给别的节点，也可以签回撤过的；其余重用都拒绝
     *
     * @return array{result: string, credential: array<string, mixed>}
     */
    public static function issue(
        int $node_id,
        string $deployment,
        string $purpose,
        #[SensitiveParameter]
        string $verifier,
        int $now
    ): array {
        self::checkDeployment($deployment);
        self::checkPurpose($purpose);

        if (hash_equals(hash('sha256', $_ENV['muKey']), $verifier)) {
            throw new NodeCredentialException('verifier_conflict', 3, 'the verifier is already in use');
        }

        if (! (new Node())->where('id', $node_id)->exists()) {
            throw new NodeCredentialException('node_not_found', 4, "node {$node_id} does not exist");
        }

        $wanted = ['node_id' => $node_id, 'deployment' => $deployment, 'purpose' => $purpose];
        $rows = self::findByVerifier($verifier);
        $row = $rows->firstWhere('node_id', $node_id);

        if ($row === null) {
            if ($rows->isNotEmpty()) {
                self::checkShared($rows, $deployment, $purpose);
            }

            try {
                DB::table('node_credential')->insert([...$wanted, 'verifier' => $verifier, 'issued_at' => $now]);
                PushNotice::due();

                return ['result' => 'issued', 'credential' => self::present(self::findByVerifier($verifier)->firstWhere('node_id', $node_id))];
            } catch (UniqueConstraintViolationException) {
                $row = self::findByVerifier($verifier)->firstWhere('node_id', $node_id);
            }
        }

        if ($row->revoked_at !== null) {
            self::checkShared($rows, $deployment, $purpose);
            DB::table('node_credential')->where('id', $row->id)->update(['issued_at' => $now, 'revoked_at' => null]);
            PushNotice::due();

            return ['result' => 'issued', 'credential' => self::present(self::findByVerifier($verifier)->firstWhere('node_id', $node_id))];
        }

        if ([$row->deployment, $row->purpose] !== [$deployment, $purpose]) {
            throw new NodeCredentialException('verifier_conflict', 3, 'the verifier is already in use');
        }

        return ['result' => 'unchanged', 'credential' => self::present($row)];
    }

    /**
     * 把一份部署已经在用的密钥再签给一个节点
     *
     * @return array{result: string, credential: array<string, mixed>}
     */
    public static function issueSameKey(int $node_id, string $deployment, int $now): array
    {
        $verifiers = self::query(null, $deployment, self::PURPOSE_NODE)->whereNull('revoked_at')->distinct()->pluck('verifier');

        if (count($verifiers) !== 1) {
            throw new NodeCredentialException(
                count($verifiers) === 0 ? 'credential_not_found' : 'verifier_ambiguous',
                4,
                'the deployment has ' . count($verifiers) . ' node keys in use, not one'
            );
        }

        return self::issue($node_id, $deployment, self::PURPOSE_NODE, $verifiers[0], $now);
    }

    /**
     * @return array{result: string, matched: int, revoked: array<int, int>, already_revoked: array<int, int>}
     */
    public static function revokeById(int $credential_id, ?string $deployment, int $now): array
    {
        $query = self::query(null, $deployment, null)->where('id', $credential_id);

        if (! $query->exists()) {
            throw new NodeCredentialException(
                'credential_not_found',
                4,
                "credential {$credential_id} does not exist" . ($deployment === null ? '' : ' in that deployment')
            );
        }

        return self::revoke($query, $now);
    }

    /**
     * @return array{result: string, matched: int, revoked: array<int, int>, already_revoked: array<int, int>}
     */
    public static function revokeByDeployment(string $deployment, ?int $node_id, ?string $purpose, int $now): array
    {
        return self::revoke(self::query($node_id, $deployment, $purpose), $now);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function list(
        ?int $node_id,
        ?string $deployment,
        ?string $deployment_prefix,
        ?string $purpose,
        bool $include_revoked
    ): array {
        if ($deployment_prefix !== null && (strlen($deployment_prefix) > self::DEPLOYMENT_MAX_LENGTH ||
            preg_match(self::DEPLOYMENT_PREFIX_PATTERN, $deployment_prefix) !== 1)) {
            throw new NodeCredentialException('invalid_deployment', 2, 'a deployment prefix is <host>/');
        }

        $query = self::query($node_id, $deployment, $purpose);

        if (! $include_revoked) {
            $query->whereNull('revoked_at');
        }

        return $query->orderBy('id')->get()
            ->filter(static fn (object $row): bool => str_starts_with($row->deployment, $deployment_prefix ?? ''))
            ->map(static fn (object $row): array => self::present($row))
            ->values()
            ->all();
    }

    public static function legacyClose(int $node_id): string
    {
        $node = (new Node())->where('id', $node_id);

        if (! $node->exists()) {
            throw new NodeCredentialException('node_not_found', 4, "node {$node_id} does not exist");
        }

        PushNotice::due();

        return $node->where('legacy_mu_allowed', '<>', 0)->update(['legacy_mu_allowed' => 0]) > 0 ? 'closed' : 'unchanged';
    }

    /**
     * @return array<int, array{node_id: int, legacy_mu_last_used_at: ?int}>
     */
    public static function legacyList(): array
    {
        return (new Node())->where('legacy_mu_allowed', '<>', 0)->orderBy('id')->get()
            ->map(static fn (Node $node): array => [
                'node_id' => $node->id,
                'legacy_mu_last_used_at' => $node->legacy_mu_last_used_at,
            ])
            ->all();
    }

    /**
     * @return Collection<int, stdClass>
     */
    private static function findByVerifier(#[SensitiveParameter] string $verifier): Collection
    {
        return DB::table('node_credential')->where('verifier', $verifier)->orderBy('id')->get();
    }

    /**
     * @param Collection<int, stdClass> $rows
     */
    private static function checkShared(Collection $rows, string $deployment, string $purpose): void
    {
        if ($rows->whereNull('revoked_at')->isEmpty()) {
            throw new NodeCredentialException(
                'verifier_revoked',
                3,
                'the verifier belongs to a revoked credential; issue a new key'
            );
        }

        if ($purpose !== self::PURPOSE_NODE || $rows->contains(
            static fn (stdClass $row): bool => [$row->deployment, $row->purpose] !== [$deployment, $purpose]
        )) {
            throw new NodeCredentialException('verifier_conflict', 3, 'the verifier is already in use');
        }
    }

    private static function query(?int $node_id, ?string $deployment, ?string $purpose): Builder
    {
        $query = DB::table('node_credential');

        if ($node_id !== null) {
            $query->where('node_id', $node_id);
        }

        if ($deployment !== null) {
            self::checkDeployment($deployment);
            $query->where('deployment', $deployment);
        }

        if ($purpose !== null) {
            self::checkPurpose($purpose);
            $query->where('purpose', $purpose);
        }

        return $query;
    }

    /**
     * @return array{result: string, matched: int, revoked: array<int, int>, already_revoked: array<int, int>}
     */
    private static function revoke(Builder $query, int $now): array
    {
        return DB::connection()->transaction(static function () use ($query, $now): array {
            [$already, $active] = $query->orderBy('id')->lockForUpdate()->get(['id', 'revoked_at'])
                ->partition(static fn (object $row): bool => $row->revoked_at !== null);
            $ids = $active->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

            if ($ids !== []) {
                DB::table('node_credential')->whereIn('id', $ids)->update(['revoked_at' => $now]);
                PushNotice::due();
            }

            return [
                'result' => 'revoked',
                'matched' => count($already) + count($active),
                'revoked' => $ids,
                'already_revoked' => $already->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(object $row): array
    {
        return [
            'credential_id' => (int) $row->id,
            'node_id' => (int) $row->node_id,
            'deployment' => $row->deployment,
            'purpose' => $row->purpose,
            'issued_at' => (int) $row->issued_at,
            'revoked_at' => $row->revoked_at === null ? null : (int) $row->revoked_at,
            'last_used_at' => $row->last_used_at === null ? null : (int) $row->last_used_at,
            'status' => $row->revoked_at === null ? 'active' : 'revoked',
        ];
    }

    private static function checkDeployment(string $deployment): void
    {
        if (strlen($deployment) > self::DEPLOYMENT_MAX_LENGTH || preg_match(self::DEPLOYMENT_PATTERN, $deployment) !== 1) {
            throw new NodeCredentialException(
                'invalid_deployment',
                2,
                'a deployment is <host>/<instance>, at most 128 characters'
            );
        }
    }

    private static function checkPurpose(string $purpose): void
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new NodeCredentialException('invalid_purpose', 2, 'purpose must be node or test_heartbeat');
        }
    }
}

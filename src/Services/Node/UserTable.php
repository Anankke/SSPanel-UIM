<?php

declare(strict_types=1);

namespace App\Services\Node;

use WeakMap;
use function array_diff_key;
use function array_keys;
use function array_map;
use function array_values;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * 某一刻的用户表。给的都是编好的 JSON，几百个节点共用一张表时只编一次
 *
 * @phpstan-type PushedUser array{id: int, uuid: string, speed_limit: int, device_limit: int}
 */
final class UserTable
{
    private ?string $json = null;

    /** @var WeakMap<self, array{add: ?string, remove: ?string}> */
    private WeakMap $changes;

    /**
     * @param array<int, PushedUser> $users 键是用户 ID
     */
    public function __construct(public readonly array $users)
    {
        $this->changes = new WeakMap();
    }

    public function json(): string
    {
        return $this->json ??= json_encode(array_values($this->users), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{add: ?string, remove: ?string} 从 $old 变过来要加上或改掉的、要去掉的，没有就是 null
     */
    public function changesFrom(self $old): array
    {
        return $this->changes[$old] ??= $this->compare($old);
    }

    /**
     * @return array{add: ?string, remove: ?string}
     */
    private function compare(self $old): array
    {
        $added = [];

        foreach ($this->users as $id => $user) {
            if (($old->users[$id] ?? null) !== $user) {
                $added[] = $user;
            }
        }

        $removed = array_map(static fn (int $id): array => ['id' => $id], array_keys(array_diff_key($old->users, $this->users)));

        return [
            'add' => $added === [] ? null : json_encode($added, JSON_THROW_ON_ERROR),
            'remove' => $removed === [] ? null : json_encode($removed, JSON_THROW_ON_ERROR),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

use function array_diff;
use function array_flip;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function ksort;
use function max;
use function uasort;

/**
 * The permission groups of the old site, where a node lists the groups that may use it, as classes and groups here, where
 * a user may use the nodes up to his class in his own group and in group 0.
 *
 * Groups whose nodes lie one within the other become classes 1, 2, 3. Groups that share no node become groups.
 */
final readonly class Access
{
    /**
     * @param array<int, array{class: int, group: int}> $of_groups old group id => what its users get
     * @param array<string, array{class: int, group: int}> $of_nodes key of the node => what it asks for
     */
    private function __construct(private array $of_groups, private array $of_nodes)
    {
    }

    /**
     * @param list<int> $group_ids all groups that users or plans are in
     * @param list<OldNode> $nodes
     *
     * @throws ImportRefused when classes and groups cannot say the same
     */
    public static function of(array $group_ids, array $nodes): self
    {
        $nodes_of = array_map(static fn (): array => [], array_flip($group_ids));

        foreach ($nodes as $node) {
            foreach ($node->group_ids as $group_id) {
                $nodes_of[$group_id][] = $node->key();
            }
        }

        ksort($nodes_of);
        $islands = self::islands($nodes_of);
        $of_groups = [];
        $of_nodes = [];
        $top = 1;

        foreach ($islands as $index => $members) {
            $group = count($islands) > 1 ? $index + 1 : 0;
            $class = 0;
            $below = null;
            uasort($members, static fn (array $a, array $b): int => count($a) <=> count($b));

            foreach ($members as $group_id => $keys) {
                if ($below !== null && array_diff($below, $keys) !== []) {
                    throw new ImportRefused(self::explain($members, $nodes));
                }

                if ($below === null || count($below) !== count($keys)) {
                    $class++;
                }

                foreach (array_diff($keys, $below ?? []) as $key) {
                    $of_nodes[$key] = ['class' => $class, 'group' => $group];
                }

                $of_groups[$group_id] = ['class' => $class, 'group' => $group];
                $below = $keys;
            }

            $top = max($top, $class);
        }

        foreach ($nodes as $node) {
            $of_nodes[$node->key()] ??= ['class' => $top + 1, 'group' => 0];
        }

        return new self($of_groups, $of_nodes);
    }

    /**
     * @return array{class: int, group: int}
     */
    public function ofGroup(int $group_id): array
    {
        return $this->of_groups[$group_id];
    }

    /**
     * @return array{class: int, group: int}
     */
    public function ofNode(OldNode $node): array
    {
        return $this->of_nodes[$node->key()];
    }

    /**
     * Puts groups together that share a node, directly or through others.
     *
     * @param array<int, list<string>> $nodes_of
     *
     * @return list<array<int, list<string>>>
     */
    private static function islands(array $nodes_of): array
    {
        $islands = [];

        foreach ($nodes_of as $group_id => $keys) {
            $island = [$group_id => $keys];

            foreach ($islands as $index => $other) {
                if (array_intersect(array_merge(...array_values($other)), $keys) !== []) {
                    $island += $other;
                    unset($islands[$index]);
                }
            }

            $islands[] = $island;
        }

        return array_values($islands);
    }

    /**
     * @param array<int, list<string>> $members
     * @param list<OldNode> $nodes
     */
    private static function explain(array $members, array $nodes): string
    {
        $lines = [];

        foreach ($nodes as $node) {
            if (array_intersect($node->group_ids, array_keys($members)) !== []) {
                $lines[] = $node->name . '（' . $node->key() . '）：权限组 ' . implode('、', $node->group_ids);
            }
        }

        return '权限组 ' . implode('、', array_keys($members)) . <<<'TEXT'
 能用的节点有重叠，又不是一组包含另一组，换不成等级。
请在旧站把下面这些节点的权限组改成一层包一层，再导：

TEXT . implode("\n", $lines);
    }
}

<?php

declare(strict_types=1);

use App\Services\Import\Access;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldNode;

/**
 * @param array<int, list<int>> $groups_of node id => groups
 */
function accessNodes(array $groups_of): array
{
    $nodes = [];

    foreach ($groups_of as $id => $groups) {
        $nodes[] = new OldNode('trojan', $id, null, 'Node ' . $id, 'example.com', 14, [], '1', $groups, true, 0);
    }

    return $nodes;
}

/**
 * Who may use what by class and group, as group id => node ids.
 */
function accessGiven(array $group_ids, array $groups_of): array
{
    $nodes = accessNodes($groups_of);
    $access = Access::of($group_ids, $nodes);
    $given = [];

    foreach ($group_ids as $group_id) {
        $user = $access->ofGroup($group_id);
        $given[$group_id] = [];

        foreach ($nodes as $node) {
            $asks = $access->ofNode($node);

            if ($user['class'] >= $asks['class'] && ($asks['group'] === 0 || $asks['group'] === $user['group'])) {
                $given[$group_id][] = $node->id;
            }
        }
    }

    return $given;
}

it('lets every group use the nodes it had', function (array $group_ids, array $groups_of, array $expected) {
    expect(accessGiven($group_ids, $groups_of))->toBe($expected);
})->with([
    'one within the other' => [[1, 2, 3], [10 => [1, 2, 3], 11 => [2, 3], 12 => [3], 13 => [3]], [1 => [10], 2 => [10, 11], 3 => [10, 11, 12, 13]]],
    'the same for two groups' => [[1, 2], [10 => [1, 2], 11 => [2, 1]], [1 => [10, 11], 2 => [10, 11]]],
    'nothing in common' => [[1, 2, 3], [10 => [1], 11 => [2, 3], 12 => [3]], [1 => [10], 2 => [11], 3 => [11, 12]]],
    'a group without a node' => [[1, 2], [10 => [1]], [1 => [10], 2 => []]],
    'a node for nobody' => [[1], [10 => [1], 11 => []], [1 => [10]]],
    'a node of a group that has nobody' => [[1], [10 => [1], 11 => [9]], [1 => [10]]],
]);

it('says which nodes are in the way when groups overlap', function (array $group_ids, array $groups_of, string $line) {
    expect(static fn () => Access::of($group_ids, accessNodes($groups_of)))->toThrow(ImportRefused::class, $line);
})->with([
    'in part' => [[1, 2], [10 => [1, 2], 11 => [1], 12 => [2]], 'Node 11（trojan:11）：权限组 1'],
    'through a third group' => [[1, 2, 3], [10 => [1, 3], 11 => [2, 3]], 'Node 10（trojan:10）：权限组 1、3'],
]);

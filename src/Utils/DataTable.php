<?php

declare(strict_types=1);

namespace App\Utils;

use Illuminate\Database\Eloquent\Builder;
use Slim\Http\ServerRequest;
use function array_filter;
use function array_keys;
use function filter_var;
use function in_array;
use function is_array;
use function is_string;
use function str_contains;
use function strtolower;
use const FILTER_VALIDATE_INT;

final class DataTable
{
    /**
     * @param array<int, string> $columns
     * @param array<int, string> $sortable
     */
    public static function applyOrder(
        Builder $query,
        ServerRequest $request,
        array $columns,
        array $sortable,
        string $default
    ): void {
        $order = $request->getParam('order')[0] ?? [];
        $order = is_array($order) ? $order : [];

        $dir = is_string($order['dir'] ?? null) && strtolower($order['dir']) === 'asc' ? 'asc' : 'desc';
        $index = filter_var($order['column'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $column = $index === false ? null : ($columns[$index] ?? null);

        if ($column === null || $column === $default || ! in_array($column, $sortable, true)) {
            $query->orderBy($default, $dir);
        } else {
            $query->orderBy($column, $dir)->orderBy($default, 'desc');
        }

        if ($default !== 'id') {
            $query->orderBy('id', 'desc');
        }
    }

    /**
     * @param array<int, string> $ids
     * @param array<int, string> $texts
     * @param array<string, array<int|string, string>> $labels
     */
    public static function applySearch(
        Builder $query,
        ServerRequest $request,
        array $ids,
        array $texts = [],
        array $labels = []
    ): void {
        $search = (string) ($request->getParam('search')['value'] ?? '');

        if ($search === '') {
            return;
        }

        $id = filter_var($search, FILTER_VALIDATE_INT);

        $query->where(static function (Builder $query) use ($search, $id, $ids, $texts, $labels): void {
            foreach ($ids as $column) {
                $id === false ? $query->orWhereIn($column, []) : $query->orWhere($column, $id);
            }

            foreach ($texts as $column) {
                $query->orWhereLike($column, "%{$search}%");
            }

            foreach ($labels as $column => $shown) {
                $query->orWhereIn($column, array_keys(array_filter(
                    $shown,
                    static fn (string $label): bool => str_contains($label, $search)
                )));
            }
        });
    }
}

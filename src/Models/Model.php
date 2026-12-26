<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as EloquentModel;

/**
 * @mixin Builder<static>
 */
abstract class Model extends EloquentModel
{
    public $timestamps = false;
    protected $guarded = [];

    /**
     * The row, locked until the transaction ends.
     */
    public static function findLocked(int|string|null $id): ?static
    {
        $query = static::query();
        $query->lockForUpdate();

        return $query->find($id);
    }

    /**
     * @param array<int|null> $ids
     *
     * @return Collection<int, static> by id, locked until the transaction ends
     */
    public static function findAllLocked(array $ids): Collection
    {
        $query = static::query();
        $query->whereIn('id', $ids)->orderBy('id')->lockForUpdate();

        return $query->get();
    }
}

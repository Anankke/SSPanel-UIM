<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ById;
use App\Services\Node\PushNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use function array_chunk;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function sort;

/**
 * @mixin Builder<static>
 */
abstract class Model extends EloquentModel
{
    // SQL Server takes 2100 values in a query
    protected const IDS_AT_ONCE = 500;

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
        $rows = new Collection();

        foreach (static::lockedById($ids) as $query) {
            $rows = $rows->concat($query->get());
        }

        return $rows;
    }

    /**
     * @param array<int|null> $ids
     *
     * @return list<Builder<static>>
     */
    public static function lockedById(array $ids): array
    {
        $ids = array_unique(array_filter($ids, static fn (int|string|null $id): bool => $id !== null));
        // orderBy() is for one query only. In another order two reports would deadlock.
        sort($ids);

        return array_map(static function (array $ids): Builder {
            $query = static::query();
            $query->from(new ById($query->getModel()->getTable(), true))->whereIn('id', $ids)->orderBy('id');

            if ($query->getConnection()->getDriverName() !== 'sqlsrv') {
                $query->lockForUpdate();
            }

            return $query;
        }, array_chunk($ids, self::IDS_AT_ONCE));
    }

    /**
     * Whether nodes that are connected to the push have to hear of it when this is saved. Whoever writes such a column
     * without the model calls PushNotice::due() himself.
     */
    protected static function isSeenByNodes(string $column): bool
    {
        return false;
    }

    protected function finishSave(array $options): void
    {
        // An insert leaves no changes
        self::tellNodes($this->getChanges() ?: ($this->wasRecentlyCreated ? $this->getAttributes() : []));
        parent::finishSave($options);
    }

    protected function performDeleteOnModel(): void
    {
        parent::performDeleteOnModel();
        self::tellNodes($this->getAttributes());
    }

    /**
     * @param array<string, mixed> $columns
     */
    private static function tellNodes(array $columns): void
    {
        if (array_filter(array_keys($columns), static::isSeenByNodes(...)) !== []) {
            PushNotice::due();
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Node\PushNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use function array_filter;
use function array_keys;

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

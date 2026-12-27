<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Model;
use App\Services\DB;
use Closure;
use function array_chunk;
use function count;
use function intdiv;
use function max;
use function reset;

final class Rows
{
    // SQL Server takes 2100 in a statement.
    private const VALUES_AT_ONCE = 2000;

    /**
     * @param class-string<Model> $model
     * @param array<array<string, mixed>> $rows all with the same columns
     */
    public static function add(string $model, array $rows): void
    {
        $first = reset($rows);

        if ($first === false) {
            return;
        }

        $insert = static function () use ($model, $rows, $first): void {
            foreach (array_chunk($rows, max(1, intdiv(self::VALUES_AT_ONCE, count($first)))) as $some) {
                $model::query()->insert($some);
            }
        };
        isset($first['id']) ? self::numbered($model, $insert) : $insert();
    }

    /**
     * For rows that keep the id of the old site, which SQL Server takes only when told, and for one table at a time.
     *
     * @template T
     *
     * @param class-string<Model> $model
     * @param Closure(): T $insert
     *
     * @return T
     */
    public static function numbered(string $model, Closure $insert): mixed
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlsrv') {
            return $insert();
        }

        $table = $connection->getQueryGrammar()->wrapTable((new $model())->getTable());
        $connection->getPdo()->exec("SET IDENTITY_INSERT {$table} ON");

        try {
            return $insert();
        } finally {
            $connection->getPdo()->exec("SET IDENTITY_INSERT {$table} OFF");
        }
    }
}

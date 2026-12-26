<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PDOStatement;
use function explode;
use function in_array;
use function is_object;
use function substr;

/**
 * What pdo_sqlsrv returns in another way than the other databases: a bigint as a string, a datetime with milliseconds.
 */
final class SqlServerStatement extends PDOStatement
{
    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        return self::convert([$row], $this->types())[0];
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return self::convert(parent::fetchAll($mode, ...$args), $this->types());
    }

    /**
     * @param array<mixed> $rows
     * @param array<string, string> $types
     *
     * @return array<mixed>
     */
    private static function convert(array $rows, array $types): array
    {
        foreach ($rows as $row) {
            foreach (is_object($row) ? $types : [] as $name => $type) {
                if ($row->{$name} !== null) {
                    $row->{$name} = $type === 'bigint' ? (int) $row->{$name} : substr($row->{$name}, 0, 19);
                }
            }
        }

        return $rows;
    }

    /**
     * @return array<string, string> bigint or datetime, by the name of the column
     */
    private function types(): array
    {
        $types = [];
        $count = $this->columnCount();

        for ($index = 0; $index < $count; $index++) {
            /** @var array{name: string, 'sqlsrv:decl_type'?: string}|false $column */
            $column = $this->getColumnMeta($index);
            // "bigint identity" for an id
            $type = $column === false ? '' : explode(' ', $column['sqlsrv:decl_type'] ?? '')[0];

            if ($column !== false && in_array($type, ['bigint', 'datetime'], true)) {
                $types[$column['name']] = $type;
            }
        }

        return $types;
    }
}

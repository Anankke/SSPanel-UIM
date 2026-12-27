<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use function is_float;
use function is_string;
use function sprintf;

/**
 * Another value of a column for each row by its id, so that one UPDATE writes many rows. CASE is the same on every database.
 */
final readonly class PerRow implements Expression
{
    /**
     * @param array<int, int|float|string> $values
     */
    private function __construct(private string $column, private array $values, private bool $adds)
    {
    }

    /**
     * How many rows to write with one UPDATE. On SQL Server only one: with more it may scan another index and lock in that
     * order, and reports that arrive at once deadlock.
     */
    public static function atOnce(): int
    {
        return DB::connection()->getDriverName() === 'sqlsrv' ? 1 : 100;
    }

    /**
     * @param array<int, int|float> $values whole numbers
     */
    public static function add(string $column, array $values): self
    {
        return new self($column, $values, true);
    }

    /**
     * @param array<int, string> $values
     */
    public static function set(string $column, array $values): self
    {
        return new self($column, $values, false);
    }

    public function getValue(Grammar $grammar): string
    {
        $column = $grammar->wrap($this->column);
        $case = 'case ' . $grammar->wrap('id');

        foreach ($this->values as $id => $value) {
            $case .= " when {$id} then " . match (true) {
                is_string($value) => $grammar->escape($value),
                is_float($value) => sprintf('%.0F', $value),
                default => $value,
            };
        }

        return $this->adds ? "{$column} + {$case} else 0 end" : "{$case} else {$column} end";
    }
}

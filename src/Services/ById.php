<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;

// Left to choose an index, MariaDB and SQL Server lock other rows or in another order, and transactions deadlock.
final readonly class ById implements Expression
{
    public function __construct(private string $table, private bool $locks = false)
    {
    }

    public function getValue(Grammar $grammar): string
    {
        $table = $grammar->wrapTable($this->table);

        return match (true) {
            $grammar instanceof MySqlGrammar => $table . ' force index (primary)',
            // 1 is the primary key, its name is random.
            $grammar instanceof SqlServerGrammar && $this->locks => $table . ' with (forceseek(1([id])), rowlock, updlock, holdlock)',
            default => $table,
        };
    }
}

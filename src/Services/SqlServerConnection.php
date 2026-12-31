<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\SqlServerConnection as Connection;

final class SqlServerConnection extends Connection
{
    // As often as a transaction of the panel runs.
    private const ATTEMPTS = 3;

    /**
     * Without a transaction a deadlock undoes the whole statement, so it can run again; within one all of that has to.
     *
     * @param string $query
     * @param array<mixed> $bindings
     */
    protected function handleQueryException(QueryException $e, $query, $bindings, Closure $callback): mixed
    {
        for ($attempt = 2; $attempt <= self::ATTEMPTS; $attempt++) {
            if ($this->getPdo()->inTransaction() || $e->getCode() !== '40001') {
                break;
            }

            try {
                return $this->runQueryCallback($query, $bindings, $callback);
            } catch (QueryException $e) {
                continue;
            }
        }

        return parent::handleQueryException($e, $query, $bindings, $callback);
    }
}

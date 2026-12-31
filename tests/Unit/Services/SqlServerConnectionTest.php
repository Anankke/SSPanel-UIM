<?php

declare(strict_types=1);

use App\Services\DB;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

beforeEach(function () {
    DB::init();
    $this->pdo = new class('sqlite::memory:') extends PDO {
        public int $deadlocks = 0;
        public int $tries = 0;
        public string $state = '40001';

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->tries++;

            if ($this->deadlocks > 0) {
                $this->deadlocks--;

                throw new class($this->state) extends PDOException {
                    public function __construct(string $state)
                    {
                        parent::__construct('deadlock detected');
                        $this->code = $state;
                    }
                };
            }

            return parent::prepare($query, $options);
        }
    };
    $this->connection = Connection::getResolver('sqlsrv')($this->pdo, '', '', ['driver' => 'sqlsrv']);
    $this->connection->statement('create table note (id integer)');
    $this->connection->statement('insert into note values (1), (2)');
    $this->pdo->tries = 0;
});

it('runs a statement again after a deadlock', function (string $sql, string $method, mixed $result, int $deadlocks) {
    $this->pdo->deadlocks = $deadlocks;
    $this->connection->enableQueryLog();
    $asked = 0;
    $this->connection->beforeExecuting(static function () use (&$asked): void {
        $asked++;
    });

    expect($this->connection->{$method}($sql))->toEqual($result)
        ->and($this->pdo->tries)->toBe($deadlocks + 1)
        ->and($asked)->toBe(1)
        ->and($this->connection->getQueryLog())->toHaveCount(1);
})->with([
    'read' => ['select max(id) from note', 'scalar', 2],
    'update' => ['update note set id = id + 1', 'update', 2],
])->with([1, 2]);

it('gives up after three deadlocks', function () {
    $this->pdo->deadlocks = 3;

    expect(fn () => $this->connection->select('select 1'))->toThrow(QueryException::class)
        ->and($this->pdo->tries)->toBe(3);
});

it('leaves a deadlock within a transaction to who runs that', function (bool $of_pdo) {
    $this->pdo->deadlocks = 1;
    ($of_pdo ? $this->pdo : $this->connection)->beginTransaction();

    expect(fn () => $this->connection->update('update note set id = 3'))->toThrow(QueryException::class)
        ->and($this->pdo->tries)->toBe(1);
})->with(['of Laravel' => false, 'of the PDO' => true]);

it('goes by the state, not by the text, which may repeat what a user wrote', function () {
    $this->pdo->deadlocks = 1;
    $this->pdo->state = '23000';

    expect(fn () => $this->connection->update('update note set id = 3'))->toThrow(QueryException::class)
        ->and($this->pdo->tries)->toBe(1);
});

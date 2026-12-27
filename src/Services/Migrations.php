<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;
use LogicException;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function in_array;
use function max;
use function preg_match;
use const ARRAY_FILTER_USE_KEY;
use const BASE_PATH;

/**
 * The migration files and which of them have run. A migration is known by its file name, YYYYMMDDNN_name.
 */
final class Migrations
{
    public const TABLE = 'migrations';

    private DatabaseMigrationRepository $repository;
    private Migrator $migrator;

    public function __construct()
    {
        $resolver = Model::getConnectionResolver() ?? throw new LogicException('DB::init() has not run');
        $this->repository = new DatabaseMigrationRepository($resolver, self::TABLE);
        $this->migrator = new Migrator($this->repository, $resolver, new Filesystem());
    }

    public static function number(string $name): int
    {
        return (int) $name;
    }

    /**
     * @return array<string, string> name => path, oldest first
     */
    public function files(): array
    {
        // Those of 26.3, YYYYMMDDNN-name, are still there when somebody unpacked this release over it.
        return array_filter(
            $this->migrator->getMigrationFiles(BASE_PATH . '/db/migrations'),
            static fn (string $name): bool => preg_match('/^\d+_/', $name) === 1,
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * The site's own migrations, which are not part of this repository
     *
     * @return array<string, string> name => path, oldest first
     */
    public function localFiles(): array
    {
        return $this->migrator->getMigrationFiles(BASE_PATH . '/local/migrations');
    }

    /**
     * @return array<string> names
     */
    public function ran(): array
    {
        return $this->repository->repositoryExists() ? $this->repository->getRan() : [];
    }

    /**
     * @param array<string, string> $files
     *
     * @return array<string, string>
     */
    public function pending(array $files): array
    {
        return array_diff_key($files, array_flip($this->ran()));
    }

    /**
     * The number of the newest migration that has run, 0 when none has. The site's own ones do not count.
     */
    public function version(): int
    {
        $ran = array_intersect_key($this->files(), array_flip($this->ran()));

        return max([0, ...array_map(self::number(...), array_keys($ran))]);
    }

    public function run(string $path): void
    {
        $this->prepare();
        $this->migrator->run($path);
    }

    /**
     * Note a migration as run without running it
     */
    public function record(string $name): void
    {
        $this->prepare();

        if (! in_array($name, $this->ran(), true)) {
            $this->repository->log($name, $this->repository->getNextBatchNumber());
        }
    }

    private function prepare(): void
    {
        if (! $this->repository->repositoryExists()) {
            $this->repository->createRepository();
        }
    }
}

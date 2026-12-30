<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Collection;
use PDO;
use function array_column;
use function array_filter;
use function array_intersect;
use function in_array;
use function str_contains;
use function strtolower;
use const PHP_EOL;

/**
 * A MariaDB database that was built by the migrations of 26.2 or 26.3, which kept their version in config.db_version.
 * adopt() gives it the tables of the baseline migration. It looks before every change, so it can be run again.
 */
final class LegacyDatabase
{
    public const OLDEST_VERSION = 2025073100;

    // Other columns and indexes that the baseline does not have are the site's own and stay.
    private const DROPPED_COLUMNS = ['user' => ['expire_notified']];
    private const DROPPED_INDEXES = [
        'gift_card' => ['id'],
        'invoice' => ['id'],
        'order' => ['id'],
        'product' => ['id'],
        'subscribe_log' => ['request_user_agent'],
        'syslog' => ['message'],
    ];

    private Connection $connection;
    private Builder $schema;

    public function __construct()
    {
        // The site may run without strict mode, where a value that does not fit is cut instead of refused.
        $manager = new DB();
        $manager->addConnection(['modes' => ['STRICT_TRANS_TABLES', 'NO_ENGINE_SUBSTITUTION']] + DB::getConfig());
        $this->connection = $manager->getConnection();
        TableLocks::limit($this->connection);
        $this->schema = $this->connection->getSchemaBuilder();
    }

    public static function version(): ?int
    {
        if (! DB::schema()->hasTable('config')) {
            return null;
        }

        $version = (new Config())->where('item', 'db_version')->value('value');

        return $version === null ? null : (int) $version;
    }

    public static function forgetVersion(): void
    {
        (new Config())->where('item', 'db_version')->delete();
    }

    public static function isMariaDb(): bool
    {
        return str_contains((string) DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB');
    }

    /**
     * @param array<string, Closure(Blueprint): void> $tables
     */
    public function adopt(array $tables): void
    {
        foreach ($tables as $name => $define) {
            echo '  ' . $name . PHP_EOL;

            if (! $this->schema->hasTable($name)) {
                $this->schema->create($name, $define);

                continue;
            }

            $wanted = new Blueprint($this->connection, $name, $define);
            $this->dropIndexes($name);
            $this->alterColumns($name, $wanted);
            $this->alterIndexes($name, $wanted);
        }

        // What is looked up in lower case since: only some databases match it whatever the case.
        $this->lowerCase('user', 'email');
        $this->lowerCase('user_invite_code', 'code');
        $this->lowerCase('user_coupon', 'code');
        $this->lowerCase('order', 'coupon');
        $this->lowerCase('gift_card', 'card');
    }

    private function dropIndexes(string $table): void
    {
        $present = array_column($this->schema->getIndexes($table), 'name');

        foreach (array_intersect(self::DROPPED_INDEXES[$table] ?? [], $present) as $index) {
            $this->schema->table($table, static fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
        }
    }

    private function alterColumns(string $table, Blueprint $wanted): void
    {
        $present = $this->schema->getColumnListing($table);

        foreach ($wanted->getColumns() as $column) {
            $this->schema->table($table, static function (Blueprint $blueprint) use ($column, $present): void {
                $definition = $blueprint->addColumn($column->get('type'), $column->get('name'), $column->getAttributes());

                if (in_array($column->get('name'), $present, true)) {
                    $definition->change();
                }
            });
        }

        foreach (array_intersect(self::DROPPED_COLUMNS[$table] ?? [], $present) as $column) {
            $this->schema->table($table, static fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
        }
    }

    private function alterIndexes(string $table, Blueprint $wanted): void
    {
        foreach ($wanted->getCommands() as $command) {
            $type = $command->get('name');
            $columns = $command->get('columns');
            $name = $command->get('index');

            if (! in_array($type, ['index', 'unique'], true)) {
                continue;
            }

            $same = array_filter(
                $this->schema->getIndexes($table),
                static fn (array $index): bool => ! $index['primary']
                    && $index['columns'] === $columns
                    && $index['unique'] === ($type === 'unique')
            );
            $names = array_column($same, 'name');

            if (in_array($name, $names, true)) {
                continue;
            }

            $this->schema->table($table, static fn (Blueprint $blueprint) => $names === []
                ? $blueprint->{$type}($columns, $name)
                : $blueprint->renameIndex($names[0], $name));
        }
    }

    private function lowerCase(string $table, string $column): void
    {
        $this->connection->table($table)->select(['id', $column])->chunkById(
            1000,
            function (Collection $rows) use ($table, $column): void {
                foreach ($rows as $row) {
                    $value = strtolower($row->{$column});

                    if ($value !== $row->{$column}) {
                        $this->connection->table($table)->where('id', $row->id)->update([$column => $value]);
                    }
                }
            }
        );
    }
}

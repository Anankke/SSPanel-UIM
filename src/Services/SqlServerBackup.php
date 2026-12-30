<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connectors\SqlServerConnector;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use SplFileObject;
use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function implode;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strtolower;
use function preg_match;
use function random_int;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_replace;
use function usleep;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_EOL;
use const PREG_OFFSET_CAPTURE;

/**
 * SQL Server has no client that writes a database to a file, so this does it over a connection of its own.
 *
 * Every line of the file is JSON: a string is a statement to run, an object has the INSERT for the rows after it, an array
 * is a row, and the last line is the number of lines before it.
 */
final class SqlServerBackup
{
    private const BATCH_BYTES = 1048576;
    private const DEADLOCK = 1205;
    private const MISSING_OBJECT = 2020;
    private const LOCK_ATTEMPTS = 100;
    // sys.indexes.type
    private const CLUSTERED = 1;
    private const NONCLUSTERED = 2;

    // What would come back as something else or not at all, and what would keep a restore from dropping the tables
    private const UNKNOWN = <<<'SQL'
        SELECT t.name
        FROM sys.tables t
        WHERE t.schema_id = SCHEMA_ID() AND t.is_ms_shipped = 0 AND (
            t.temporal_type > 0 OR t.is_memory_optimized = 1
            OR EXISTS (SELECT 1 FROM sys.security_predicates p WHERE p.target_object_id = t.object_id)
            OR EXISTS (SELECT 1 FROM sys.columns c WHERE c.object_id = t.object_id AND c.is_masked = 1)
                AND HAS_PERMS_BY_NAME(QUOTENAME(DB_NAME()), 'DATABASE', 'UNMASK') = 0
        )
        UNION
        SELECT CONCAT(t.name, '.', i.name)
        FROM sys.indexes i
        JOIN sys.tables t ON t.object_id = i.object_id
        WHERE t.schema_id = SCHEMA_ID() AND t.is_ms_shipped = 0 AND (i.type > 2 OR i.is_disabled = 1)
        UNION
        SELECT g.name
        FROM sys.triggers g
        JOIN sys.tables t ON t.object_id = g.parent_id
        WHERE t.schema_id = SCHEMA_ID() AND OBJECTPROPERTY(g.object_id, 'IsEncrypted') = 1
        UNION
        SELECT k.name
        FROM sys.foreign_keys k
        JOIN sys.tables t ON t.object_id = k.referenced_object_id
        WHERE t.schema_id = SCHEMA_ID() AND k.schema_id <> SCHEMA_ID()
        UNION
        SELECT o.name
        FROM sys.sql_expression_dependencies d
        JOIN sys.objects o ON o.object_id = d.referencing_id
        JOIN sys.tables t ON t.object_id = d.referenced_id
        WHERE d.is_schema_bound_reference = 1 AND t.schema_id = SCHEMA_ID() AND o.type IN ('V', 'FN', 'IF', 'TF', 'P')
        SQL;

    // They do not keep a table from being dropped, so a restore leaves them where they are.
    private const LEFT_OUT = <<<'SQL'
        SELECT name FROM sys.objects
        WHERE schema_id = SCHEMA_ID() AND is_ms_shipped = 0
            AND type IN ('V', 'P', 'PC', 'FN', 'IF', 'TF', 'FS', 'FT', 'AF', 'SO', 'SN')
        ORDER BY name
        SQL;

    private const COLUMNS = <<<'SQL'
        SELECT QUOTENAME(c.name) AS name, b.name AS base, f.name AS type, m.definition AS formula, i.column_id AS [identity],
            CASE WHEN m.definition IS NULL
                THEN CONCAT(
                    f.name,
                    ' COLLATE ' + c.collation_name,
                    ' IDENTITY(' + CONVERT(varchar(41), i.seed_value) + ',' + CONVERT(varchar(41), i.increment_value) + ')',
                    IIF(c.is_nullable = 1, ' NULL', ' NOT NULL'),
                    ' CONSTRAINT ' + QUOTENAME(d.name) + ' DEFAULT ' + d.definition
                )
                ELSE CONCAT('AS ', m.definition, IIF(m.is_persisted = 1, IIF(c.is_nullable = 1, ' PERSISTED', ' PERSISTED NOT NULL'), ''))
            END AS definition
        FROM sys.columns c
        CROSS APPLY (SELECT COALESCE(TYPE_NAME(c.system_type_id), TYPE_NAME(c.user_type_id)) AS name) b
        CROSS APPLY (
            SELECT CONCAT(b.name, CASE
                WHEN b.name IN ('binary', 'char', 'varbinary', 'varchar', 'nchar', 'nvarchar')
                    THEN CONCAT('(', IIF(c.max_length = -1, 'max', CONVERT(varchar(4), c.max_length / IIF(b.name LIKE 'n%', 2, 1))), ')')
                WHEN b.name IN ('decimal', 'numeric') THEN CONCAT('(', c.precision, ',', c.scale, ')')
                WHEN b.name IN ('datetime2', 'datetimeoffset', 'time') THEN CONCAT('(', c.scale, ')')
            END) AS name
        ) f
        LEFT JOIN sys.computed_columns m ON m.object_id = c.object_id AND m.column_id = c.column_id
        LEFT JOIN sys.identity_columns i ON i.object_id = c.object_id AND i.column_id = c.column_id
        LEFT JOIN sys.default_constraints d ON d.object_id = c.default_object_id
        WHERE c.object_id = OBJECT_ID(?)
        ORDER BY c.column_id
        SQL;

    private const INDEXES = <<<'SQL'
        SELECT CONCAT(
            IIF(i.is_primary_key = 1 OR i.is_unique_constraint = 1,
                CONCAT('ALTER TABLE ', QUOTENAME(t.name), ' ADD CONSTRAINT ', QUOTENAME(i.name), IIF(i.is_primary_key = 1, ' PRIMARY KEY ', ' UNIQUE '), k.kind),
                CONCAT('CREATE ', IIF(i.is_unique = 1, 'UNIQUE ', ''), k.kind, ' INDEX ', QUOTENAME(i.name), ' ON ', QUOTENAME(t.name))),
            ' (', c.keys, ')',
            ' INCLUDE (' + c.included + ')',
            ' WHERE ' + i.filter_definition,
            IIF(i.ignore_dup_key = 1, ' WITH (IGNORE_DUP_KEY = ON)', '')
        )
        FROM sys.indexes i
        JOIN sys.tables t ON t.object_id = i.object_id
        CROSS APPLY (SELECT IIF(i.type = 1, 'CLUSTERED', 'NONCLUSTERED') AS kind) k
        CROSS APPLY (
            SELECT
                STRING_AGG(IIF(x.key_ordinal > 0, CONCAT(CONVERT(nvarchar(max), QUOTENAME(n.name)), IIF(x.is_descending_key = 1, ' DESC', '')), NULL), ', ')
                    WITHIN GROUP (ORDER BY x.key_ordinal, x.index_column_id) AS keys,
                STRING_AGG(IIF(x.is_included_column = 1, CONVERT(nvarchar(max), QUOTENAME(n.name)), NULL), ', ')
                    WITHIN GROUP (ORDER BY x.key_ordinal, x.index_column_id) AS included
            FROM sys.index_columns x
            JOIN sys.columns n ON n.object_id = x.object_id AND n.column_id = x.column_id
            WHERE x.object_id = i.object_id AND x.index_id = i.index_id
        ) c
        WHERE t.schema_id = SCHEMA_ID() AND t.is_ms_shipped = 0 AND i.is_hypothetical = 0 AND i.type = ?
        ORDER BY t.name, i.index_id
        SQL;

    // Every constraint gets its name back, also one that SQL Server made up.
    private const CONSTRAINTS = [
        <<<'SQL'
        SELECT CONCAT('ALTER TABLE ', t.name, ' WITH ', IIF(k.is_not_trusted = 1, 'NOCHECK', 'CHECK'), ' ADD CONSTRAINT ', QUOTENAME(k.name),
            ' CHECK ', k.definition, IIF(k.is_disabled = 1, CONCAT('; ALTER TABLE ', t.name, ' NOCHECK CONSTRAINT ', QUOTENAME(k.name)), ''))
        FROM sys.check_constraints k
        CROSS APPLY (SELECT QUOTENAME(OBJECT_NAME(k.parent_object_id)) AS name) t
        WHERE k.schema_id = SCHEMA_ID()
        ORDER BY k.name
        SQL,
        <<<'SQL'
        SELECT CONCAT('ALTER TABLE ', t.name, ' WITH ', IIF(k.is_not_trusted = 1, 'NOCHECK', 'CHECK'), ' ADD CONSTRAINT ', QUOTENAME(k.name),
            ' FOREIGN KEY (', c.here, ') REFERENCES ', QUOTENAME(NULLIF(OBJECT_SCHEMA_NAME(k.referenced_object_id), SCHEMA_NAME())) + '.',
            QUOTENAME(OBJECT_NAME(k.referenced_object_id)), ' (', c.there, ')',
            ' ON DELETE ', CHOOSE(k.delete_referential_action + 1, 'NO ACTION', 'CASCADE', 'SET NULL', 'SET DEFAULT'),
            ' ON UPDATE ', CHOOSE(k.update_referential_action + 1, 'NO ACTION', 'CASCADE', 'SET NULL', 'SET DEFAULT'),
            IIF(k.is_disabled = 1, CONCAT('; ALTER TABLE ', t.name, ' NOCHECK CONSTRAINT ', QUOTENAME(k.name)), ''))
        FROM sys.foreign_keys k
        CROSS APPLY (SELECT QUOTENAME(OBJECT_NAME(k.parent_object_id)) AS name) t
        CROSS APPLY (
            SELECT
                STRING_AGG(QUOTENAME(COL_NAME(x.parent_object_id, x.parent_column_id)), ', ') WITHIN GROUP (ORDER BY x.constraint_column_id) AS here,
                STRING_AGG(QUOTENAME(COL_NAME(x.referenced_object_id, x.referenced_column_id)), ', ') WITHIN GROUP (ORDER BY x.constraint_column_id) AS there
            FROM sys.foreign_key_columns x
            WHERE x.constraint_object_id = k.object_id
        ) c
        WHERE k.schema_id = SCHEMA_ID()
        ORDER BY k.name
        SQL,
    ];

    private const TRIGGERS = <<<'SQL'
        SELECT g.name, t.name AS [table], m.definition, m.uses_quoted_identifier, m.uses_ansi_nulls, g.is_disabled
        FROM sys.triggers g
        JOIN sys.tables t ON t.object_id = g.parent_id
        JOIN sys.sql_modules m ON m.object_id = g.object_id
        WHERE t.schema_id = SCHEMA_ID() AND t.is_ms_shipped = 0
        ORDER BY g.create_date, g.object_id
        SQL;

    private const DROP = <<<'SQL'
        SELECT CONCAT('ALTER TABLE ', QUOTENAME(OBJECT_NAME(parent_object_id)), ' DROP CONSTRAINT ', QUOTENAME(name))
        FROM sys.foreign_keys WHERE schema_id = SCHEMA_ID()
        UNION ALL
        SELECT CONCAT('DROP TABLE ', QUOTENAME(name)) FROM sys.tables WHERE schema_id = SCHEMA_ID() AND is_ms_shipped = 0
        ORDER BY 1
        SQL;

    private PDO $pdo;

    public function __construct()
    {
        $config = ['options' => []] + DB::getConfig();
        $this->pdo = (new SqlServerConnector())->connect(['host' => $config['write']['host'] ?? $config['host']] + $config);
    }

    /**
     * @throws RuntimeException
     */
    public function dump(string $path): void
    {
        $this->check();
        $tables = $this->hold();
        $structure = $this->structure();
        $file = new SplFileObject($path, 'w');
        $count = 0;

        foreach ($this->lines($structure) as $line) {
            $this->write($file, $line);
            $count++;
        }

        // Neither a snapshot nor the locks keep others from a new table, and a snapshot not from an index or a constraint either.
        if (array_keys($structure['tables']) !== $tables || $this->structure() !== $structure) {
            throw new RuntimeException('备份时有人改了表、索引、约束或触发器，这份不能用，请等改完再备份一次');
        }

        $this->write($file, $count);
        $left_out = $this->list(self::LEFT_OUT);
        $this->pdo->rollBack();

        if ($left_out !== []) {
            echo '备份里没有带上这些视图、存储过程、函数、序列和同义词：' . implode('、', $left_out)
                . '。恢复到同一个库时它们还在，搬到别的库要自己重新建' . PHP_EOL;
        }
    }

    /**
     * In one transaction, so that a file that cannot be loaded leaves everything as it was.
     *
     * @throws RuntimeException
     */
    public function load(string $path): void
    {
        $this->pdo->exec('SET XACT_ABORT ON; SET LOCK_TIMEOUT ' . TableLocks::$seconds * 1000);
        $this->pdo->beginTransaction();

        try {
            foreach ($this->list(self::DROP) as $statement) {
                $this->pdo->exec($statement);
            }

            $this->replay(new SplFileObject($path));
            $this->pdo->commit();
        } catch (RuntimeException $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }

    private function write(SplFileObject $file, mixed $line): void
    {
        $line = json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        if ($file->fwrite($line) !== strlen($line)) {
            throw new RuntimeException('写不了 ' . $file->getPathname() . '，磁盘可能满了');
        }
    }

    private function check(): void
    {
        if ((int) $this->list('SELECT compatibility_level FROM sys.databases WHERE database_id = DB_ID()')[0] < 130) {
            throw new RuntimeException('数据库的兼容级别太低，请先运行 ALTER DATABASE CURRENT SET COMPATIBILITY_LEVEL = 150');
        }

        // Without the first permission SQL Server leaves out the defaults and constraints instead of saying so.
        $permissions = $this->list(<<<'SQL'
            SELECT HAS_PERMS_BY_NAME(QUOTENAME(SCHEMA_NAME()), 'SCHEMA', 'ALTER') * HAS_PERMS_BY_NAME(QUOTENAME(DB_NAME()), 'DATABASE', 'CREATE TABLE')
            SQL);

        if ($permissions !== ['1']) {
            throw new RuntimeException('数据库用户的权限不够，请把它加进 db_owner：ALTER ROLE db_owner ADD MEMBER 用户名');
        }

        $this->refuseUnknown();
        $this->refuseBrokenTriggers();
    }

    /**
     * SQL Server makes a trigger for a table that does not exist, but not for a column that does not.
     */
    private function refuseBrokenTriggers(): void
    {
        foreach ($this->query(self::TRIGGERS)->fetchAll(PDO::FETCH_ASSOC) as $trigger) {
            try {
                $this->list(
                    "SELECT 1 FROM sys.dm_sql_referenced_entities(CONCAT(QUOTENAME(SCHEMA_NAME()), '.', QUOTENAME(?)), 'OBJECT')",
                    $trigger['name']
                );
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== self::MISSING_OBJECT) {
                    throw new RuntimeException("还不能备份触发器 {$trigger['name']}：它现在就有错，恢复时建不回来，请改好或者删掉。{$e->getMessage()}", 0, $e);
                }
            }
        }
    }

    private function refuseUnknown(): void
    {
        $unknown = $this->list(self::UNKNOWN);

        if ($unknown !== []) {
            throw new RuntimeException('还不能备份 ' . implode('、', $unknown) . '，请用 SQL Server 自己的备份。xcat Backup 认不出时态表、内存优化表、开了行级安全的表、数据库用户看不到原值的掩码列、停用的索引、列存储、XML 和空间索引、加密的触发器，也绕不开用 SCHEMABINDING 绑定这些表的视图和函数，以及别的架构里引用这些表的外键');
        }
    }

    /**
     * From here on the rows of these tables are read as they are at one moment.
     *
     * @return array<string>
     */
    private function hold(): array
    {
        // When the site and the backup wait for each other, the site goes on.
        $this->pdo->exec('SET DEADLOCK_PRIORITY LOW');

        if ((int) $this->list('SELECT snapshot_isolation_state FROM sys.databases WHERE database_id = DB_ID()')[0] === 1) {
            $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL SNAPSHOT');
            $this->pdo->beginTransaction();

            return $this->tables();
        }

        echo '数据库没有打开快照隔离，备份完成之前网站的写入都要等。要让网站在备份时照常写，请在数据库里运行一次：'
            . $this->list("SELECT CONCAT('ALTER DATABASE ', QUOTENAME(DB_NAME()), ' SET ALLOW_SNAPSHOT_ISOLATION ON')")[0] . PHP_EOL;

        // All at the start: locks taken one by one while the rows are read would run into those of the site again and again.
        for ($attempt = 1; ; $attempt++) {
            $tables = $this->tables();
            $this->pdo->beginTransaction();

            try {
                $this->pdo->exec('DECLARE @row int;' . implode('', array_map(
                    static fn (string $table): string => "SELECT TOP 1 @row = 1 FROM {$table} WITH (TABLOCK, HOLDLOCK);",
                    $tables
                )));

                // Unless there is a new one, which has no lock, since the wait for the others
                if ($this->tables() === $tables) {
                    return $tables;
                }
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== self::DEADLOCK || $attempt === self::LOCK_ATTEMPTS) {
                    throw $e;
                }
            }

            $this->pdo->rollBack();
            usleep(random_int(0, 200000));
        }
    }

    /**
     * Everything but the rows
     *
     * @return array{create: array<string>, tables: array<string, array{select: string, insert: string, has_identity: bool}>, finish: array<string>}
     */
    private function structure(): array
    {
        $this->refuseUnknown();
        $create = $tables = $finish = [];

        foreach ($this->tables() as $table) {
            $columns = $this->columns($table);
            $create[] = "CREATE TABLE {$table} (" . implode(', ', array_map(
                static fn (array $column): string => $column['name'] . ' ' . $column['definition'],
                $columns
            )) . ')';
            $tables[$table] = $this->transfer($table, $columns);
        }

        foreach (self::CONSTRAINTS as $query) {
            $finish = [...$finish, ...$this->list($query)];
        }

        return [
            'create' => [...$create, ...$this->list(self::INDEXES, self::CLUSTERED)],
            'tables' => $tables,
            'finish' => [...$this->list(self::INDEXES, self::NONCLUSTERED), ...$finish, ...$this->triggers()],
        ];
    }

    /**
     * @param array{create: array<string>, tables: array<string, array{select: string, insert: string, has_identity: bool}>, finish: array<string>} $structure
     *
     * @return iterable<mixed>
     */
    private function lines(array $structure): iterable
    {
        yield from $structure['create'];

        foreach ($structure['tables'] as $table => $transfer) {
            if ($transfer['has_identity']) {
                yield "SET IDENTITY_INSERT {$table} ON";
            }

            yield ['insert' => $transfer['insert']];

            $is_empty = true;
            $rows = $this->query($transfer['select']);
            $rows->setFetchMode(PDO::FETCH_NUM);

            foreach ($rows as $row) {
                $is_empty = false;
                yield $row;
            }

            if ($transfer['has_identity']) {
                yield "SET IDENTITY_INSERT {$table} OFF";
                yield $this->nextId($table, $is_empty);
            }
        }

        yield from $structure['finish'];
    }

    /**
     * @param array<array{name: string, base: string, type: string, formula: string|null, identity: string|null, definition: string}> $columns
     *
     * @return array{select: string, insert: string, has_identity: bool}
     */
    private function transfer(string $table, array $columns): array
    {
        $has_identity = array_filter(array_column($columns, 'identity')) !== [];
        // SQL Server fills in the others itself.
        $columns = array_filter($columns, static fn (array $column): bool => $column['formula'] === null && $column['base'] !== 'timestamp');
        $read = $names = $types = $write = [];

        foreach ($columns as $column) {
            $value = 'c' . count($names);
            $names[] = $column['name'];
            [$read[], $type, $write[]] = $this->conversion($table, $column, $value);
            $types[] = "{$value} {$type} '$[" . count($types) . "]'";
        }

        return [
            'select' => 'SELECT ' . implode(', ', $read) . " FROM {$table}",
            'insert' => "INSERT INTO {$table} WITH (TABLOCK) (" . implode(', ', $names) . ') SELECT ' . implode(', ', $write)
                . ' FROM OPENJSON(?) WITH (' . implode(', ', $types) . ')',
            'has_identity' => $has_identity,
        ];
    }

    /**
     * @return array<string>
     */
    private function triggers(): array
    {
        $statements = [];

        /** @var array{name: string, table: string, definition: string, uses_quoted_identifier: string, uses_ansi_nulls: string, is_disabled: string} $trigger */
        foreach ($this->query(self::TRIGGERS)->fetchAll(PDO::FETCH_ASSOC) as $trigger) {
            $name = self::quote($trigger['name']);
            $table = self::quote($trigger['table']);
            $statements[] = 'SET QUOTED_IDENTIFIER ' . ($trigger['uses_quoted_identifier'] === '1' ? 'ON' : 'OFF')
                . '; SET ANSI_NULLS ' . ($trigger['uses_ansi_nulls'] === '1' ? 'ON' : 'OFF');
            $statements[] = $this->withPresentNames($trigger['definition'], $trigger['name'], $trigger['table']);

            if ($trigger['is_disabled'] === '1') {
                $statements[] = "DISABLE TRIGGER {$name} ON {$table}";
            }
        }

        return $statements;
    }

    /**
     * SQL Server keeps the text of a trigger as it was when the trigger or its table gets another name.
     */
    private function withPresentNames(string $definition, string $name, string $table): string
    {
        $part = '(?:\[(?:[^]]|]])+]|"(?:[^"]|"")+"|[\w@#$]+)';
        $found = preg_match(
            "/\\bCREATE\\s+(?:OR\\s+ALTER\\s+)?TRIGGER\\s+(?<name>(?:{$part}\\s*\\.\\s*)?(?<own>{$part}))\\s+ON\\s+(?<on>(?:{$part}\\s*\\.\\s*)*(?<table>{$part}))/iu",
            $definition,
            $match,
            PREG_OFFSET_CAPTURE
        );

        if ($found !== 1) {
            throw new RuntimeException("还不能备份触发器 {$name}：看不出它开头写的名字，请把 CREATE TRIGGER 到 ON 表名之间的注释去掉，重新建一次");
        }

        foreach (['on' => [$match['table'][0], $table], 'name' => [$match['own'][0], $name]] as $group => [$written, $present]) {
            if (mb_strtolower(self::unquote($written)) !== mb_strtolower($present)) {
                $definition = substr_replace($definition, self::quote($present), $match[$group][1], strlen($match[$group][0]));
            }
        }

        return $definition;
    }

    private static function quote(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    private static function unquote(string $name): string
    {
        return match ($name[0]) {
            '[' => str_replace(']]', ']', substr($name, 1, -1)),
            '"' => str_replace('""', '"', substr($name, 1, -1)),
            default => $name,
        };
    }

    /**
     * @param array{name: string, base: string, type: string} $column
     *
     * @return array{string, string, string} how to read it, its type in OPENJSON, how to write it
     */
    private function conversion(string $table, array $column, string $value): array
    {
        $name = $column['name'];

        return match ($column['base']) {
            'bigint', 'int', 'smallint', 'tinyint', 'bit', 'decimal', 'numeric', 'uniqueidentifier' => [$name, $column['type'], $value],
            // Converted by the server: the driver does not know every character of a code page, and OPENJSON takes that of the database.
            'char', 'varchar', 'text' => ["CONVERT(nvarchar(max), {$name})", 'nvarchar(max)', $value],
            'nchar', 'nvarchar', 'ntext' => [$name, 'nvarchar(max)', $value],
            'date', 'datetime', 'datetime2', 'datetimeoffset', 'smalldatetime', 'time' => ["CONVERT(varchar(40), {$name}, 126)", $column['type'], $value],
            'float', 'real' => ["CONVERT(varchar(30), {$name}, 3)", $column['type'], $value],
            'money', 'smallmoney' => ["CONVERT(varchar(30), {$name}, 2)", $column['type'], $value],
            'binary', 'varbinary', 'image' => [
                "CONVERT(varchar(max), CONVERT(varbinary(max), {$name}), 2)", 'nvarchar(max)', "CONVERT(varbinary(max), {$value}, 2)",
            ],
            'xml' => ["CONVERT(nvarchar(max), {$name}, 1)", 'nvarchar(max)', "CONVERT(xml, {$value}, 1)"],
            default => throw new RuntimeException("还不能备份 {$table} 的 {$name}：类型是 {$column['base']}，请用 SQL Server 自己的备份"),
        };
    }

    /**
     * Read after the rows, whose ids it may not fall behind. A table that never had a row takes the number itself as its next id,
     * another one the number after it.
     */
    private function nextId(string $table, bool $empty): string
    {
        $last = $this->list(<<<'SQL'
            SELECT CONVERT(decimal(38), COALESCE(last_value, IDENT_CURRENT(CONCAT(QUOTENAME(SCHEMA_NAME()), '.', QUOTENAME(OBJECT_NAME(object_id))))))
                + IIF(? = 1 AND last_value IS NOT NULL, CONVERT(decimal(38), increment_value), 0)
            FROM sys.identity_columns WHERE object_id = OBJECT_ID(?)
            SQL, (int) $empty, $table)[0];

        return "DBCC CHECKIDENT (N'" . str_replace("'", "''", $table) . "', RESEED, {$last}) WITH NO_INFOMSGS";
    }

    private function replay(SplFileObject $file): void
    {
        $insert = null;
        $batch = '';
        $count = 0;

        while (! $file->eof()) {
            $line = rtrim($file->fgets(), "\n");
            $isRow = str_starts_with($line, '[');

            if ($isRow) {
                $batch .= ($batch === '' ? '[' : ',') . $line;
            }

            if ($batch !== '' && (! $isRow || strlen($batch) > self::BATCH_BYTES)) {
                $insert?->execute([$batch . ']']);
                $batch = '';
            }

            $line = $isRow ? null : json_decode($line, true);

            if (is_int($line) && $line === $count) {
                return;
            }

            $count++;

            if ($isRow) {
                continue;
            }

            if (is_string($line)) {
                $this->pdo->exec($line);
            } else {
                $insert = $this->prepare($line['insert'] ?? throw new RuntimeException('备份不完整'));
            }
        }

        throw new RuntimeException('备份不完整');
    }

    /**
     * @return array<string>
     */
    private function tables(): array
    {
        return $this->list('SELECT QUOTENAME(name) FROM sys.tables WHERE schema_id = SCHEMA_ID() AND is_ms_shipped = 0 ORDER BY name');
    }

    /**
     * @return array<array{name: string, base: string, type: string, formula: string|null, identity: string|null, definition: string}>
     */
    private function columns(string $table): array
    {
        return $this->query(self::COLUMNS, $table)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string> the first column
     */
    private function list(string $query, int|string ...$values): array
    {
        return $this->query($query, ...$values)->fetchAll(PDO::FETCH_COLUMN);
    }

    private function query(string $query, int|string ...$values): PDOStatement
    {
        $statement = $this->prepare($query);
        $statement->execute($values);

        return $statement;
    }

    private function prepare(string $query): PDOStatement
    {
        return $this->pdo->prepare($query) ?: throw new LogicException('PDO is not set to throw its errors');
    }
}

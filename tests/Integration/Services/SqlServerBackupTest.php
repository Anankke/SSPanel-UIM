<?php

declare(strict_types=1);

use App\Services\Backup;
use App\Services\DB;
use Tests\Fixtures\LabDatabase;

const SQL_SERVER_LAB = 'sspanel_test_sql_server';

/**
 * Not the connection of the panel, which gives a datetime without its milliseconds.
 */
function sqlServer(): PDO
{
    return new PDO(
        "sqlsrv:Server={$_ENV['db_host']},{$_ENV['db_port']};Database=" . SQL_SERVER_LAB . ';TrustServerCertificate=yes',
        $_ENV['db_username'],
        $_ENV['db_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

/**
 * All tables with their columns, indexes and constraints, the views and triggers, and the bytes of every value.
 */
function sqlServerImage(PDO $server): array
{
    $image = array_map(static fn (string $query): array => $server->query($query)->fetchAll(PDO::FETCH_NUM), [
        'columns' => 'SELECT OBJECT_NAME(c.object_id), c.name, TYPE_NAME(c.system_type_id), c.max_length, c.precision, c.scale, c.collation_name,
                c.is_nullable, d.name, d.definition, m.definition, m.is_persisted, CONVERT(int, i.seed_value), CONVERT(int, i.increment_value)
            FROM sys.columns c JOIN sys.tables t ON t.object_id = c.object_id
            LEFT JOIN sys.default_constraints d ON d.object_id = c.default_object_id
            LEFT JOIN sys.computed_columns m ON m.object_id = c.object_id AND m.column_id = c.column_id
            LEFT JOIN sys.identity_columns i ON i.object_id = c.object_id AND i.column_id = c.column_id
            ORDER BY t.name, c.column_id',
        'indexes' => 'SELECT t.name, i.name, i.type_desc, i.is_unique, i.is_primary_key, i.is_unique_constraint, i.ignore_dup_key, i.filter_definition,
                COL_NAME(x.object_id, x.column_id), x.key_ordinal, x.is_descending_key, x.is_included_column
            FROM sys.indexes i JOIN sys.tables t ON t.object_id = i.object_id
            LEFT JOIN sys.index_columns x ON x.object_id = i.object_id AND x.index_id = i.index_id
            ORDER BY t.name, i.name, x.key_ordinal, 9',
        'checks' => 'SELECT OBJECT_NAME(parent_object_id), name, definition, is_disabled, is_not_trusted FROM sys.check_constraints ORDER BY name',
        'foreign keys' => 'SELECT OBJECT_NAME(k.parent_object_id), k.name, OBJECT_NAME(k.referenced_object_id), k.delete_referential_action_desc,
                k.update_referential_action_desc, k.is_disabled, k.is_not_trusted,
                COL_NAME(x.parent_object_id, x.parent_column_id), COL_NAME(x.referenced_object_id, x.referenced_column_id)
            FROM sys.foreign_keys k JOIN sys.foreign_key_columns x ON x.constraint_object_id = k.object_id ORDER BY k.name, x.constraint_column_id',
        'views and triggers' => 'SELECT o.name, m.definition, m.uses_quoted_identifier, m.uses_ansi_nulls, g.is_disabled FROM sys.sql_modules m JOIN sys.objects o ON o.object_id = m.object_id
            LEFT JOIN sys.triggers g ON g.object_id = o.object_id ORDER BY o.name',
    ]);

    foreach ($server->query('SELECT name FROM sys.tables ORDER BY name')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $quoted = '[' . str_replace(']', ']]', $table) . ']';
        $columns = $server->query("SELECT CONCAT('CONVERT(varchar(max), CONVERT(varbinary(max), ', CASE TYPE_NAME(system_type_id)
                WHEN 'text' THEN CONCAT('CONVERT(varchar(max), ', QUOTENAME(name), ')')
                WHEN 'ntext' THEN CONCAT('CONVERT(nvarchar(max), ', QUOTENAME(name), ')')
                WHEN 'xml' THEN CONCAT('CONVERT(nvarchar(max), ', QUOTENAME(name), ', 1)')
                WHEN 'float' THEN CONCAT('CONVERT(binary(8), ', QUOTENAME(name), ')')
                WHEN 'real' THEN CONCAT('CONVERT(binary(4), ', QUOTENAME(name), ')')
                ELSE QUOTENAME(name) END, '), 2)')
            FROM sys.columns WHERE object_id = OBJECT_ID(N'{$quoted}') AND TYPE_NAME(system_type_id) <> 'timestamp' ORDER BY column_id")
            ->fetchAll(PDO::FETCH_COLUMN);
        $rows = $server->query('SELECT ' . implode(', ', $columns) . " FROM {$quoted}")->fetchAll(PDO::FETCH_NUM);
        sort($rows);
        $image['rows'][$table] = $rows;
    }

    return $image;
}

/**
 * A copy of the backup with another dump in it
 */
function sqlServerBackupWith(string $path, Closure $change): string
{
    $copy = $path . '.changed.zip';
    copy($path, $copy);
    $zip = new ZipArchive();
    $zip->open($copy);
    $zip->addFromString('database.sqlsrv', $change($zip->getFromName('database.sqlsrv')));
    $zip->close();

    return $copy;
}

beforeEach(function () {
    $this->env = $_ENV;
    $this->root = null;
    DB::init();

    if (DB::connection()->getDriverName() !== 'sqlsrv') {
        $this->markTestSkipped('See BackupOtherDatabasesTest.');
    }

    LabDatabase::drop(SQL_SERVER_LAB);
    LabDatabase::create(SQL_SERVER_LAB);
    $_ENV['db_database'] = SQL_SERVER_LAB;
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/migrate.php', BASE_PATH, SQL_SERVER_LAB, 'new'];
    exec(implode(' ', array_map(escapeshellarg(...), $command)), $output, $code);
    expect($code)->toBe(0);
    DB::init();
    paymentUser('12.34')->update(['user_name' => "引号'\"反斜杠\\换行\n和表情🛫"]);

    $this->server = sqlServer();
    $this->server->exec('ALTER DATABASE CURRENT SET ALLOW_SNAPSHOT_ISOLATION ON');
    $this->server->exec(<<<'SQL'
        CREATE TABLE odd (
            id int IDENTITY(5, 3) CONSTRAINT odd_key PRIMARY KEY NONCLUSTERED, amount int NOT NULL,
            word nvarchar(20) NULL, long_text nvarchar(max) NULL, code varchar(20) COLLATE Chinese_PRC_CI_AS NULL, latin varchar(300) COLLATE SQL_Latin1_General_CP1_CI_AS NULL, fixed nchar(5) NULL,
            old_text text NULL, old_ntext ntext NULL, old_image image NULL,
            bytes varbinary(max) NULL, few_bytes varbinary(300) NULL, fixed_bytes binary(4) NULL,
            exact decimal(38, 10) NULL, price money NULL, small_price smallmoney NULL, about float NULL, roughly real NULL,
            at datetime NULL, at_2 datetime2 NULL, at_offset datetimeoffset NULL, at_minute smalldatetime NULL, day date NULL, clock time NULL,
            yes bit NULL, tiny tinyint NULL, small smallint NULL, big bigint NULL, guid uniqueidentifier NULL DEFAULT NEWID(), tree xml NULL,
            twice AS (amount * 2) PERSISTED, loud AS (UPPER(word)), version rowversion, [a]] 'name] nvarchar(10) NOT NULL DEFAULT N'it''s 默认'
        );
        CREATE CLUSTERED INDEX odd_amount ON odd (amount DESC, id);
        CREATE UNIQUE INDEX odd_word ON odd (word) INCLUDE (code, at) WHERE word IS NOT NULL;
        CREATE TABLE odd_child (
            id bigint IDENTITY PRIMARY KEY, odd_id int NOT NULL CONSTRAINT odd_parent REFERENCES odd (id) ON DELETE CASCADE,
            amount int NOT NULL DEFAULT 7 CONSTRAINT odd_positive CHECK (amount > 0), word varchar(5) NOT NULL UNIQUE
        );
        CREATE TABLE [select] ([from] int NOT NULL, [where] nvarchar(5) NOT NULL, PRIMARY KEY ([where], [from]));
        CREATE TABLE no_key (word nvarchar(5) NULL);
        CREATE TABLE emptied (id int IDENTITY(1, 2) PRIMARY KEY, amount int);
        CREATE TABLE never_used (id int IDENTITY(100, 1) PRIMARY KEY, amount int);
        CREATE TABLE [自己的表] (id int IDENTITY(1, 1) PRIMARY KEY, [备注] nvarchar(10) DEFAULT N'无');
        INSERT INTO [自己的表] ([备注]) VALUES (N'一'), (N'二');
        CREATE TABLE [never.used too]]] (id int IDENTITY(200, 1) PRIMARY KEY, amount int);
        SQL);
    $this->server->exec('CREATE TRIGGER odd_trigger ON odd_child AFTER INSERT AS SET NOCOUNT ON; -- what? :this');
    $this->server->exec('CREATE TRIGGER odd_disabled ON odd_child AFTER DELETE AS SET NOCOUNT ON; ');
    $this->server->exec('DISABLE TRIGGER odd_disabled ON odd_child');
    $bytes = '0x' . bin2hex(implode('', array_map(chr(...), range(0, 255))));
    $this->server->exec("INSERT INTO odd (amount, word, long_text, code, fixed, old_text, old_ntext, old_image, bytes, few_bytes, fixed_bytes, exact, price,
            small_price, about, roughly, at, at_2, at_offset, at_minute, day, clock, yes, tiny, small, big, tree) VALUES
        (1, N'spaces  ', REPLICATE(CONVERT(nvarchar(max), N'长🛫'), 9000), N'中文 ', N'a', 'old  ', N'旧🛫', {$bytes},
            CONVERT(varbinary(max), REPLICATE(CONVERT(varchar(max), 'z'), 30000)), {$bytes}, 0x01, 9999999999999999999999999999.9999999999,
            922337203685477.5807, -0.0001, 1.7976931348623157e308, 3.4028235e38, '2026-12-26T23:59:59.997', '9999-12-31T23:59:59.9999999',
            '2026-01-01T00:00:00.1234567+08:45', '2026-01-01T12:34:00', '0001-01-01', '23:59:59.9999999', 1, 255, -32768, 9223372036854775807,
            N'<a> <b x=\"1\"/> </a>'),
        (2, N'', N'', N'', N'', '', N'', 0x, 0x, 0x, 0x, 0, 0, 0, 0.1e0, 0.1e0, '1753-01-01', '0001-01-01', '0001-01-01', '1900-01-01',
            '9999-12-31', '00:00', 0, 0, 0, 0, N''),
        (3, NCHAR(0) + N'\"\\/''' + CHAR(13) + CHAR(10) + CHAR(9) + NCHAR(8232), NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
            NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
        (4, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
            NULL, NULL, NULL)");
    $this->server->exec("INSERT INTO odd_child (odd_id, word) VALUES (5, 'a'), (8, 'b'); INSERT INTO [select] VALUES (1, N'x'), (2, N'x');
        INSERT INTO no_key VALUES (N'same'), (N'same'), (N''), (NULL); INSERT INTO emptied (amount) VALUES (1), (2), (3); DELETE FROM emptied;
        DELETE FROM odd WHERE amount = 4; ALTER TABLE odd_child NOCHECK CONSTRAINT odd_parent;
        UPDATE odd SET code = N'5€起', latin = CONVERT(varchar(300), {$bytes}) WHERE amount = 1");

    $this->root = sys_get_temp_dir() . '/uim-backup-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/config', 0700, true);
    $this->backup = new Backup($this->root);
});

afterEach(function () {
    unset($this->server);
    DB::connection()->disconnect();
    $_ENV = $this->env;

    if ($this->root !== null) {
        exec('rm -rf ' . escapeshellarg($this->root));
        LabDatabase::drop(SQL_SERVER_LAB);
    }

    DB::init();
});

it('brings every table back byte by byte', function () {
    $before = sqlServerImage($this->server);
    $path = $this->backup->create();

    // The second time from what the first one restored
    foreach ([$path, null] as $path) {
        $path ??= $this->backup->create();
        $this->server->exec("DELETE FROM odd WHERE amount = 1; UPDATE odd SET word = NULL; DROP TABLE no_key; CREATE TABLE half_migrated (id int);
            ALTER TABLE [user] ADD half_migrated int; DELETE FROM config");
        expect(sqlServerImage($this->server))->not->toBe($before);
        $this->backup->restore($path);

        expect(sqlServerImage($this->server))->toBe($before);
    }

    $this->server->exec('INSERT INTO odd (amount) VALUES (5); INSERT INTO emptied (amount) VALUES (4); INSERT INTO never_used (amount) VALUES (1);
        INSERT INTO [never.used too]]] (amount) VALUES (1); INSERT INTO [自己的表] DEFAULT VALUES');
    expect($before['rows']['odd'])->toHaveCount(3)
        ->and((int) $this->server->query('SELECT MAX(id) FROM odd')->fetchColumn())->toBe(17)
        ->and((int) $this->server->query('SELECT id FROM emptied')->fetchColumn())->toBe(7)
        ->and((int) $this->server->query('SELECT id FROM never_used')->fetchColumn())->toBe(100)
        ->and((int) $this->server->query('SELECT id FROM [never.used too]]]')->fetchColumn())->toBe(200)
        ->and((int) $this->server->query('SELECT MAX(id) FROM [自己的表]')->fetchColumn())->toBe(3);
});

it('leaves everything as it was when a restore fails', function (Closure $break) {
    $path = $break($this->backup->create());
    $this->server->exec('DELETE FROM odd WHERE amount = 1');
    $before = sqlServerImage($this->server);

    // ZipArchive also warns of a damaged archive.
    set_error_handler(static fn (): bool => true, E_WARNING);

    try {
        expect(fn () => $this->backup->restore($path))->toThrow(RuntimeException::class);
    } finally {
        restore_error_handler();
    }

    expect(sqlServerImage($this->server))->toBe($before);
})->with([
    'the archive is damaged' => [static function (string $path): string {
        $zip = new ZipArchive();
        $zip->open($path);
        $size = $zip->statName('database.sqlsrv')['comp_size'];
        $zip->close();
        $file = new SplFileObject($path, 'r+');
        $file->fseek(intdiv($size, 2));
        $file->fwrite(str_repeat("\0", 64));

        return $path;
    }],
    'the end is missing' => [static fn (string $path): string => sqlServerBackupWith(
        $path,
        static fn (string $dump): string => substr($dump, 0, (int) strrpos(rtrim($dump), "\n") + 1)
    )],
    'rows are missing' => [static fn (string $path): string => sqlServerBackupWith(
        $path,
        static fn (string $dump): string => str_replace("[\"same\"]\n", '', $dump)
    )],
    'an index is missing' => [static fn (string $path): string => sqlServerBackupWith(
        $path,
        static fn (string $dump): string => (string) preg_replace('/^"CREATE UNIQUE NONCLUSTERED INDEX \[odd_word].*\n/m', '', $dump)
    )],
    'a constraint does not hold after all rows are in' => [static fn (string $path): string => sqlServerBackupWith(
        $path,
        static fn (string $dump): string => str_replace('["2","8","7","b"]', '["2","8","-7","b"]', $dump)
    )],
    'it is of another kind of database' => [static function (string $path): string {
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->renameName('database.sqlsrv', 'database.sqlite');
        $zip->close();

        return $path;
    }],
]);

it('reads all tables as they are at one moment, and gives way to the site', function (string $snapshot) {
    $this->server->exec("ALTER DATABASE CURRENT SET ALLOW_SNAPSHOT_ISOLATION {$snapshot};
        CREATE TABLE left_half (number int); CREATE TABLE right_half (number int); CREATE TABLE middle (word nchar(1000));
        INSERT INTO middle SELECT TOP 5000 N'x' FROM sys.all_columns");
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/sql-server-writer.php', BASE_PATH, SQL_SERVER_LAB];
    $writer = proc_open($command, [['pipe', 'r'], ['pipe', 'w']], $pipes);
    expect(fgets($pipes[1]))->toBe("started\n");

    ob_start();
    $path = $this->backup->create();
    $said = ob_get_clean();
    fwrite($pipes[0], "stop\n");
    $wrote = json_decode((string) fgets($pipes[1]), true);
    proc_close($writer);
    $this->backup->restore($path);
    [$left, $right] = array_map(
        fn (string $table): array => $this->server->query("SELECT number FROM {$table} ORDER BY number")->fetchAll(PDO::FETCH_COLUMN),
        ['left_half', 'right_half']
    );

    expect($left)->not->toBeEmpty()
        ->and($left)->toBe($right)
        ->and($wrote['failed'])->toBe(0)
        ->and($wrote['written'])->toBeGreaterThan(count($left))
        ->and($said)->toBe($snapshot === 'ON' ? '' : '数据库没有打开快照隔离，备份完成之前网站的写入都要等。要让网站在备份时照常写，请在数据库里运行一次：'
            . 'ALTER DATABASE [' . SQL_SERVER_LAB . '] SET ALLOW_SNAPSHOT_ISOLATION ON' . PHP_EOL);
})->with(['ON', 'OFF']);

it('refuses a table that does not show all of its rows', function () {
    $this->server->exec('CREATE FUNCTION odd_filter(@id int) RETURNS TABLE WITH SCHEMABINDING AS RETURN SELECT 1 AS yes WHERE @id < 8');
    $this->server->exec('CREATE SECURITY POLICY odd_policy ADD FILTER PREDICATE dbo.odd_filter(id) ON dbo.odd');

    expect(fn () => $this->backup->create())->toThrow(RuntimeException::class, '还不能备份 odd，');
});

it('brings triggers back under the settings and the names that they have now', function () {
    $this->server->exec('CREATE TABLE renamed_later (id int, state varchar(10)); CREATE TABLE trigger_log (note varchar(20))');
    $this->server->exec('SET QUOTED_IDENTIFIER OFF; SET ANSI_NULLS OFF');
    $this->server->exec('CREATE TRIGGER dbo.old_name ON [dbo].renamed_later AFTER INSERT AS
        IF EXISTS (SELECT 1 FROM inserted WHERE state = NULL) INSERT INTO trigger_log VALUES ("closed")');
    $this->server->exec("SET QUOTED_IDENTIFIER ON; SET ANSI_NULLS ON; EXEC sp_rename 'old_name', 'new name'; EXEC sp_rename 'renamed_later', 'present'");
    $this->server->exec('CREATE TRIGGER old_name ON trigger_log AFTER DELETE AS INSERT INTO table_that_is_gone VALUES (1)');
    $this->backup->restore($this->backup->create());
    $before = sqlServerImage($this->server);
    $this->backup->restore($this->backup->create());
    expect(sqlServerImage($this->server))->toBe($before);

    $this->server->exec('INSERT INTO present VALUES (1, NULL)');
    expect($this->server->query('SELECT note FROM trigger_log')->fetchAll(PDO::FETCH_COLUMN))->toBe(['closed'])
        ->and($this->server->query('SELECT name FROM sys.triggers ORDER BY name')->fetchAll(PDO::FETCH_COLUMN))
        ->toBe(['new name', 'odd_disabled', 'odd_trigger', 'old_name']);
});

it('leaves views and procedures where they are and says so', function () {
    foreach (['CREATE TABLE gone (id int)', 'CREATE VIEW broken AS SELECT id FROM gone', 'DROP TABLE gone', 'CREATE VIEW early AS SELECT id FROM odd',
        'CREATE VIEW late AS SELECT id FROM odd', 'ALTER VIEW early AS SELECT id FROM late', "EXEC sp_rename 'late', 'later'",
        'CREATE VIEW late AS SELECT 1 AS id', 'CREATE PROCEDURE counts AS SELECT COUNT(*) FROM odd', 'CREATE SEQUENCE numbers'] as $statement) {
        $this->server->exec($statement);
    }

    $before = sqlServerImage($this->server);
    ob_start();
    $path = $this->backup->create();
    $said = ob_get_clean();
    $this->server->exec('DELETE FROM odd');
    $this->backup->restore($path);

    expect(sqlServerImage($this->server))->toBe($before)
        ->and($said)->toBe('备份里没有带上这些视图、存储过程、函数、序列和同义词：broken、counts、early、late、later、numbers。'
            . '恢复到同一个库时它们还在，搬到别的库要自己重新建' . PHP_EOL)
        ->and((int) $this->server->query('SELECT COUNT(*) FROM later')->fetchColumn())->toBe(3);
});

it('does not keep a backup during which the structure changed', function (string $snapshot, string $statement) {
    if ($snapshot === 'OFF') {
        $this->expectOutputRegex('/^数据库没有打开快照隔离/u');
    }

    $this->server->exec("ALTER DATABASE CURRENT SET ALLOW_SNAPSHOT_ISOLATION {$snapshot};
        CREATE TABLE middle (word nchar(1000)); INSERT INTO middle SELECT TOP 40000 N'x' FROM sys.all_columns a CROSS JOIN sys.all_columns b;
        CREATE TABLE a_first (id int NOT NULL, amount int); INSERT INTO a_first VALUES (1, 1), (1, -1); CREATE INDEX first_amount ON a_first (amount)");
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/sql-server-change.php', BASE_PATH, SQL_SERVER_LAB, $this->root . '/storage/backups', $statement];
    $changer = proc_open($command, [['pipe', 'r'], ['pipe', 'w']], $pipes);
    expect(fgets($pipes[1]))->toBe("ready\n")
        ->and(fn () => $this->backup->create())->toThrow(RuntimeException::class, '备份时有人改了')
        ->and(fgets($pipes[1]))->toBe("changed\n")
        ->and(glob($this->root . '/storage/backups/*'))->toBe([]);
    proc_close($changer);
})->with([
    'a new table' => ['ON', 'CREATE TABLE added (id int PRIMARY KEY, amount int CHECK (amount > 0))'],
    'a new table while the others are locked' => ['OFF', 'CREATE TABLE added (id int PRIMARY KEY, amount int CHECK (amount > 0))'],
    'a unique index' => ['ON', 'DELETE FROM a_first WHERE amount = -1; CREATE UNIQUE INDEX first_id ON a_first (id)'],
    'a check' => ['ON', 'UPDATE a_first SET amount = 1; ALTER TABLE a_first ADD CONSTRAINT positive CHECK (amount > 0)'],
    'a dropped index' => ['ON', 'DROP INDEX first_amount ON a_first'],
]);

it('uses the server that is written to, whatever the prefix', function () {
    $before = sqlServerImage($this->server);
    $_ENV['write_db_host'] = $_ENV['db_host'];
    $_ENV['read_db_hosts'] = ['192.0.2.1'];
    $_ENV['enable_db_rw_split'] = true;
    $_ENV['db_prefix'] = 'other_';
    $path = $this->backup->create();
    $this->server->exec('DELETE FROM odd');
    $this->backup->restore($path);

    expect(sqlServerImage($this->server))->toBe($before);
});

it('refuses what it could not bring back', function (string $statement, string $name) {
    $this->server->exec($statement);

    expect(fn () => $this->backup->create())->toThrow(RuntimeException::class, $name)
        ->and($this->backup->list())->toBe([]);
})->with([
    'a columnstore' => ['CREATE TABLE unusual (id int, INDEX store CLUSTERED COLUMNSTORE)', '还不能备份 unusual'],
    'a disabled index' => ['ALTER INDEX odd_word ON odd DISABLE', '还不能备份 odd.odd_word'],
    'a trigger with a column that is gone' => [
        "CREATE TABLE before (id int, gone int); EXEC('CREATE TRIGGER unusual ON before AFTER INSERT AS SELECT gone FROM inserted'); ALTER TABLE before DROP COLUMN gone",
        '还不能备份触发器 unusual',
    ],
    'a view that holds on to a table' => ['CREATE VIEW unusual WITH SCHEMABINDING AS SELECT id FROM dbo.odd', '还不能备份 unusual'],
    'a function that holds on to a table' => [
        'CREATE FUNCTION unusual() RETURNS int WITH SCHEMABINDING AS BEGIN RETURN (SELECT COUNT(*) FROM dbo.odd) END',
        '还不能备份 unusual',
    ],
    'an unknown type' => ['CREATE TABLE unusual (place geography)', '还不能备份 [unusual] 的 [place]'],
    'an old compatibility level' => ['ALTER DATABASE CURRENT SET COMPATIBILITY_LEVEL = 120', '兼容级别'],
]);

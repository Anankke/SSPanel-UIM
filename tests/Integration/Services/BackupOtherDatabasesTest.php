<?php

declare(strict_types=1);

use App\Services\Backup;
use App\Services\DB;
use App\Services\TableLocks;
use Illuminate\Database\Schema\Blueprint;
use Tests\Fixtures\LabDatabase;

const BACKUP_OTHER_LAB = 'sspanel_test_backup';

function backupOtherRows(): array
{
    $schema = DB::schema();
    $rows = [];

    foreach ($schema->getTableListing($schema->getCurrentSchemaListing(), false) as $table) {
        $rows[$table] = DB::table($table)->get()->map(static fn (stdClass $row): array => (array) $row)->all();
    }

    ksort($rows);

    return $rows;
}

function backupClientTooOld(): bool
{
    preg_match('/\d+/', (string) shell_exec('pg_dump --version 2>/dev/null'), $client);

    return (int) ($client[0] ?? 0) < (int) DB::connection()->getServerVersion();
}

beforeEach(function () {
    $this->env = $_ENV;
    $this->path = getenv('PATH');
    $this->root = null;
    DB::init();

    if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite', 'sqlsrv'], true)) {
        $this->markTestSkipped('See BackupTest.');
    }

    if (DB::connection()->getDriverName() === 'sqlsrv') {
        // See SqlServerBackupTest for what it says without snapshot isolation.
        $this->expectOutputRegex('/^/');
    }

    if (DB::connection()->getDriverName() === 'pgsql' && backupClientTooOld()) {
        $this->markTestSkipped('needs a pg_dump that is not older than the server');
    }

    LabDatabase::drop(BACKUP_OTHER_LAB);
    LabDatabase::create(BACKUP_OTHER_LAB);
    $_ENV['db_database'] = LabDatabase::name(BACKUP_OTHER_LAB);
    $command = [PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/migrate.php', BASE_PATH, $_ENV['db_database'], 'new'];
    exec(implode(' ', array_map(escapeshellarg(...), $command)), $output, $code);
    expect($code)->toBe(0);
    DB::init();
    paymentUser('12.34')->update(['user_name' => "引号'\"反斜杠\\换行\n和表情🛫"]);

    $this->root = sys_get_temp_dir() . '/uim-backup-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/config', 0700, true);
    file_put_contents($this->root . '/config/appprofile.php', '<?php // before');
    $this->backup = new Backup($this->root);
});

afterEach(function () {
    putenv('PATH=' . $this->path);
    DB::connection()->disconnect();
    $_ENV = $this->env;

    if ($this->root !== null) {
        exec('rm -rf ' . escapeshellarg($this->root));
        LabDatabase::drop(BACKUP_OTHER_LAB);
    }

    DB::init();
});

it('undoes what happened after the backup, a connection open the whole time', function () {
    $before = backupOtherRows();
    $path = $this->backup->create();

    DB::table('user')->delete();
    DB::schema()->create('half_migrated', static fn (Blueprint $table) => $table->id());
    file_put_contents($this->root . '/config/appprofile.php', '<?php // after');
    $files = $this->backup->restore($path);

    expect(backupOtherRows())->toBe($before)
        ->and($before['user'])->toHaveCount(1)
        ->and($files)->toBe(['appprofile.php'])
        ->and(file_get_contents($this->root . '/config/appprofile.php'))->toBe('<?php // before')
        ->and(paymentUser('1')->id)->toBe($before['user'][0]['id'] + 1);
});

it('leaves the database alone when the backup cannot be loaded', function () {
    $before = backupOtherRows();
    $path = $this->root . '/broken.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('database.pgsql', 'CREATE TABLE half_loaded (id int); nonsense;');
    $zip->addFromString('database.sqlite', 'nonsense');
    $zip->addFromString('database.sqlsrv', '"DROP TABLE [user]"' . "\n" . 'nonsense');
    $zip->close();

    expect(fn () => $this->backup->restore($path))->toThrow(RuntimeException::class)
        ->and(backupOtherRows())->toBe($before);
});

it('leaves the database alone when another connection has a table', function () {
    $before = backupOtherRows();
    $path = $this->backup->create();
    TableLocks::$seconds = 1;
    $other = LabDatabase::connect(BACKUP_OTHER_LAB);
    $other->beginTransaction();
    $other->table('user')->update(['user_name' => 'held']);

    try {
        expect(fn () => $this->backup->restore($path))->toThrow(RuntimeException::class);
    } finally {
        $other->rollBack();
        $other->disconnect();
        TableLocks::$seconds = 10;
    }

    expect(backupOtherRows())->toBe($before);
});

it('leaves the database alone when the backup is of another kind of database', function () {
    $before = backupOtherRows();
    $path = $this->root . '/other.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('database.sql', 'DROP TABLE user');
    $zip->close();

    expect(fn () => $this->backup->restore($path))->toThrow(RuntimeException::class, '同一种数据库')
        ->and(backupOtherRows())->toBe($before);
});

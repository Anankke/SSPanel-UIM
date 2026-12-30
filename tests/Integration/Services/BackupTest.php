<?php

declare(strict_types=1);

use App\Command\Migration;
use App\Services\Backup;
use App\Services\DB;
use App\Services\TableLocks;

const BACKUP_SITE = 'uim_backup_site';
const BACKUP_EMPTY = 'uim_backup_empty';
const BACKUP_USER = 'uim_backup';
const BACKUP_PASSWORD = 'p"a#s\\s \'x';

function useBackupDatabase(string $name): void
{
    $_ENV['db_database'] = $name;
    DB::init();
}

function backupClientMissing(): bool
{
    return trim((string) shell_exec('command -v mariadb-dump || command -v mysqldump')) === '';
}

/**
 * @return array<string, array<int, mixed>>
 */
function backupTables(): array
{
    $tables = [];

    foreach (DB::schema()->getTableListing($_ENV['db_database'], false) as $table) {
        $tables[$table] = [
            // MySQL also names the character set of a column whose table came out of a dump.
            str_replace(' CHARACTER SET utf8mb4 COLLATE', ' COLLATE', array_values((array) DB::selectOne("SHOW CREATE TABLE `{$table}`"))[1]),
            DB::table($table)->count(),
            DB::selectOne("CHECKSUM TABLE `{$table}`")->Checksum,
        ];
    }

    ksort($tables);

    return $tables;
}

beforeEach(function () {
    if (! in_array(DB::getConfig()['driver'], ['mariadb', 'mysql'], true)) {
        $this->markTestSkipped('See BackupOtherDatabasesTest.');
    }

    $this->env = $_ENV;
    $this->path = getenv('PATH');
    DB::init();

    foreach ([BACKUP_SITE, BACKUP_EMPTY] as $name) {
        DB::statement("DROP DATABASE IF EXISTS {$name}");
        DB::statement("CREATE DATABASE {$name}");
    }

    DB::statement('DROP USER IF EXISTS ' . BACKUP_USER . "@'%'");
    DB::statement('CREATE USER ' . BACKUP_USER . "@'%' IDENTIFIED BY " . DB::connection()->getPdo()->quote(BACKUP_PASSWORD));

    foreach ([BACKUP_SITE, BACKUP_EMPTY] as $name) {
        DB::statement("GRANT ALL ON {$name}.* TO " . BACKUP_USER . "@'%'");
    }

    $_ENV['db_username'] = BACKUP_USER;
    $_ENV['db_password'] = BACKUP_PASSWORD;
    useBackupDatabase(BACKUP_SITE);

    ob_start();
    (new Migration(['xcat', 'Migration', 'new']))->boot();
    (new Migration(['xcat', 'Migration', 'latest']))->boot();
    ob_end_clean();

    $user = paymentUser('12.34');
    $user->user_name = "引号'\"反斜杠\\换行\n和表情🛫";
    $user->save();
    DB::table('online_log')->insert([
        'user_id' => $user->id, 'ip' => '2001:db8::1', 'node_id' => 1, 'first_time' => 1, 'last_time' => 2,
    ]);
    // The client of MariaDB writes generated columns in a way that MySQL refuses.
    $twice = DB::getConfig()['driver'] === 'mariadb' ? 'INT AS (amount * 2) STORED' : 'INT';
    DB::statement("CREATE TABLE odd (id INT PRIMARY KEY AUTO_INCREMENT, raw VARBINARY(256), bits BIT(3), nothing INT, amount INT,
        day DATETIME, twice {$twice}, at TIMESTAMP NOT NULL)");
    DB::statement("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    DB::insert('INSERT INTO odd (id, raw, bits, amount, day, at) VALUES (0, ?, 5, 21, ?, ?)', [
        implode('', array_map(chr(...), range(0, 255))), '0000-00-00 00:00:00', '2026-03-08 10:30:00',
    ]);
    DB::statement('CREATE VIEW odd_view AS SELECT id FROM odd');

    $this->root = sys_get_temp_dir() . '/uim-backup-' . bin2hex(random_bytes(6));
    mkdir($this->root . '/config', 0700, true);
    $config = '';

    foreach ($_ENV as $key => $value) {
        if (str_starts_with($key, 'db_') || $key === 'enable_db_rw_split') {
            $config .= "\$_ENV['{$key}'] = " . var_export($value, true) . ";\n";
        }
    }

    file_put_contents($this->root . '/config/.config.php', "<?php\n" . $config);
    file_put_contents($this->root . '/config/appprofile.php', '<?php // before');
    file_put_contents($this->root . '/config/surge.conf', '# before');
    $this->backup = new Backup($this->root);
});

afterEach(function () {
    if (! isset($this->env)) {
        return;
    }

    putenv('PATH=' . $this->path);
    exec('rm -rf ' . escapeshellarg($this->root));
    $_ENV = $this->env;
    DB::init();

    foreach ([BACKUP_SITE, BACKUP_EMPTY] as $name) {
        DB::statement("DROP DATABASE {$name}");
    }

    DB::statement('DROP USER ' . BACKUP_USER . "@'%'");
});

it('brings the whole database back in an empty one', function () {
    $before = backupTables();
    $path = $this->backup->create();

    useBackupDatabase(BACKUP_EMPTY);
    $files = $this->backup->restore($path);

    expect($before)->toHaveKeys(['user', 'online_log', 'odd'])
        ->and(backupTables())->toBe($before)
        ->and(DB::table('odd_view')->count())->toBe(1)
        ->and($files)->not->toContain('.config.php')
        ->and(fileperms($path) & 0777)->toBe(0600);

    useBackupDatabase(BACKUP_SITE);
    expect(backupTables())->toBe($before);
})->skip(backupClientMissing(...), 'needs mariadb-dump or mysqldump');

it('undoes what happened after the backup', function () {
    $before = backupTables();
    $config = file_get_contents($this->root . '/config/.config.php');
    $path = $this->backup->create();

    DB::table('user')->delete();
    DB::statement('CREATE TABLE half_migrated (id INT)');
    file_put_contents($this->root . '/config/.config.php', $config . '// after');
    file_put_contents($this->root . '/config/appprofile.php', '<?php // after');
    unlink($this->root . '/config/surge.conf');
    $second = $this->backup->create();
    $files = $this->backup->restore($path);

    expect(backupTables())->toBe($before)
        ->and($files)->toBe(['.config.php', 'appprofile.php', 'surge.conf'])
        ->and(file_get_contents($this->root . '/config/.config.php'))->toBe($config)
        ->and(file_get_contents($this->root . '/config/appprofile.php'))->toBe('<?php // before')
        ->and(file_get_contents($this->root . '/config/surge.conf'))->toBe('# before')
        ->and(glob($this->root . '/storage/backups/*'))->toBe([$path, $second]);
})->skip(backupClientMissing(...), 'needs mariadb-dump or mysqldump');

it('leaves the database alone when the backup is damaged', function () {
    $before = backupTables();
    $path = $this->backup->create();
    $bytes = file_get_contents($path);
    file_put_contents($path, substr_replace($bytes, str_repeat('x', 64), intdiv(strlen($bytes), 3), 64));

    set_error_handler(static fn (): bool => true);

    try {
        expect(fn () => $this->backup->restore($path))->toThrow(RuntimeException::class, '解不开');
    } finally {
        restore_error_handler();
    }

    expect(backupTables())->toBe($before)
        ->and(glob($this->root . '/storage/backups/*'))->toBe([$path]);
})->skip(backupClientMissing(...), 'needs mariadb-dump or mysqldump');

it('leaves the database alone when another connection has a table', function () {
    $before = backupTables();
    $path = $this->backup->create();
    TableLocks::$seconds = 1;
    $manager = new DB();
    $manager->addConnection(DB::getConfig());
    $other = $manager->getConnection();
    $other->beginTransaction();
    $other->table('user')->count();

    try {
        expect(fn () => $this->backup->restore($path))->toThrow(PDOException::class, 'Lock wait timeout');
    } finally {
        $other->disconnect();
        TableLocks::$seconds = 10;
    }

    expect(backupTables())->toBe($before)
        ->and(DB::table('odd_view')->count())->toBe(1);
})->skip(backupClientMissing(...), 'needs mariadb-dump or mysqldump');

it('names the missing package and leaves nothing behind', function () {
    putenv('PATH=');

    expect(fn () => $this->backup->create())->toThrow(RuntimeException::class, 'mariadb-client')
        ->and(glob($this->root . '/storage/backups/*'))->toBe([]);
});

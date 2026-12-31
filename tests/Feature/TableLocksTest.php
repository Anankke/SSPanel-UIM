<?php

declare(strict_types=1);

use App\Command\Migration;
use App\Services\DB;
use App\Services\Migrations;
use App\Services\TableLocks;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Tests\Fixtures\Site;

function lockedSiteState(Connection $db): array
{
    $schema = $db->getSchemaBuilder();
    $tables = $schema->getTableListing($schema->getCurrentSchemaListing(), false);
    sort($tables);

    return [
        array_combine($tables, array_map($schema->getColumnListing(...), $tables)),
        $db->table(Migrations::TABLE)->orderBy('id')->pluck('migration')->all(),
        $db->table('announcement')->orderBy('id')->pluck('content')->all(),
    ];
}

beforeEach(function () {
    $this->site = new Site();
    $this->site->install();
    file_put_contents($this->site->path . '/config/.config.php', ' App\Services\TableLocks::$seconds = 1;', FILE_APPEND);
    $this->site->db->table('announcement')->insert(['content' => 'before']);
    $manager = new DB();
    $manager->addConnection($this->site->db->getConfig());
    $this->other = $manager->getConnection();
    $this->hold = function (): void {
        $this->other->beginTransaction();
        in_array($this->other->getDriverName(), ['sqlite', 'sqlsrv'], true)
            ? $this->other->table('announcement')->insert(['content' => 'held'])
            : $this->other->table('announcement')->count();
    };
    $this->held = $this->other->getDriverName() === 'sqlite' ? '等不到数据库的锁' : '等不到表 announcement 的锁';
    $this->note = BASE_PATH . '/storage/maintenance';
    $migrations = $this->site->path . '/local/migrations';
    mkdir($migrations);
    $this->migration = static fn (string $name, string $up): int|false => file_put_contents("{$migrations}/{$name}.php", <<<PHP
    <?php

    use App\Services\DB;
    use Illuminate\Database\Schema\Blueprint;

    return new class() extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
            {$up}
        }
    };
    PHP);
    $this->prepare = function (string $script, string $version): void {
        is_dir($this->site->path . '/data') || mkdir($this->site->path . '/data');
        touch($this->site->path . '/.env');
        file_put_contents($this->site->path . '/data/.version', $version);
        file_put_contents($this->site->path . '/' . $script, str_replace(
            ['/app/', '/data/sspanel', "'/.env'"],
            [$this->site->path . '/', $this->site->path . '/data', var_export($this->site->path . '/.env', true)],
            file_get_contents(BASE_PATH . '/docker/' . $script)
        ));
    };
    $this->docker = function (string $script, string $version): array {
        ($this->prepare)($script, $version);
        exec('cd ' . escapeshellarg($this->site->path) . " && echo y | timeout 60 php {$script} 2>&1", $output, $code);

        return [$code, implode(PHP_EOL, $output)];
    };
    $this->record = BASE_PATH . '/storage/backups/last-update';
    $this->change = "DB::schema()->table('announcement', static fn (Blueprint \$table) => \$table->string('note')->default(''));";
    $this->since = time();
});

afterEach(function () {
    $this->other->disconnect();
    array_map(unlink(...), array_filter([$this->note, $this->record], is_file(...)));
    $this->site->remove();
    array_map(unlink(...), array_filter(
        glob(BASE_PATH . '/storage/backups/sspanel-*.zip'),
        fn (string $path): bool => filemtime($path) >= $this->since - 60
    ));
});

it('gives up a migration before the first change while another connection has a table', function () {
    ($this->migration)('2020010100_first', "DB::schema()->create('lab', static fn (Blueprint \$table) => \$table->id());");
    ($this->migration)('2020010200_second', $this->change);
    $before = lockedSiteState($this->site->db);
    ($this->hold)();

    foreach (['wait', 'latest'] as $command) {
        $start = microtime(true);
        [$code, $output] = $this->site->xcat('Migration', $command);

        expect($output)->toContain($this->held)->toContain('数据库没有改动')
            ->and($code)->toBe(Migration::EXIT_LOCKED)
            ->and(microtime(true) - $start)->toBeBetween(0.8, 9);
    }

    $this->other->rollBack();

    expect(lockedSiteState($this->site->db))->toBe($before)
        ->and($this->site->xcat('Migration', 'wait'))->toBe([Migration::EXIT_OK, ''])
        ->and($this->site->xcat('Migration', 'latest')[0])->toBe(Migration::EXIT_OK)
        ->and($this->site->db->getSchemaBuilder()->hasTable('lab'))->toBeTrue()
        ->and($this->site->db->getSchemaBuilder()->hasColumn('announcement', 'note'))->toBeTrue();
});

it('does not look for other connections when there is nothing to migrate', function () {
    ($this->hold)();

    expect($this->site->xcat('Migration', 'latest')[0])->toBe(Migration::EXIT_OK);
});

it('does not call the database unchanged while an upgrade that was cut off goes on', function (string $state) {
    file_put_contents($this->note, "key\n{$state}\n\n\n\n");
    ($this->hold)();

    expect($this->site->xcat('Migration', 'wait')[1])->toContain($this->held)->not->toContain('数据库没有改动');
})->with(['yes', 'reopened']);

it('waits for a query that takes no locks on the rows it reads', function () {
    $query = $this->other->getPdo()->query('SELECT a.content FROM [announcement] a WITH (NOLOCK) CROSS JOIN sys.all_columns b CROSS JOIN sys.all_columns c');
    $query->fetch();
    [$code, $output] = $this->site->xcat('Migration', 'wait');

    expect($output)->toContain($this->held)->and($code)->toBe(Migration::EXIT_LOCKED);
    unset($query);
})->skip(fn (): bool => DB::getConfig()['driver'] !== 'sqlsrv', 'only SQL Server has such queries');

it('names the table that a statement waits for, not its database or schema', function (string $sql, string $named) {
    $error = new PDOException('');
    $error->errorInfo = match (DB::getConfig()['driver']) {
        'sqlite' => ['HY000', 5, ''],
        'pgsql' => ['55P03', 7, ''],
        'sqlsrv' => ['42000', 1222, ''],
        default => ['HY000', 1205, ''],
    };

    expect(TableLocks::explain(new QueryException('default', $sql, [], $error)))
        ->toContain($this->other->getDriverName() === 'sqlite' ? '等不到数据库的锁' : '等不到' . $named . '的锁');
})->with([
    ['drop table `site`.`user`', '表 user '],
    ['alter table "public"."user" add column "a" int', '表 user '],
    ['ALTER TABLE [dbo] . [user] ADD a int', '表 user '],
    ['drop table `user`', '表 user '],
    ['drop table `site`.`user`, `site`.`node`', '数据库里的表'],
    ['drop table "public"."user", "public"."node" cascade', '数据库里的表'],
]);

it('leaves the site of the Docker image open and as it is when a rollback finds a table in use', function () {
    require_once BASE_PATH . '/app/predefine.php';
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    file_put_contents($this->record, '26.5.0 ' . $match[1] . ' ' . VERSION);
    $this->site->db->table('announcement')->insert(['content' => 'after']);
    $before = lockedSiteState($this->site->db);
    ($this->hold)();
    [$code, $output] = ($this->docker)('rollback.php', VERSION);
    $this->other->rollBack();

    expect($output)->toContain($this->held)->toContain('什么都没有改')->and($code)->toBe(1)
        ->and(is_file($this->note))->toBeFalse()
        ->and(lockedSiteState($this->site->db))->toBe($before);

    [$code, $output] = ($this->docker)('rollback.php', VERSION);

    expect($output)->toContain('现在是 26.5.0')->and($code)->toBe(0)
        ->and($this->site->db->table('announcement')->pluck('content')->all())->toBe(['before']);
});

it('waits for a migration that was killed before the site of the Docker image goes back', function (string $table) {
    require_once BASE_PATH . '/app/predefine.php';
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    file_put_contents($this->record, '26.5.0 ' . $match[1] . ' ' . VERSION);
    file_put_contents($this->site->path . '/holder.php', <<<'PHP'
    <?php
    require 'vendor/autoload.php';
    require 'config/.config.php';
    App\Services\DB::init();
    App\Services\ProcessLock::take(App\Services\ProcessLock::MIGRATION);
    $db = App\Services\DB::connection();

    match ($db->getDriverName()) {
        'mariadb', 'mysql' => $db->unprepared("LOCK TABLES {$argv[1]} WRITE"),
        'pgsql' => [$db->beginTransaction(), $db->unprepared("LOCK TABLE {$argv[1]} IN ACCESS EXCLUSIVE MODE")],
        default => [$db->beginTransaction(), $db->table($argv[1])->update([$argv[1] === 'config' ? 'mark' : 'content' => 'held'])],
    };
    touch('held');
    sleep(8);
    PHP);
    $holder = proc_open([PHP_BINARY, 'holder.php', $table], [], $pipes, $this->site->path);

    while (! is_file($this->site->path . '/held')) {
        usleep(20000);
        clearstatcache();
    }

    [$code, $output] = ($this->docker)('rollback.php', VERSION);
    proc_close($holder);

    expect($output)->toContain('等正在跑的数据库迁移结束')->toContain('现在是 26.5.0')->and($code)->toBe(0);
})->with(['announcement', 'config']);

it('lets a migration run while it asks whether the site of the Docker image goes back', function () {
    require_once BASE_PATH . '/app/predefine.php';
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    file_put_contents($this->record, '26.5.0 ' . $match[1] . ' ' . VERSION);
    ($this->prepare)('rollback.php', VERSION);
    $process = proc_open([PHP_BINARY, 'rollback.php'], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->site->path);
    $output = '';

    while (! str_contains($output, '(y/N)') && ! feof($pipes[1])) {
        $output .= fread($pipes[1], 8192);
    }

    file_put_contents($this->site->path . '/take.php', <<<'PHP'
    <?php
    require 'vendor/autoload.php';
    require 'config/.config.php';
    App\Services\DB::init();
    echo App\Services\ProcessLock::take(App\Services\ProcessLock::MIGRATION) ? 'free' : 'taken';
    PHP);
    exec('cd ' . escapeshellarg($this->site->path) . ' && ' . escapeshellarg(PHP_BINARY) . ' take.php', $lock);
    fwrite($pipes[0], "y\n");
    $output .= stream_get_contents($pipes[1]);

    expect($lock)->toBe(['free'])->and($output)->toContain('现在是 26.5.0')->and(proc_close($process))->toBe(0);
});

it('changes nothing if the site of the Docker image has been upgraded while it asks', function () {
    require_once BASE_PATH . '/app/predefine.php';
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    ($this->prepare)('rollback.php', '26.5.0');
    $process = proc_open([PHP_BINARY, 'rollback.php'], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->site->path);
    $output = '';

    while (! str_contains($output, '(y/N)') && ! feof($pipes[1])) {
        $output .= fread($pipes[1], 8192);
    }

    file_put_contents($this->record, '26.5.0 ' . $match[1] . ' ' . VERSION);
    file_put_contents($this->site->path . '/data/.version', VERSION);
    fwrite($pipes[0], "y\n");
    $output .= stream_get_contents($pipes[1]);

    expect($output)->toContain('只把版本改回去')->toContain('什么都没有改，请再运行一次')->and(proc_close($process))->toBe(1)
        ->and(file_get_contents($this->site->path . '/.env'))->toBe('')
        ->and(file_get_contents($this->site->path . '/data/.version'))->toBe(VERSION);
});

it('makes no backup for the Docker image and does not go back while another connection has a table for itself', function (string $table) {
    require_once BASE_PATH . '/app/predefine.php';
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    file_put_contents($this->record, '26.5.0 ' . $match[1] . ' ' . VERSION);
    $this->held = str_replace('announcement', $table, $this->held);
    $before = lockedSiteState($this->site->db);
    $backups = glob(BASE_PATH . '/storage/backups/*.zip');
    match ($this->other->getDriverName()) {
        'mariadb', 'mysql' => $this->other->unprepared("LOCK TABLES {$table} WRITE"),
        'pgsql' => [$this->other->beginTransaction(), $this->other->unprepared("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE")],
        default => [$this->other->beginTransaction(), $this->other->table($table)->update([$table === 'config' ? 'mark' : 'content' => 'held'])],
    };
    [$code, $output] = ($this->docker)('init.php', '26.5.0');
    $back = ($this->docker)('rollback.php', VERSION);
    $this->other->disconnect();

    expect($back[1])->toContain($this->held)->toContain('什么都没有改')->and($back[0])->toBe(1)->and(is_file($this->note))->toBeFalse();

    expect($output)->toContain($this->held)->toContain('nothing has been changed')->and($code)->toBe(Migration::EXIT_LOCKED)
        ->and(glob(BASE_PATH . '/storage/backups/*.zip'))->toBe($backups)
        ->and(lockedSiteState($this->site->db))->toBe($before)
        ->and(($this->docker)('init.php', '26.5.0')[0])->toBe(0);
})->with(['announcement', 'config']);

it('gives up a migration when another connection takes a table later', function () {
    ($this->migration)('2020010100_first', <<<'PHP'
    $manager = new DB();
            $manager->addConnection(DB::getConfig());
            $GLOBALS['other'] = $manager->getConnection();
            $GLOBALS['other']->beginTransaction();
            $GLOBALS['other']->table('announcement')->insert(['content' => 'held']);
    PHP);
    ($this->migration)('2020010200_second', $this->change);
    [$code, $output] = $this->site->xcat('Migration', 'latest');

    $failed = $this->other->getDriverName() === 'sqlite' ? '2020010100_first' : '2020010200_second';

    expect($output)->toContain("Migration {$failed} failed")->toContain($this->held)
        ->and($code)->toBe(Migration::EXIT_FAILED)
        ->and($this->site->db->getSchemaBuilder()->hasColumn('announcement', 'note'))->toBeFalse();
});

it('leaves the subscription links alone while another connection has their table', function () {
    $this->site->db->table('link')->insert(['token' => 'kept', 'userid' => 1]);
    $this->other->beginTransaction();
    $this->other->table('link')->sharedLock()->pluck('id');
    [$code, $output] = $this->site->xcat('Tool', 'clearSubToken');
    $this->other->rollBack();

    expect($output)->toContain(str_replace('announcement', 'link', $this->held))->toContain('数据库没有改动')
        ->and($code)->toBe(1)
        ->and($this->site->db->table('link')->count())->toBe(1)
        ->and($this->site->xcat('Tool', 'clearSubToken')[0])->toBe(0)
        ->and($this->site->db->table('link')->count())->toBe(0);
});

it('restores nothing while another connection has a table, and leaves the site open', function () {
    preg_match('/备份完成：(.+)/', $this->site->xcat('Backup')[1], $match);
    $this->site->db->table('announcement')->insert(['content' => 'after']);
    $before = lockedSiteState($this->site->db);
    $backups = glob(BASE_PATH . '/storage/backups/*.zip');
    ($this->hold)();
    [$code, $output] = $this->site->xcatAnswering('y', 'Restore', $match[1]);
    $this->other->rollBack();

    expect($output)->toContain('恢复失败：' . $this->held)->toContain('什么都没有改')
        ->and($code)->toBe(1)
        ->and(is_file($this->note))->toBeFalse()
        ->and(glob(BASE_PATH . '/storage/backups/*.zip'))->toBe($backups)
        ->and(lockedSiteState($this->site->db))->toBe($before)
        ->and($this->site->xcatAnswering('y', 'Restore', $match[1])[0])->toBe(0)
        ->and($this->site->db->table('announcement')->pluck('content')->all())->toBe(['before']);
});

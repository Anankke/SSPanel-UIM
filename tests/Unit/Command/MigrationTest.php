<?php

declare(strict_types=1);

use App\Command\Migration;
use App\Services\DB;
use App\Services\Migrations;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Tests\Fixtures\LabDatabase;

const MIGRATION_LAB = 'sspanel_test_migration';

/**
 * The connections to the lab databases, to close before those can be dropped
 */
function &migrationLabs(): array
{
    static $labs = [];

    return $labs;
}

function migrationLab(string $suffix = ''): Connection
{
    $labs = &migrationLabs();

    return $labs[] = LabDatabase::connect(MIGRATION_LAB . $suffix);
}

function dropMigrationLabs(): void
{
    $labs = &migrationLabs();

    while ($labs !== []) {
        array_pop($labs)->disconnect();
    }

    foreach (['', '_new'] as $suffix) {
        LabDatabase::drop(MIGRATION_LAB . $suffix);
    }
}

/**
 * @return array{int, string} exit code and output
 */
function migrate(string $suffix, string ...$arguments): array
{
    $script = dirname(__DIR__, 2) . '/Fixtures/migrate.php';
    $command = [PHP_BINARY, $script, test()->root, LabDatabase::name(MIGRATION_LAB . $suffix), ...$arguments];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $output = stream_get_contents($pipes[1]);

    return [proc_close($process), $output];
}

/**
 * @return non-empty-list<string> oldest first
 */
function migrationNames(): array
{
    return array_keys((new Migrations())->files());
}

function migrationTables(): array
{
    return (require (new Migrations())->files()[migrationNames()[0]])->tables();
}

/**
 * The parts of the tables that have to be the same in a new database and in one that was brought up to date.
 */
function migrationStructure(Connection $connection): array
{
    $schema = $connection->getSchemaBuilder();
    $structure = [];

    foreach ($schema->getTableListing($schema->getCurrentSchemaListing(), false) as $table) {
        foreach ($schema->getColumns($table) as $column) {
            $column['type'] = preg_replace('/int\(\d+\)/', 'int', $column['type']);
            $structure[$table]['columns'][$column['name']] = $column;
        }

        foreach ($schema->getIndexes($table) as $index) {
            $structure[$table]['indexes'][$index['name']] = $index;
        }

        ksort($structure[$table]['columns']);
        ksort($structure[$table]['indexes']);
    }

    ksort($structure);

    return $structure;
}

function legacyMigrationLab(int $version = 2025073100): Connection
{
    $lab = migrationLab();
    $lab->unprepared(file_get_contents(dirname(__DIR__, 2) . '/Fixtures/legacy-26.3.1.sql'));
    $lab->table('config')->insert([
        ['item' => 'appName', 'value' => 'kept', 'type' => 'string'],
        ['item' => 'db_version', 'value' => (string) $version, 'type' => 'int'],
    ]);

    return $lab;
}

beforeEach(function () {
    DB::init();
    dropMigrationLabs();

    // Without the local/ that a site may have in its copy of the panel.
    $this->root = sys_get_temp_dir() . '/' . MIGRATION_LAB . '_' . bin2hex(random_bytes(6));
    mkdir($this->root . '/local/migrations', recursive: true);

    foreach (['config', 'db', 'vendor'] as $name) {
        symlink(BASE_PATH . '/' . $name, $this->root . '/' . $name);
    }

    foreach (['', '_new'] as $suffix) {
        LabDatabase::create(MIGRATION_LAB . $suffix);
    }
});

afterEach(function () {
    dropMigrationLabs();
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('builds a new database once', function () {
    [$code, $output] = migrate('', 'new');

    expect($output)->toContain(count(migrationNames()) . ' file(s) processed.')
        ->and($code)->toBe(Migration::EXIT_OK)
        ->and(migrationLab()->table(Migrations::TABLE)->orderBy('id')->pluck('migration')->all())->toBe(migrationNames())
        ->and(migrate('', 'new')[0])->toBe(Migration::EXIT_USAGE)
        ->and(migrate('', 'latest'))->toBe([
            Migration::EXIT_OK,
            'Migration completed. 0 file(s) processed.' . PHP_EOL
                . 'Current database version: ' . (new Migrations())->version() . PHP_EOL,
        ]);
});

describe('the keys of .config.php', function () {
    beforeEach(function () {
        unlink($this->root . '/config');
        mkdir($this->root . '/config');
        symlink(BASE_PATH . '/config/settings.json', $this->root . '/config/settings.json');
        $this->config = $this->root . '/config/.config.php';
        $this->write = fn (string $keys): int|false => file_put_contents(
            $this->config,
            '<?php $_ENV = ' . var_export($_ENV, true) . ';' . PHP_EOL . $keys
        );
        $this->read = function (): array {
            preg_match_all('/^\$_ENV\[\'(\w+)\'\] = \'(.*)\'; \/\/ kept$/m', file_get_contents($this->config), $matches);

            return array_combine($matches[1], $matches[2]);
        };
    });

    it('are random in a new site, and stay as they are from then on', function () {
        ($this->write)("\$_ENV['key'] = 'ChangeMe'; // kept\n\$_ENV['muKey'] = 'ChangeMe'; // kept\n");
        [$code, $output] = migrate('', 'new');
        $keys = ($this->read)();
        migrate('_new', 'new');

        expect($code)->toBe(Migration::EXIT_OK)
            ->and(array_keys($keys))->toBe(['key', 'muKey'])
            ->and($keys['key'])->toMatch('/^[0-9a-f]{64}$/')->not->toBe($keys['muKey'])
            ->and($keys['muKey'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($output)->not->toContain($keys['key'])->not->toContain($keys['muKey'])
            ->and(($this->read)())->toBe($keys);
    });

    it('stay as they are where they were set, and in a site that is in use', function () {
        ($this->write)("\$_ENV['key'] = 'mine'; // kept\n\$_ENV['muKey'] = 'ChangeMe'; // kept\n");
        migrate('', 'new');
        $keys = ($this->read)();
        ($this->write)("\$_ENV['key'] = 'ChangeMe'; // kept\n\$_ENV['muKey'] = 'ChangeMe'; // kept\n");
        [$new] = migrate('', 'new');
        [$latest] = migrate('', 'latest');

        expect($keys['key'])->toBe('mine')
            ->and($keys['muKey'])->toMatch('/^[0-9a-f]{64}$/')
            ->and([$new, $latest])->toBe([Migration::EXIT_USAGE, Migration::EXIT_OK])
            ->and(($this->read)())->toBe(['key' => 'ChangeMe', 'muKey' => 'ChangeMe']);
    });

    it('stop the installation when they cannot be written', function () {
        ($this->write)("\$_ENV['key'] = 'Change' . 'Me';\n");
        $before = file_get_contents($this->config);
        [$code, $output] = migrate('', 'new');

        expect($output)->toContain('config/.config.php still says ChangeMe for key')
            ->and($code)->toBe(Migration::EXIT_USAGE)
            ->and(file_get_contents($this->config))->toBe($before)
            ->and(migrationStructure(migrationLab()))->toBe([]);
    });
});

it('gives every table the columns and indexes of the baseline', function () {
    expect(migrate('', 'new')[0])->toBe(Migration::EXIT_OK);
    $lab = migrationLab();
    $structure = migrationStructure($lab);

    foreach (migrationTables() as $name => $define) {
        $wanted = new Blueprint($lab, $name, $define);
        $nullable = [];
        $indexes = [];

        foreach ($wanted->getColumns() as $column) {
            $nullable[$column->name] = (bool) $column->nullable;
        }

        foreach ($wanted->getCommands() as $command) {
            if (in_array($command->name, ['index', 'unique'], true)) {
                $indexes[$command->index] = [$command->columns, $command->name === 'unique'];
            }
        }

        if ($name === 'node_credential') {
            unset($indexes['node_credential_verifier_unique']);
            $indexes['node_credential_verifier_node_id_unique'] = [['verifier', 'node_id'], true];
        }

        if ($name === 'user_invite_code') {
            unset($indexes['user_invite_code_user_id_unique']);
            $indexes['user_invite_code_user_id_index'] = [['user_id'], false];
        }

        ksort($nullable);
        ksort($indexes);
        // Later migrations add to these.
        $columns = array_intersect_key($structure[$name]['columns'], $nullable);
        $secondary = array_intersect_key($structure[$name]['indexes'], $indexes);

        expect(array_map(static fn (array $column): bool => $column['nullable'], $columns))->toBe($nullable)
            ->and(array_map(static fn (array $index): array => [$index['columns'], $index['unique']], $secondary))
            ->toBe($indexes);
    }
});

it('leaves the database alone when it cannot tell what to do', function (array $arguments, string $message) {
    [$code, $output] = migrate('', ...$arguments);

    expect($output)->toContain($message)
        ->and($code)->toBe(Migration::EXIT_USAGE)
        ->and(migrationStructure(migrationLab()))->toBe([]);
})->with([
    'no argument' => [[], 'php xcat Migration'],
    'not a version' => [['newest'], 'Illegal version argument.'],
    'no such version' => [['2025073100'], 'Unknown migration version 2025073100.'],
    'an empty database' => [['latest'], 'The database is empty.'],
]);

it('does not take tables of something else for its own', function () {
    migrationLab()->getSchemaBuilder()->create('posts', static fn (Blueprint $table) => $table->id());
    [$code, $output] = migrate('', 'latest');

    expect($output)->toContain('no migration of this program has completed')
        ->and($code)->toBe(Migration::EXIT_USAGE)
        ->and(array_keys(migrationStructure(migrationLab())))->toBe(['posts']);
});

it('waits for no other migration for long, and goes on right after one that was killed', function () {
    migrate('', 'new');
    file_put_contents($this->root . '/local/migrations/2020010100_slow.php', <<<'PHP'
    <?php

    return new class() extends Illuminate\Database\Migrations\Migration {
        public function up(): void
        {
            touch(BASE_PATH . '/running');

            while (is_file(BASE_PATH . '/wait')) {
                usleep(20000);
                clearstatcache();
            }
        }
    };
    PHP);
    touch($this->root . '/wait');
    $script = dirname(__DIR__, 2) . '/Fixtures/migrate.php';
    $output = ['file', '/dev/null', 'w'];
    $first = proc_open(
        [PHP_BINARY, $script, $this->root, LabDatabase::name(MIGRATION_LAB), 'latest'],
        [1 => $output, 2 => $output],
        $pipes
    );

    for ($i = 0; ! is_file($this->root . '/running') && $i < 500; $i++) {
        usleep(20000);
        clearstatcache();
    }

    putenv('LOCK_WAIT_SECONDS=1');
    [$code, $message] = migrate('', 'latest');
    putenv('LOCK_WAIT_SECONDS');
    proc_terminate($first, 9);
    proc_close($first);
    unlink($this->root . '/wait');

    expect($message)->toContain('Another migration is running')
        ->and($code)->toBe(Migration::EXIT_LOCKED)
        ->and((new ReflectionProperty(Migration::class, 'lock_wait_seconds'))->getValue())->toBe(10)
        ->and(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);
});

it('tells bans by the audit from the others', function () {
    unlink($this->root . '/db');
    mkdir($this->root . '/db/migrations', recursive: true);
    $later = (new Migrations())->files();

    // As the migrations before this one left the database.
    while (! str_ends_with((string) array_key_first($later), '_add_user_standing')) {
        $path = array_shift($later);
        symlink($path, $this->root . '/db/migrations/' . basename($path));
    }

    expect(migrate('', 'new')[0])->toBe(Migration::EXIT_OK);
    $lab = migrationLab();
    $add = static fn (int $is_banned, string $reason): int => $lab->table('user')->insertGetId([
        'email' => bin2hex(random_bytes(8)),
        'pass' => '',
        'passwd' => bin2hex(random_bytes(8)),
        'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(),
        'api_token' => bin2hex(random_bytes(8)),
        'port' => 1,
        'remark' => '',
        'is_banned' => $is_banned,
        'banned_reason' => $reason,
    ]);
    $ids = [
        'free' => $add(0, 'warned'),
        'manual' => $add(1, 'spam'),
        'no reason' => $add(1, ''),
        'audit' => $add(1, 'DetectBan'),
        'audit without a record' => $add(1, 'DetectBan'),
        'lifted by hand' => $add(0, 'DetectBan'),
    ];
    $lab->table('detect_ban_log')->insert([
        ['user_id' => $ids['audit'], 'end_time' => 1900000000, 'ban_time' => 60],
        ['user_id' => $ids['audit'], 'end_time' => 1800000000, 'ban_time' => 30],
        ['user_id' => $ids['manual'], 'end_time' => 1900000000, 'ban_time' => 60],
    ]);
    $now = time();

    foreach ($later as $path) {
        symlink($path, $this->root . '/db/migrations/' . basename($path));
    }

    expect(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);
    $of = static fn (string $who): array => array_values((array) $lab->table('user')->where('id', $ids[$who])
        ->select(['account_standing', 'detect_ban_until', 'is_banned', 'banned_reason'])->first());

    expect($of('free'))->toBe(['active', 0, 0, 'warned'])
        ->and($of('manual'))->toBe(['banned_manual', 0, 1, 'spam'])
        ->and($of('no reason'))->toBe(['banned_manual', 0, 1, ''])
        ->and($of('audit'))->toBe(['banned_detect', 1800001800, 1, 'DetectBan'])
        ->and($of('audit without a record')[0])->toBe('banned_detect')
        ->and($of('audit without a record')[1] - $now)->toBeBetween(0, 60)
        ->and($of('lifted by hand'))->toBe(['active', 0, 0, '']);
});

describe('migrations of the site', function () {
    beforeEach(function () {
        $this->write = function (string $name, string $statement): void {
            file_put_contents("{$this->root}/local/migrations/{$name}.php", <<<PHP
            <?php

            return new class() extends Illuminate\Database\Migrations\Migration {
                public function up(): void
                {
                    {$statement}
                }
            };
            PHP);
        };
        $this->table = static fn (string $name): string => "App\\Services\\DB::schema()->create('{$name}', "
            . 'static fn (Illuminate\Database\Schema\Blueprint $table) => $table->id());';
    });

    it('run after the others, up to the first that fails', function () {
        ($this->write)('2020010100_first', ($this->table)('site_first'));
        ($this->write)('2020010200_second', "throw new RuntimeException('no luck');");
        ($this->write)('2020010300_third', ($this->table)('site_third'));

        [$code, $output] = migrate('', 'new');
        $tables = array_keys(migrationStructure(migrationLab()));

        expect($output)->toContain('Migration 2020010200_second failed: RuntimeException: no luck')
            ->toContain('at local/migrations/2020010200_second.php:')
            ->and($code)->toBe(Migration::EXIT_FAILED)
            ->and($tables)->toContain('site_first')->not->toContain('site_third')
            ->and(migrationLab()->table(Migrations::TABLE)->orderBy('id')->pluck('migration')->all())
            ->toBe([...migrationNames(), '2020010100_first']);

        ($this->write)('2020010200_second', ($this->table)('site_second'));

        expect(migrate('', 'latest')[1])->toContain('2 file(s) processed.')
            ->toContain('Current database version: ' . (new Migrations())->version());
    });
});

describe('a database of an earlier release', function () {
    beforeEach(function () {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Earlier releases only ran on MariaDB.');
        }
    });

    it('gets the tables of a new one', function () {
        // As left by an upgrade that unpacks the new release over the old one.
        unlink($this->root . '/db');
        mkdir($this->root . '/db');
        exec('cp -R ' . escapeshellarg(BASE_PATH . '/db/migrations') . ' ' . escapeshellarg($this->root . '/db/'));
        touch($this->root . '/db/migrations/2025073100-refactor_mfa.php');
        legacyMigrationLab();

        [$code, $output] = migrate('', 'latest');
        migrate('_new', 'new');

        expect($output)->toContain('db_version 2025073100')
            ->and($code)->toBe(Migration::EXIT_OK)
            ->and(migrationStructure(migrationLab()))->toBe(migrationStructure(migrationLab('_new')))
            ->and(migrationLab()->table(Migrations::TABLE)->orderBy('id')->pluck('migration')->all())->toBe(migrationNames())
            ->and(migrationLab()->table('config')->pluck('value', 'item')->all())->toBe(['appName' => 'kept'])
            ->and(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);
    });

    it('has update.sh close the site first, and put everything back when it fails', function () {
        mkdir($this->root . '/.git');
        // What restores the backup needs the lock, so another migration has to get as far as this one.
        $again = implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/migrate.php', $this->root, LabDatabase::name(MIGRATION_LAB), 'latest',
        ]));
        file_put_contents($this->root . '/update.sh', <<<SH
        cd "$(dirname "$0")"
        echo "\$2" >> calls
        [ "\$2" != restore ] || { SSPANEL_MAINTENANCE=key {$again} > /dev/null; echo "exit \$?" >> calls; }
        SH);
        $calls = fn (): string => file_get_contents($this->root . '/calls');
        $lab = legacyMigrationLab();
        $lab->getSchemaBuilder()->table('user', static fn (Blueprint $table) => $table->string('locale', 64)->change());
        $lab->table('user')->insert(
            ['email' => 'a@example.com', 'pass' => '', 'passwd' => '', 'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(), 'port' => 1,
                'locale' => str_repeat('l', 40)]
        );

        expect(migrate('', 'latest')[0])->toBe(Migration::EXIT_USAGE)->and($calls())->toBe("close\nrestore\nexit 1\n");

        $lab->table('user')->update(['locale' => 'zh-CN']);

        expect(migrate('', '2025073100')[0])->toBe(Migration::EXIT_OK)
            ->and((new Migrations())->version())->toBe((int) migrationLab()->table(Migrations::TABLE)->max('migration'))
            ->and($calls())->toBe("close\nrestore\nexit 1\nclose\ndone\n");
    });

    it('keeps its rows', function () {
        $lab = legacyMigrationLab();
        $rows = [
            'announcement' => ['id' => 3, 'content' => '公告', 'date' => '2026-01-02 03:04:05'],
            'gift_card' => ['id' => 7, 'card' => 'card-7', 'use_time' => 4294967295],
            'hourly_usage' => ['id' => 5, 'user_id' => 2, 'date' => '2026-01-02', 'usage' => '{"0":1,  "23":2}'],
            'node' => ['id' => 9, 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1', 'node_speedlimit' => 65535,
                'custom_config' => '{"zeta":1,  "a":"/"}', 'password' => 'n', 'traffic_rate' => '1.50'],
            'online_log' => ['id' => 4, 'user_id' => 2, 'ip' => '::ffff:192.0.2.1', 'node_id' => 9,
                'first_time' => 1700000000, 'last_time' => 1700000001],
            'order' => ['id' => 11, 'product_content' => '{"a":  1}', 'price' => '19.99', 'status' => 'activated',
                'coupon' => 'spring'],
            'subscribe_log' => ['id' => 1, 'request_user_agent' => str_repeat('u', 1024)],
            'syslog' => ['id' => 1, 'message' => str_repeat('志', 1024), 'level' => 250, 'context' => '[]'],
            'user' => ['id' => 21, 'email' => 'user@example.com', 'pass' => 'P', 'passwd' => 'Pw', 'port' => 60000,
                'uuid' => '0b4b1f0e-6a4f-4c5d-9d55-2f5f8a1c0f11', 'u' => 2 ** 53, 'money' => '-0.50', 'remark' => '备注',
                'class_expire' => '2030-01-02 03:04:05', 'last_check_in_time' => null],
            'user_coupon' => ['id' => 6, 'code' => 'spring'],
            'user_invite_code' => ['id' => 2, 'code' => 'abcdef0123', 'user_id' => 21],
        ];

        foreach ($rows as $table => $row) {
            $lab->table($table)->insert($row);
        }

        $lab->table('user')->update(['email' => 'User@Example.com', 'uuid' => '0B4B1F0E-6A4F-4C5D-9D55-2F5F8A1C0F11']);
        $lab->table('user_invite_code')->update(['code' => 'ABCDEF0123']);
        $lab->table('user_coupon')->update(['code' => 'Spring']);
        $lab->table('order')->update(['coupon' => 'SPRING']);
        $lab->table('gift_card')->update(['card' => 'Card-7']);

        expect(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);

        foreach ($rows as $table => $row) {
            expect(array_intersect_key((array) migrationLab()->table($table)->sole(), $row))->toEqual($row);
        }

        $id = migrationLab()->table('user')->insertGetId([
            'email' => 'next@example.com', 'pass' => '', 'passwd' => '', 'uuid' => '', 'port' => 1, 'remark' => '',
            'api_token' => 'next',
        ]);

        expect($id)->toBe(22);
    });

    it('may already have what later migrations added, and keeps what the site added', function () {
        $schema = legacyMigrationLab(2026122500)->getSchemaBuilder();
        $schema->create('node_traffic_report', migrationTables()['node_traffic_report']);
        $schema->table('user', static function (Blueprint $table): void {
            $table->string('site_note')->default('mine');
            $table->index('reg_date', 'site_index');
        });

        expect(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);
        $user = migrationStructure(migrationLab())['user'];

        expect($user['columns'])->toHaveKey('site_note')->and($user['indexes'])->toHaveKey('site_index');
    });

    it('goes on where a failed run stopped, without cutting a value', function () {
        $lab = legacyMigrationLab();
        $lab->getSchemaBuilder()->table('user', static fn (Blueprint $table) => $table->string('locale', 64)->change());
        $lab->table('user')->insert(
            ['email' => 'a@example.com', 'pass' => '', 'passwd' => '', 'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(), 'port' => 1,
                'locale' => str_repeat('l', 40)]
        );

        [$code, $output] = migrate('', 'latest');

        expect($output)->toContain('Data too long')
            ->and($code)->toBe(Migration::EXIT_FAILED)
            ->and(migrationLab()->table('config')->where('item', 'db_version')->value('value'))->toBe('2025073100');

        $lab->table('user')->update(['locale' => 'zh-CN']);

        expect(migrate('', 'latest')[0])->toBe(Migration::EXIT_OK);
    });

    it('has to be of 26.2 or later', function () {
        legacyMigrationLab(2024061600);
        [$code, $output] = migrate('', 'latest');

        expect($output)->toContain('Upgrade to 26.3.1 first')
            ->and($code)->toBe(Migration::EXIT_USAGE)
            ->and(migrationLab()->getSchemaBuilder()->hasTable('migration_locks'))->toBeFalse();
    });
});

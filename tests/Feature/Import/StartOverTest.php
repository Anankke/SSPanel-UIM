<?php

declare(strict_types=1);

use App\Services\DB;
use App\Services\Import\ClosedSite;
use Tests\Fixtures\OldV2board;
use Tests\Fixtures\Site;

const OLD_ACCOUNT = ['password' => 'x', 'balance' => 100, 'commission_balance' => 0, 'u' => 1, 'd' => 2, 'transfer_enable' => 3, 'banned' => 0, 'is_admin' => 0,
    'is_staff' => 0, 'created_at' => 1700000000];
const NO_WAIT = "if (PHP_SAPI === 'cli') (new ReflectionProperty(" . ClosedSite::class . "::class, 'requests_take'))->setValue(null, 0);";

beforeEach(function () {
    $this->site = null;
    $clients = ['mariadb' => 'mariadb-dump', 'mysql' => 'mysqldump', 'pgsql' => 'pg_dump'];
    $client = $clients[DB::getConfig()['driver']] ?? null;

    if ($client !== null && trim((string) shell_exec('command -v ' . $client)) === '') {
        $this->markTestSkipped('There is no ' . $client . ' to back up with.');
    }

    $this->file = BASE_PATH . '/storage/maintenance';
    $this->site = new Site();
    $this->config = $this->site->path . '/config/.config.php';
    file_put_contents($this->config, NO_WAIT, FILE_APPEND);
    $this->directory = $this->site->path . '/old';
    mkdir($this->directory);
    file_put_contents($this->directory . '/.env', "DB_CONNECTION=sqlite\nDB_DATABASE=old.sqlite\n");
    file_put_contents($this->directory . '/v2board.php', "<?php return ['server_token' => 'old-token', 'app_url' => 'https://old.example.com'];");
    $this->old = new OldV2board(file: $this->directory . '/old.sqlite');

    foreach (['A', 'B'] as $name) {
        $this->old->add('v2_user', ['email' => $name . '@old.example.com', 'uuid' => \Ramsey\Uuid\Uuid::uuid4()->toString(), 'token' => 'token' . $name] + OLD_ACCOUNT);
    }

    $this->import = fn (string $answer = ''): array => $this->site->xcatAnswering($answer, 'V2board', 'import', $this->directory);
    $this->state = fn (): array => [
        $this->site->db->table('user')->orderBy('id')->pluck('email')->all(),
        $this->site->db->table('user_money_log')->count(),
        $this->site->db->table('config')->where('item', 'appName')->value('value'),
        file_get_contents($this->config),
        is_file($this->file),
    ];
    $this->backups = static fn (): array => glob(BASE_PATH . '/storage/backups/*.zip');
    $this->kept = ($this->backups)();
});

afterEach(function () {
    if ($this->site === null) {
        return;
    }

    foreach ([...array_diff(($this->backups)(), $this->kept), ...glob($this->file)] as $file) {
        unlink($file);
    }

    $this->site->remove();
});

it('fills a database without a table, and starts over only when told to', function () {
    $config = file_get_contents($this->config);
    file_put_contents($this->config, str_replace(NO_WAIT, '', $config));
    $start = hrtime(true);
    [$code, $output] = ($this->import)();
    expect($output)->toContain('用户：2')->and($code)->toBe(0)->and(is_file($this->file))->toBeFalse()
        ->and((hrtime(true) - $start) / 1e9)->toBeGreaterThan(5.0);
    file_put_contents($this->config, $config);

    $this->site->db->table('config')->where('item', 'appName')->update(['value' => 'Mine']);
    $before = ($this->state)();
    $this->old->add('v2_user', ['email' => 'c@old.example.com', 'uuid' => 'c', 'token' => 'tokenC'] + OLD_ACCOUNT);

    foreach (['n', 'Y', ''] as $answer) {
        [$code, $output] = ($this->import)($answer);
        expect($output)->toContain('没有查到搬进来以后新站自己的付款')->toContain('没有动新站的库')
            ->and($code)->toBe(1)
            ->and(($this->state)())->toBe($before);
    }

    $this->site->db->table('user_money_log')->insert(['user_id' => 1, 'before' => 1, 'after' => 2, 'amount' => 1, 'remark' => '', 'create_time' => time() + 5]);
    [$code, $output] = ($this->import)('y');

    expect($output)->toContain('付过款的账单 0 张、余额变动 1 笔、新注册的用户 0 个')->toContain('已备份：')->toContain('用户：3')
        ->and($code)->toBe(0)
        ->and(($this->state)()[0])->toBe(['a@old.example.com', 'b@old.example.com', 'c@old.example.com'])
        ->and(($this->state)()[2])->toBe('V2Board')
        ->and(is_file($this->file))->toBeFalse()
        ->and($this->site->request('GET', '/tos')->getStatusCode())->toBe(200);
});

it('fills a database also where the functions of pcntl are turned off', function () {
    exec('cd ' . escapeshellarg($this->site->path) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d disable_functions=pcntl_signal,pcntl_signal_dispatch,pcntl_async_signals xcat V2board import '
        . escapeshellarg($this->directory) . ' 2>&1', $output, $code);

    expect(implode(PHP_EOL, $output))->toContain('用户：2')->and($code)->toBe(0)->and(is_file($this->file))->toBeFalse();
});

it('changes nothing when the old site cannot be brought over, and says why', function () {
    ($this->import)();
    $before = ($this->state)();
    $this->old->add('v2_order', ['status' => 1, 'plan_id' => 9, 'period' => 'month_price', 'trade_no' => 'stuck']);
    [$code, $output] = ($this->import)('y');

    expect($output)->toContain('stuck')->not->toContain('清空')->and($code)->toBe(1)->and(($this->state)())->toBe($before);
});

it('leaves data that did not come from an import alone', function () {
    ($this->import)();
    $this->site->db->table('config')->where('item', 'v2board_import')->delete();
    $before = [($this->state)(), $this->site->db->table('config')->count()];
    [$code, $output] = ($this->import)('y');

    expect($output)->toContain('认不出是 V2board import 搬进来的')->and($code)->toBe(1)
        ->and([($this->state)(), $this->site->db->table('config')->count()])->toBe($before);
});

it('changes nothing while another connection has a table, and starts over once that is gone', function () {
    ($this->import)();
    file_put_contents($this->site->path . '/config/.config.php', PHP_EOL . 'App\Services\TableLocks::$seconds = 1;', FILE_APPEND);
    $before = ($this->state)();
    $backups = ($this->backups)();
    $this->old->add('v2_user', ['email' => 'c@old.example.com', 'uuid' => 'c', 'token' => 'tokenC'] + OLD_ACCOUNT);
    $manager = new DB();
    $manager->addConnection($this->site->db->getConfig());
    $other = $manager->getConnection();
    $other->beginTransaction();
    $other->table('user')->sharedLock()->pluck('id');
    [$code, $output] = ($this->import)('y');
    $status = $this->site->request('GET', '/tos')->getStatusCode();
    $other->rollBack();
    $other->disconnect();

    expect($output)->toContain($other->getDriverName() === 'sqlite' ? '等不到数据库的锁' : '等不到表 user 的锁')->toContain('没有动新站的库')
        ->and([$code, $status])->toBe([1, 200])
        ->and(($this->state)())->toBe($before)
        ->and(($this->backups)())->toBe($backups);

    [$code, $output] = ($this->import)('y');

    expect($output)->toContain('用户：3')->and($code)->toBe(0)->and(is_file($this->file))->toBeFalse();
});

it('asks again when a payment comes in while it waits for the tables', function () {
    ($this->import)();
    $backups = ($this->backups)();
    $manager = new DB();
    $manager->addConnection($this->site->db->getConfig());
    $other = $manager->getConnection();
    $count = $other->table('user_money_log')->count();
    $process = proc_open([PHP_BINARY, 'xcat', 'V2board', 'import', $this->directory], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $this->site->path);
    $output = '';

    while (! str_contains($output, '(y/N)') && ! feof($pipes[1])) {
        $output .= fread($pipes[1], 8192);
    }

    $other->beginTransaction();
    $other->table('user_money_log')->insert(['user_id' => 1, 'before' => 1, 'after' => 2, 'amount' => 1, 'remark' => '', 'create_time' => time() + 5]);
    fwrite($pipes[0], "y\n");
    fclose($pipes[0]);
    sleep(3);
    $other->commit();
    $other->disconnect();
    $output .= stream_get_contents($pipes[1]);

    expect($output)->toContain('没有查到搬进来以后新站自己的付款')->toContain('没有动新站的库。请重新跑一次')->not->toContain('已备份')->and(proc_close($process))->toBe(1)
        ->and($this->site->db->table('user_money_log')->count())->toBe($count + 1)
        ->and(is_file($this->file))->toBeFalse()
        ->and(($this->backups)())->toBe($backups);
});

it('puts everything back when it fails after the database was emptied', function () {
    ($this->import)();
    $before = ($this->state)();
    // The new site stores addresses in small letters, and each only once.
    $this->old->add('v2_user', ['email' => 'a@OLD.example.com', 'uuid' => 'c', 'token' => 'tokenC'] + OLD_ACCOUNT);
    [$code, $output] = ($this->import)('y');

    expect($output)->toContain('已备份：')->toContain('新站已经还原成搬之前的样子')
        ->and($code)->toBe(1)
        ->and(($this->state)())->toBe($before);
});

it('tells how to go back after it was killed halfway', function () {
    ($this->import)();
    $before = ($this->state)();
    [, $output] = $this->site->xcat('Backup');
    $backup = 'storage/backups/' . basename(array_values(array_diff(($this->backups)(), $this->kept))[0]);
    file_put_contents($this->file, "key\nimport\n\n{$backup}\n2026-12-26 12:00:00 V2board import 关上了网站\n请先用备份还原：php xcat Restore {$backup}\n");
    $this->site->db->getSchemaBuilder()->drop('user');

    expect($this->site->request('GET', '/tos')->getStatusCode())->toBe(503)
        ->and(($this->import)('y'))->toBe([1, '上一次重新搬断在半路。新站的库已经清空，请先用备份还原：php xcat Restore ' . $backup . '。还原以后网站会自己打开，再重新搬'])
        ->and($this->site->xcat('Tool', 'resetTodayBandwidth')[1])->toContain('php xcat Restore ' . $backup);

    [$code, $output] = $this->site->xcatAnswering('y', 'Restore', $backup);

    expect($output)->toContain('恢复完成')->and($code)->toBe(0)
        ->and(($this->state)())->toBe($before);
});

it('goes on by itself after it was killed while it made the tables', function (string $prefix) {
    file_put_contents($this->config, preg_replace("/'db_prefix' => '.*'/", "'db_prefix' => '" . $prefix . "'", file_get_contents($this->config)));
    $this->site->db->getSchemaBuilder()->create($prefix . 'user', static fn ($table) => $table->bigIncrements('id'));
    $this->site->db->getSchemaBuilder()->create($prefix . 'migrations', static fn ($table) => $table->string('migration'));
    $this->site->db->table($prefix . 'migrations')->insert(['migration' => '2026122600']);
    file_put_contents($this->file, "key\nimport\n\n\n2026-12-26 12:00:00 V2board import 关上了网站\n重新跑一次它就行\n");
    $compared = $this->site->xcat('V2board', 'compare', $this->directory, 'http://127.0.0.1:1', 'http://127.0.0.1:1');

    expect($compared)->toBe([1, '上一次搬断在建表的半路，请先重新跑一次 import'])
        ->and($this->site->db->getSchemaBuilder()->hasTable($prefix . 'user'))->toBeTrue();

    [$code, $output] = ($this->import)();

    expect($output)->toContain('用户：2')->and($code)->toBe(0)->and(is_file($this->file))->toBeFalse()
        ->and($this->site->db->table($prefix . 'user')->count())->toBe(2);
})->with(['', 'ss_']);

it('keeps a site that somebody has put into the database since', function (bool $is_imported) {
    $is_imported ? ($this->import)() : $this->site->install();
    $this->site->db->table('user')->insert(['email' => 'mine@new.example.com', 'pass' => '', 'passwd' => 'mine', 'uuid' => 'mine', 'port' => 1, 'remark' => '', 'api_token' => 'mine']);
    $before = [...($this->state)(), 'closed' => false];
    file_put_contents($this->file, "key\nimport\n\n\n2026-12-26 12:00:00 V2board import 关上了网站\n重新跑一次它就行\n");
    $compared = $this->site->xcat('V2board', 'compare', $this->directory, 'http://127.0.0.1:1', 'http://127.0.0.1:1');
    [$code, $output] = ($this->import)();

    expect($compared[0])->toBe(1)
        ->and($output)->toContain($is_imported ? '新注册的用户 1 个' : '认不出是 V2board import 搬进来的')
        ->and($code)->toBe(1)
        ->and([...($this->state)(), 'closed' => is_file($this->file)])->toBe($before);
})->with([false, true]);

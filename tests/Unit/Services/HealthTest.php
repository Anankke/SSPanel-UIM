<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\DroppedEmail;
use App\Models\EmailQueue;
use App\Models\ScheduledJob;
use App\Services\DB;
use App\Services\Health;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->env = $_ENV;
});

afterEach(function () {
    $_ENV = $this->env;
    DB::connection()->rollBack();
});

it('tells a stopped cron from a job that never succeeds', function (int $started, int $succeeded, string $error, string $status, string $text) {
    ScheduledJob::query()->delete();
    ScheduledJob::query()->create([
        'name' => 'email_queue',
        'started_at_s' => $started === 0 ? 0 : time() - $started,
        'succeeded_at_s' => time() - $succeeded,
        'error' => $error,
    ]);

    expect(Health::cron()['status'])->toBe($status)
        ->and(Health::cron()['text'])->toContain($text)
        ->and(in_array('cron', Health::failures()))->toBe($status === 'error');
})->with([
    'never ran' => [0, 0, '', 'error', '还没有运行过'],
    'runs' => [200, 190, '', 'ok', '上次运行于'],
    'long daily job' => [600, 86400, '', 'ok', '上次运行于'],
    'stopped' => [1000, 990, '', 'error', '已停止'],
    'fails for a moment' => [200, 700, 'no room', 'ok', '上次运行于'],
    'keeps failing' => [200, 2000, 'no room', 'error', '起没有跑成过：no room'],
]);

it('waits for the first cron run after an installation or an upgrade', function (?int $ran, int $deployed, string $status, string $text) {
    ScheduledJob::query()->delete();
    Health::deployed();
    ScheduledJob::query()->update(['succeeded_at_s' => time() - $deployed]);

    if ($ran !== null) {
        ScheduledJob::query()->create(['name' => 'email_queue', 'started_at_s' => time() - $ran, 'succeeded_at_s' => time() - $ran]);
    }

    expect(Health::cron()['status'])->toBe($status)
        ->and(Health::cron()['text'])->toContain($text)
        ->and(in_array('cron', Health::failures()))->toBe($status === 'error')
        ->and(Health::dailyJob()['status'])->toBe('ok');
})->with([
    'installed' => [null, 60, 'ok', '在等第一轮'],
    'installed without a crontab' => [null, 1000, 'error', '还没有运行过'],
    'upgraded after a long stop' => [7200, 60, 'ok', '在等第一轮'],
    'upgraded, then no run' => [7200, 1000, 'error', '已停止'],
    'first round is on' => [30, 60, 'ok', '上次运行于'],
]);

it('does not ask for a crontab in Docker', function (int $ran, int $deployed, string $text) {
    ScheduledJob::query()->delete();
    Health::deployed();
    ScheduledJob::query()->update(['succeeded_at_s' => time() - $deployed]);
    ScheduledJob::query()->create(['name' => 'email_queue', 'started_at_s' => $ran, 'succeeded_at_s' => $ran]);
    putenv('SSPANEL_BASE_URL=https://panel.example.com');

    try {
        expect(Health::cron()['text'])->toContain($text)->not->toContain('crontab');
    } finally {
        putenv('SSPANEL_BASE_URL');
    }
})->with([
    'installed' => [0, 60, '在等第一轮，最多五分钟'],
    'never ran' => [0, 1000, 'docker compose ps'],
    'stopped' => [1000, 2000, 'docker compose ps'],
]);

it('reports a job that was cut off', function () {
    ScheduledJob::query()->delete();
    ScheduledJob::query()->create(['name' => 'clean_db', 'started_at_s' => time() - 2000, 'succeeded_at_s' => time() - 86400]);
    ScheduledJob::query()->create(['name' => 'email_queue', 'started_at_s' => time(), 'succeeded_at_s' => time()]);

    expect(Health::cron()['status'])->toBe('error')
        ->and(Health::cron()['text'])->toStartWith('任务 clean_db 从 ')->toEndWith('中途断了');
});

it('says when the daily jobs ran', function (int $started, int $entered, string $status) {
    ScheduledJob::query()->updateOrCreate(
        ['name' => 'today_bandwidth_reset'],
        ['started_at_s' => $started, 'succeeded_at_s' => time() - $entered]
    );

    expect(Health::dailyJob()['status'])->toBe($status);
})->with([[0, 0, 'ok'], [0, 90000, 'warning'], [1700000000, 0, 'ok']]);

it('reports mail as down only when nothing got through for a while', function () {
    (new EmailQueue())->query()->delete();
    Health::mailFailed();
    Health::mailFailed();
    Health::mailFailed();
    expect(Health::mail()['status'])->toBe('ok');

    Config::set('mail_failing_since', time() - 700);
    expect(Health::mail()['status'])->toBe('error')
        ->and(Health::mail()['text'])->toContain('连续 3 次')
        ->and(Health::failures())->not->toContain('mail');

    Health::mailSent();
    expect(Health::mail()['status'])->toBe('ok');
});

it('warns about mail that waits in the queue', function () {
    (new EmailQueue())->query()->delete();
    (new EmailQueue())->add('a@example.com', 'subject', 'warn.tpl', []);
    expect(Health::mail())->toBe(['status' => 'ok', 'text' => '队列里有 1 封']);

    (new EmailQueue())->query()->update(['time' => time() - 3600]);
    expect(Health::mail()['status'])->toBe('warning');
});

it('says how many mails were dropped in a week, by reason', function () {
    DroppedEmail::query()->delete();
    expect(Health::checks())->not->toHaveKey('丢弃的邮件');

    foreach ([['a.com', 'refused', 2, 60], ['b.com', 'refused', 7, 90000], ['a.com', 'full', 1, 60], ['a.com', 'x', 1, 60], ['a.com', 'y', 1, 60], ['a.com', 'old', 50, 700000]] as [$domain, $reason, $count, $ago]) {
        DroppedEmail::query()->insert(['domain' => $domain, 'reason' => $reason, 'count' => $count, 'time' => time() - $ago]);
    }

    $check = Health::checks()['丢弃的邮件'];

    expect($check['status'])->toBe('warning')
        ->and($check['text'])->toStartWith('最近 7 天有 12 封')
        ->toContain('9 封因为「refused」，发往 b.com、a.com；')
        ->toEndWith('；其他原因 1 封')
        ->not->toContain('old');

    DroppedEmail::forgetOld();
    expect((int) DroppedEmail::query()->sum('count'))->toBe(12);
});

it('alerts the admins over IM once per incident', function () {
    DB::connection()->rollBack();
    exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../../Fixtures/health-alerts.php'), $output);
    DB::connection()->beginTransaction();
    $sent = json_decode(implode('', $output), true);

    expect($sent)->toHaveCount(8)
        ->and($sent['first round ever'])->toBe([])
        ->and($sent['healthy'])->toBe([])
        ->and($sent['a job fails for a moment'])->toBe([])
        ->and($sent['a job keeps failing'])->toHaveCount(1)
        ->and($sent['a job keeps failing'][0])->toStartWith('4 42 Site：任务 email_queue 从 ')->toContain('没有跑成过')->not->toContain('no room')
        ->and($sent['stopped'])->toHaveCount(1)
        ->and($sent['stopped'][0])->toContain('刚刚恢复')
        ->and($sent['mail fails for a moment'])->toBe([])
        ->and($sent['mail keeps failing'])->toHaveCount(1)
        ->and($sent['mail keeps failing'][0])->toContain('连续 3 次发信失败')
        ->and($sent['mail works again'])->toBe([]);
});

it('reads when the certificate of each site address expires', function (int $days, string $status) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, $days);
    openssl_x509_export($certificate, $public);
    openssl_pkey_export($key, $private);
    $file = tempnam(sys_get_temp_dir(), 'health');
    file_put_contents($file, $public . $private);
    $server = proc_open([PHP_BINARY, '-r', '
        $context = stream_context_create(["ssl" => ["local_cert" => $argv[1]]]);
        $server = stream_socket_server("ssl://127.0.0.1:0", $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        echo stream_socket_get_name($server, false), PHP_EOL;
        fread(stream_socket_accept($server, 10), 1);
    ', '--', $file], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $_ENV['baseUrl'] = $_ENV['subUrl'] = $_ENV['webAPIUrl'] = 'https://' . trim(fgets($pipes[1]));

    $check = Health::certificate();
    proc_terminate($server);
    unlink($file);

    expect($check)->toBe(['status' => $status, 'text' => '127.0.0.1 到 ' . gmdate('Y-m-d', time() + 86400 * $days)]);
})->with([[90, 'ok'], [3, 'warning']]);

it('asks for a GeoIP update only where the database is in use', function () {
    siteSetting('maxmind_license_key', '');
    expect(Health::geoip()['status'])->toBe('ok');

    siteSetting('maxmind_license_key', 'key');
    expect(Health::geoip()['status'])->toBe('warning')
        ->and(Health::geoip()['text'])->toContain('updateGeoIP2');
});

it('shows a failed download of the client files to the admin only', function (int $started, int $succeeded, string $error, string $status, string $text) {
    siteSetting('enable_r2_client_download', '1');
    ScheduledJob::query()->delete();
    ScheduledJob::query()->create(['name' => 'email_queue', 'started_at_s' => time(), 'succeeded_at_s' => time()]);
    ScheduledJob::query()->create(['name' => 'client_download', 'started_at_s' => time() - $started, 'succeeded_at_s' => time() - $succeeded, 'error' => $error]);

    expect(Health::checks()['客户端下载']['status'])->toBe($status)
        ->and(Health::checks()['客户端下载']['text'])->toContain($text)
        ->and(Health::failures())->not->toContain('cron');
})->with([
    'at work' => [3000, 90000, '', 'ok', '自动补'],
    'cut off' => [20000, 90000, '', 'warning', '中途断了'],
    'failed' => [3000, 90000, 'SFA.apk：404', 'warning', 'SFA.apk：404'],
    'failed at the first try' => [0, 0, 'SFA.apk：404', 'warning', 'SFA.apk：404'],
]);

it('keeps the GeoIP databases it has when an update fails', function () {
    siteSetting('maxmind_license_key', 'key');
    ScheduledJob::query()->create(['name' => 'geoip_update', 'started_at_s' => time() - 60, 'succeeded_at_s' => time() - 90000, 'error' => 'Invalid license key']);

    expect(Health::geoip()['status'])->toBe('warning')
        ->and(Health::geoip()['text'])->toContain('的数据')->toContain('Invalid license key')
        ->and(Health::failures())->not->toContain('cron');
});

it('says when a site address cannot be reached', function () {
    $_ENV['baseUrl'] = $_ENV['subUrl'] = $_ENV['webAPIUrl'] = 'https://127.0.0.1:1';

    expect(Health::certificate()['text'])->toContain('连不上 127.0.0.1');
});

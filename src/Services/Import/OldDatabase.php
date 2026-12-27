<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\DB;
use Illuminate\Database\Connection;
use ParseError;
use PDOException;
use SQLite3;
use SQLite3Exception;
use function array_filter;
use function basename;
use function file;
use function file_get_contents;
use function in_array;
use function is_file;
use function is_readable;
use function preg_match;
use function register_shutdown_function;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use const FILE_IGNORE_NEW_LINES;
use const PHP_EOL;
use const SQLITE3_OPEN_READWRITE;

/**
 * Tells from the files and the database of an old site what it runs.
 */
final class OldDatabase
{
    // What .env.example of the old site has.
    private const NO_MAIL_HOST = 'smtp.mailtrap.io';
    private const PORTS = ['mysql' => '3306', 'pgsql' => '5432'];
    // Where the header of a SQLite file says whether it goes with a -wal.
    private const WAL_FLAG = 18;
    private const TEMPLATES = ['clash.yaml', 'surge.conf', 'surfboard.conf', 'stash.yaml', 'sing-box.json', 'sing-box.old.json'];
    // What the nodes of Xboard look like has not changed since.
    private const LAST_XBOARD_MIGRATION = '2026_04_22_000001_normalize_trojan_tls_settings';

    /**
     * @param string $directory holds .env, and either config/v2board.php and the resources/rules/custom.* that there are or,
     * for an Xboard on SQLite, its database. All may also lie next to .env
     *
     * @throws ImportRefused
     */
    public static function open(string $directory): OldSite
    {
        $env = self::readEnv($directory . '/.env');
        $db = self::connect($env, $directory);

        try {
            $is_xboard = $db->getSchemaBuilder()->hasTable('v2_settings');
        } catch (PDOException $e) {
            throw new ImportRefused('连不上旧站的库：' . $e->getMessage());
        }

        if ($is_xboard) {
            return self::openXboard($db, $env);
        }

        $config = self::find($directory, 'config/v2board.php');

        if ($config === null) {
            throw new ImportRefused('读不到旧站的 config/v2board.php');
        }

        try {
            $settings = (array) require $config;
        } catch (ParseError $e) {
            throw new ImportRefused('旧站的 config/v2board.php 有语法错误，请重新拷一次：' . $e->getMessage());
        }

        return new V2board($db, self::withMail($settings, $env), time(), self::templates($directory));
    }

    /**
     * @param array<string, string> $env
     *
     * @throws ImportRefused
     */
    private static function openXboard(Connection $db, array $env): Xboard
    {
        if (! $db->table('migrations')->where('migration', self::LAST_XBOARD_MIGRATION)->exists()) {
            throw new ImportRefused('旧站的 Xboard 太旧，节点表的写法不一样。请先把它更新到最新版，再导');
        }

        return new Xboard(
            $db,
            self::withMail($db->table('v2_settings')->pluck('value', 'name')->all(), $env),
            time(),
            $db->table('v2_subscribe_templates')->pluck('content', 'name')->all()
        );
    }

    /**
     * What .env says about mail counts as long as nobody has filled that in on the site.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $env
     *
     * @return array<string, mixed>
     */
    private static function withMail(array $config, array $env): array
    {
        $host = $env['MAIL_HOST'] ?? '';

        if (($config['email_host'] ?? '') !== '' || $host === '' || $host === self::NO_MAIL_HOST || ($env['MAIL_DRIVER'] ?? 'smtp') !== 'smtp') {
            return $config;
        }

        $mail = array_filter([
            'email_host' => $host,
            'email_port' => $env['MAIL_PORT'] ?? '587',
            'email_username' => $env['MAIL_USERNAME'] ?? '',
            'email_password' => $env['MAIL_PASSWORD'] ?? '',
            'email_encryption' => $env['MAIL_ENCRYPTION'] ?? 'tls',
            'email_from_address' => $env['MAIL_FROM_ADDRESS'] ?? '',
        ], static fn (string $value): bool => $value !== 'null');

        return [...$config, ...$mail];
    }

    /**
     * @return array<string, string>
     */
    private static function templates(string $directory): array
    {
        $templates = [];

        foreach (self::TEMPLATES as $name) {
            $file = self::find($directory, 'resources/rules/custom.' . $name);

            if ($file !== null) {
                $templates[$name] = (string) file_get_contents($file);
            }
        }

        return $templates;
    }

    /**
     * @param array<string, string> $env
     *
     * @throws ImportRefused
     */
    private static function connect(array $env, string $directory): Connection
    {
        $driver = $env['DB_CONNECTION'] ?? 'mysql';

        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite'], true)) {
            throw new ImportRefused('旧站用的数据库是 ' . $driver . '，读不了');
        }

        $name = $env['DB_DATABASE'] ?? '';

        if ($driver === 'sqlite') {
            $name = $name === '' ? 'database/database.sqlite' : $name;
            $file = self::find($directory, $name);

            if ($file === null) {
                throw new ImportRefused('读不到旧站的 ' . $name);
            }

            $config = ['database' => self::snapshot($file)];
        } else {
            $config = [
                'host' => $env['DB_HOST'] ?? '127.0.0.1',
                'port' => $env['DB_PORT'] ?? self::PORTS[$driver] ?? self::PORTS['mysql'],
                'unix_socket' => $env['DB_SOCKET'] ?? '',
                'database' => $name,
                'username' => $env['DB_USERNAME'] ?? '',
                'password' => $env['DB_PASSWORD'] ?? '',
                'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            ];
        }

        $manager = new DB();
        $manager->addConnection(['driver' => $driver, ...$config]);

        return $manager->getConnection();
    }

    /**
     * A copy of its own, so that what an old site that runs writes meanwhile does not get in between.
     *
     * @throws ImportRefused
     */
    private static function snapshot(string $file): string
    {
        if (is_file($file . '-shm') && ! is_file($file . '-wal')) {
            throw new ImportRefused('旧站的 ' . basename($file) . '-wal 没有一起拷来，最近的改动都在那里面。请把 '
                . basename($file) . ' 和旁边的 -wal、-shm 三个文件重新拷一次');
        }

        // One that was closed properly has none either, so this does not tell for sure.
        if (! is_file($file . '-wal') && file_get_contents($file, false, null, self::WAL_FLAG, 1) === "\x02") {
            echo '注意：旧站的 ' . basename($file) . ' 旁边没有 ' . basename($file) . '-wal。拷的时候旧站那边要是有这个文件，请一起拷来重新跑，不然会少最近的改动；那边也没有的，不用管' . PHP_EOL;
        }

        $copy = (string) tempnam(sys_get_temp_dir(), 'old-site');
        register_shutdown_function(static function () use ($copy): void {
            foreach (['', '-wal', '-shm'] as $end) {
                if (is_file($copy . $end)) {
                    unlink($copy . $end);
                }
            }
        });

        try {
            $source = new SQLite3($file, SQLITE3_OPEN_READWRITE);
            $source->enableExceptions(true);
            $source->busyTimeout(5000);
            $target = new SQLite3($copy);
            $source->backup($target);
            $target->close();
            $source->close();
        } catch (SQLite3Exception $e) {
            throw new ImportRefused('读不了旧站的 ' . basename($file) . '：' . $e->getMessage());
        }

        return $copy;
    }

    private static function find(string $directory, string $path): ?string
    {
        foreach ([$path, basename($path)] as $place) {
            if (is_file($directory . '/' . $place) && is_readable($directory . '/' . $place)) {
                return $directory . '/' . $place;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     *
     * @throws ImportRefused
     */
    private static function readEnv(string $path): array
    {
        if (! is_readable($path)) {
            throw new ImportRefused('读不到旧站的 .env');
        }

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $match) === 1) {
                $values[$match[1]] = preg_match('/^(["\'])(.*)\1$/', $match[2], $quoted) === 1 ? $quoted[2] : $match[2];
            }
        }

        return $values;
    }
}

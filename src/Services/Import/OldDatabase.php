<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Services\DB;
use Illuminate\Database\Connection;
use PDOException;
use function basename;
use function file;
use function file_get_contents;
use function in_array;
use function is_file;
use function is_readable;
use function preg_match;
use function time;
use const FILE_IGNORE_NEW_LINES;

/**
 * Tells from the files and the database of an old site what it runs.
 */
final class OldDatabase
{
    private const PORTS = ['mysql' => '3306', 'pgsql' => '5432'];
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
        $db = self::connect(self::readEnv($directory . '/.env'), $directory);

        try {
            $is_xboard = $db->getSchemaBuilder()->hasTable('v2_settings');
        } catch (PDOException $e) {
            throw new ImportRefused('连不上旧站的库：' . $e->getMessage());
        }

        if ($is_xboard) {
            return self::openXboard($db);
        }

        $config = self::find($directory, 'config/v2board.php');

        if ($config === null) {
            throw new ImportRefused('读不到旧站的 config/v2board.php');
        }

        return new V2board($db, (array) require $config, time(), self::templates($directory));
    }

    private static function openXboard(Connection $db): Xboard
    {
        if (! $db->table('migrations')->where('migration', self::LAST_XBOARD_MIGRATION)->exists()) {
            throw new ImportRefused('旧站的 Xboard 太旧，节点表的写法不一样。请先把它更新到最新版，再导');
        }

        return new Xboard(
            $db,
            $db->table('v2_settings')->pluck('value', 'name')->all(),
            time(),
            $db->table('v2_subscribe_templates')->pluck('content', 'name')->all()
        );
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

            $config = ['database' => $file];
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

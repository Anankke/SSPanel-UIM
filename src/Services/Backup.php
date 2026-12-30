<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use RuntimeException;
use SplFileObject;
use SQLite3;
use SQLite3Exception;
use ZipArchive;
use function addcslashes;
use function array_diff;
use function chmod;
use function date;
use function dirname;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function glob;
use function implode;
use function ini_get;
use function is_dir;
use function is_executable;
use function is_file;
use function is_link;
use function is_writable;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_open;
use function readlink;
use function rewind;
use function rmdir;
use function sleep;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strpos;
use function sys_get_temp_dir;
use function tempnam;
use function tmpfile;
use function trim;
use function unlink;
use const BASE_PATH;
use const PATH_SEPARATOR;
use const PHP_BINARY;
use const PHP_EOL;
use const SQLITE3_OPEN_READWRITE;

final class Backup
{
    // What a file name begins with. UpgradeBackups deletes old ones of the last two.
    public const BY_HAND = 'sspanel';
    public const UPGRADE = 'upgrade';
    public const FAILED = 'failed';

    // What the database is called in the archive, so that a backup of one kind is not restored to another.
    private const DATABASES = [
        'mariadb' => 'database.sql',
        'mysql' => 'database.sql',
        'pgsql' => 'database.pgsql',
        'sqlite' => 'database.sqlite',
        'sqlsrv' => 'database.sqlsrv',
    ];
    private const CONFIG = '.config.php';
    private const TEMPLATES = ['appprofile.php', 'surge.conf', 'surfboard.conf'];

    public function __construct(private readonly string $root = BASE_PATH)
    {
    }

    /**
     * @param string $kind one of the constants
     *
     * @return string path of the new backup
     *
     * @throws RuntimeException
     */
    public function create(string $kind = self::BY_HAND): string
    {
        do {
            $path = $this->directory() . '/' . $kind . '-' . date('Ymd-His') . '.zip';
        } while (is_file($path) && sleep(1) === 0);

        $dump = $path . '.sql';

        try {
            $this->dump($dump);
            $this->pack($path, $dump);
        } finally {
            if (is_file($dump)) {
                unlink($dump);
            }
        }

        return $path;
    }

    /**
     * @return array<string>
     */
    public function list(): array
    {
        return glob($this->root . '/storage/backups/*.zip') ?: [];
    }

    /**
     * @throws RuntimeException if there is no backup at $path
     */
    public function check(string $path): void
    {
        $this->open($path)->close();
    }

    /**
     * Whatever can stop a restore is checked before the tables are dropped.
     *
     * @return array<string> the config files that were put back
     *
     * @throws RuntimeException
     */
    public function restore(string $path): array
    {
        $load = $this->loader();
        $directory = $this->directory() . '/restore-' . date('Ymd-His');

        try {
            $files = $this->extract($path, $directory);
            $load($directory . '/' . $this->database());

            foreach ($files as $name) {
                $this->put($directory . '/' . $name, $this->root . '/config/' . $name);
            }
        } finally {
            foreach ([$this->database(), self::CONFIG, ...self::TEMPLATES] as $name) {
                if (is_file($directory . '/' . $name)) {
                    unlink($directory . '/' . $name);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        return $files;
    }

    /**
     * Leaves the database without a table. Laravel cuts the file of SQLite off, which a -wal next to it undoes or breaks.
     *
     * @throws RuntimeException
     */
    public function clear(): void
    {
        if ($this->database() !== 'database.sqlite') {
            TableLocks::limit(DB::connection());
            DB::schema()->dropAllViews();
            DB::schema()->dropAllTables();

            return;
        }

        $empty = (string) tempnam(sys_get_temp_dir(), 'sspanel');

        try {
            $this->copySqlite($empty, $_ENV['db_database']);
        } finally {
            unlink($empty);
        }
    }

    private function database(): string
    {
        return self::DATABASES[DB::getConfig()['driver']];
    }

    private function dump(string $path): void
    {
        $database = $_ENV['db_database'];

        match ($this->database()) {
            'database.sqlite' => $this->copySqlite($database, $path),
            'database.pgsql' => $this->dumpPostgres($database, $path),
            'database.sqlsrv' => (new SqlServerBackup())->dump($path),
            default => $this->runClient(
                $this->tool(...self::ofServer('mariadb-dump', 'mysqldump')),
                ['--single-transaction', '--no-tablespaces', $database],
                '/dev/null',
                $path
            ),
        };
    }

    /**
     * @return Closure(string): void replaces the tables with those of a dump
     */
    private function loader(): Closure
    {
        $database = $_ENV['db_database'];

        if ($this->database() === 'database.sqlite') {
            return fn (string $dump) => $this->copySqlite($dump, $database);
        }

        if ($this->database() === 'database.sqlsrv') {
            return static fn (string $dump) => (new SqlServerBackup())->load($dump);
        }

        if ($this->database() === 'database.pgsql') {
            $client = $this->tool('psql');

            return fn (string $dump) => $this->loadPostgres($client, $database, $dump);
        }

        $client = $this->tool(...self::ofServer('mariadb', 'mysql'));

        return function (string $dump) use ($client, $database): void {
            TableLocks::limit(DB::connection());
            // Tables first: if another connection has one, none is dropped.
            DB::schema()->dropAllTables();
            DB::schema()->dropAllViews();
            $this->runClient($client, [$database], $dump, '/dev/null');
        };
    }

    private function dumpPostgres(string $database, string $path): void
    {
        $command = [$this->tool('pg_dump'), '--no-owner', '--no-privileges', $database];
        $this->run($command, '/dev/null', $path, $this->postgresEnvironment());

        // Clients since 17 write this setting whatever the server, and servers before 17 refuse it.
        $setting = strpos((string) file_get_contents($path, length: 4096), 'SET transaction_timeout');

        if ($setting !== false) {
            $file = new SplFileObject($path, 'r+');
            $file->fseek($setting);
            $file->fwrite('-- ');
        }
    }

    /**
     * In one transaction, so that a dump that cannot be loaded leaves everything as it was.
     */
    private function loadPostgres(string $client, string $database, string $dump): void
    {
        $schema = DB::schema();
        $drop = 'SET lock_timeout = ' . TableLocks::$seconds * 1000 . ';';

        foreach (['VIEW' => $schema->getViews('public'), 'TABLE' => $schema->getTables('public')] as $kind => $items) {
            foreach ($items as $item) {
                $drop .= "DROP {$kind} IF EXISTS \"" . str_replace('"', '""', $item['name']) . '" CASCADE;';
            }
        }

        $this->run(
            [$client, '--quiet', '--set=ON_ERROR_STOP=1', '--single-transaction', '--command=' . $drop, '--file=-', $database],
            $dump,
            '/dev/null',
            $this->postgresEnvironment()
        );
    }

    /**
     * @return array<string> the client that belongs to the server first
     */
    private static function ofServer(string $mariadb, string $mysql): array
    {
        return DB::getConfig()['driver'] === 'mysql' ? [$mysql, $mariadb] : [$mariadb, $mysql];
    }

    /**
     * Also right while others read and write one of the two.
     */
    private function copySqlite(string $from, string $to): void
    {
        try {
            $source = new SQLite3($from, SQLITE3_OPEN_READWRITE);
            $source->enableExceptions(true);
            $target = new SQLite3($to);
            $target->busyTimeout(5000);
            $source->backup($target);
            $source->close();
            $target->close();
        } catch (SQLite3Exception $e) {
            throw new RuntimeException('不能把 ' . $from . ' 复制到 ' . $to . '：' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, string>
     */
    private function postgresEnvironment(): array
    {
        $config = DB::getConfig();

        return [
            'PGHOST' => (string) ($config['write']['host'] ?? $config['host']),
            'PGPORT' => (string) $config['port'],
            'PGUSER' => (string) $config['username'],
            'PGPASSWORD' => (string) $config['password'],
        ];
    }

    private function directory(): string
    {
        $directory = $this->root . '/storage/backups';

        if (! is_dir($directory) && ! mkdir($directory, 0700, true)) {
            throw new RuntimeException('建不了目录 ' . $directory);
        }

        return $directory;
    }

    private function pack(string $path, string $dump): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFile($dump, $this->database(), $this->sandboxLength($dump));

        foreach ([self::CONFIG, ...self::TEMPLATES] as $name) {
            if (is_file($this->root . '/config/' . $name)) {
                $zip->addFile($this->root . '/config/' . $name, $name);
            }
        }

        if (! $zip->close()) {
            throw new RuntimeException('写不了 ' . $path . '，磁盘可能满了');
        }

        chmod($path, 0600);
    }

    /**
     * mariadb-dump starts with a line that the mysql client refuses.
     */
    private function sandboxLength(string $dump): int
    {
        $head = (string) file_get_contents($dump, length: 200);

        return str_starts_with($head, '/*M!999999') ? (int) strpos($head, "\n") + 1 : 0;
    }

    private function open(string $path): ZipArchive
    {
        $zip = new ZipArchive();

        if ($zip->open($path, ZipArchive::RDONLY) !== true || $zip->locateName($this->database()) === false) {
            throw new RuntimeException($path . ' 不存在，或者不是 xcat Backup 在同一种数据库上生成的备份');
        }

        return $zip;
    }

    /**
     * @return array<string> the config files to put back
     */
    private function extract(string $path, string $directory): array
    {
        $zip = $this->open($path);
        $files = [];

        foreach ([self::CONFIG, ...self::TEMPLATES] as $name) {
            if ($zip->locateName($name) !== false) {
                $files[] = $name;
            }
        }

        if (! $zip->extractTo($directory, [$this->database(), ...$files])) {
            throw new RuntimeException($path . ' 解不开：文件损坏，或者磁盘满了');
        }

        $zip->close();

        if (! $this->usesThisDatabase($directory . '/' . self::CONFIG)) {
            $files = array_diff($files, [self::CONFIG]);
        }

        foreach ($files as $name) {
            $target = $this->root . '/config/' . $name;
            // In the Docker image it leads to the data volume, where there may be no such file yet.
            $target = is_link($target) ? (string) readlink($target) : $target;

            if (! is_writable(file_exists($target) ? $target : dirname($target))) {
                throw new RuntimeException('写不了 ' . $target);
            }
        }

        return $files;
    }

    private function usesThisDatabase(string $config): bool
    {
        $code = 'require $argv[1]; require $argv[2]; echo json_encode(App\Services\DB::getConfig());';
        $output = tempnam(sys_get_temp_dir(), 'sspanel');

        try {
            $this->run([PHP_BINARY, '-r', $code, '--', BASE_PATH . '/vendor/autoload.php', $config], '/dev/null', $output);

            return file_get_contents($output) === json_encode(DB::getConfig());
        } catch (RuntimeException) {
            return false;
        } finally {
            unlink($output);
        }
    }

    private function put(string $source, string $target): void
    {
        if (file_put_contents($target, file_get_contents($source)) === false) {
            throw new RuntimeException('数据库已经恢复，但是写不了 ' . $target);
        }
    }

    private function tool(string ...$names): string
    {
        foreach ($names as $name) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
                if (is_executable($directory . '/' . $name)) {
                    return $directory . '/' . $name;
                }
            }
        }

        throw new RuntimeException('没有找到 ' . implode(' 或 ', $names) . ($this->database() === 'database.pgsql'
            ? '。Debian、Ubuntu 请安装 postgresql-client，CentOS、RHEL、Fedora 请安装 postgresql，版本不能比服务器旧'
            : '。Debian、Ubuntu 请安装 mariadb-client，CentOS、RHEL、Fedora 请安装 mariadb'));
    }

    /**
     * @param list<string> $arguments
     */
    private function runClient(string $tool, array $arguments, string $input, string $output): void
    {
        $options = tempnam(sys_get_temp_dir(), 'sspanel');

        try {
            file_put_contents($options, $this->clientOptions());
            // Not --defaults-extra-file: ~/.my.cnf is read after that one and would replace the password.
            $this->run([$tool, '--defaults-file=' . $options, ...$arguments], $input, $output);
        } finally {
            unlink($options);
        }
    }

    private function clientOptions(): string
    {
        $config = DB::getConfig();
        $host = $config['write']['host'] ?? $config['host'];
        $socket = $config['unix_socket'] ?? '';

        if ($socket === '' && $host === 'localhost') {
            $socket = (string) ini_get('pdo_mysql.default_socket');
        }

        $options = [
            $socket === '' ? 'host' : 'socket' => $socket === '' ? $host : $socket,
            'port' => $config['port'],
            'user' => $config['username'],
            'password' => $config['password'],
            'default-character-set' => 'utf8mb4',
            'max-allowed-packet' => '1G',
            // Like the panel's own connection, which does not ask for TLS.
            'loose-ssl-verify-server-cert' => '0',
        ];
        $lines = ['[client]'];

        foreach ($options as $name => $value) {
            $lines[] = $name . '="' . addcslashes((string) $value, '"\\') . '"';
        }

        // Defaults of Oracle's mysqldump that fail on MariaDB or on a restore.
        return implode(PHP_EOL, [
            ...$lines, '[mysqldump]', 'loose-column-statistics=0', 'loose-set-gtid-purged=OFF', '',
        ]);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function run(array $command, string $input, string $output, array $environment = []): void
    {
        $errors = tmpfile();
        $process = proc_open($command, [['file', $input, 'r'], ['file', $output, 'w'], $errors], $pipes, null, $environment + getenv());

        if ($process === false || proc_close($process) !== 0) {
            rewind($errors);

            throw new RuntimeException($command[0] . ' 出错：' . trim((string) stream_get_contents($errors)));
        }
    }
}

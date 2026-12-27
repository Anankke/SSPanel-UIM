<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\Connection;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A panel of its own in a temporary directory, with an empty database, a web server and the files of tests/Fixtures/site
 */
final class Site
{
    public readonly string $path;
    public readonly Connection $db;
    private readonly Client $client;
    private readonly string $database;
    private readonly int $port;
    private $server;

    /**
     * @param list<string> $local files and directories of tests/Fixtures/site to add
     */
    public function __construct(array $local = [])
    {
        $this->database = 'sspanel_site_' . bin2hex(random_bytes(6));
        $this->path = sys_get_temp_dir() . '/' . $this->database;
        $this->client = new Client();

        foreach (['', '/app', '/config', '/db', '/local', '/public'] as $directory) {
            mkdir($this->path . $directory, 0700);
        }

        // PHP resolves links in __DIR__, so the files that find the panel by it are copied.
        foreach (['app/predefine.php', 'app/routes.php', 'public/index.php', 'xcat'] as $file) {
            copy(BASE_PATH . '/' . $file, $this->path . '/' . $file);
        }

        foreach (['config/settings.json', 'db/migrations', 'resources', 'storage', 'vendor'] as $name) {
            symlink(BASE_PATH . '/' . $name, $this->path . '/' . $name);
        }

        foreach ($local as $name) {
            exec('cp -R ' . escapeshellarg(__DIR__ . '/site/' . $name) . ' ' . escapeshellarg($this->path . '/' . $name));
        }

        copy(BASE_PATH . '/config/appprofile.example.php', $this->path . '/config/appprofile.php');
        file_put_contents($this->path . '/config/.config.php', '<?php $_ENV = ' . var_export([
            ...$_ENV,
            'db_database' => LabDatabase::name($this->database),
            'timeZone' => 'UTC',
            'baseUrl' => 'https://test.example.com',
            'subUrl' => 'https://test.example.com',
        ], true) . ';');

        LabDatabase::create($this->database);
        $this->db = LabDatabase::connect($this->database);
        $this->startServer();
    }

    public function remove(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        $this->db->disconnect();
        LabDatabase::drop($this->database);
        exec('rm -rf ' . escapeshellarg($this->path));
    }

    /**
     * @return array{int, string} exit code and output
     */
    public function xcat(string ...$arguments): array
    {
        $command = array_map('escapeshellarg', [PHP_BINARY, 'xcat', ...$arguments]);
        exec('cd ' . escapeshellarg($this->path) . ' && ' . implode(' ', $command) . ' 2>&1', $output, $code);

        return [$code, implode(PHP_EOL, $output)];
    }

    /**
     * @return array{int, string} exit code and output
     */
    public function xcatAnswering(string $answer, string ...$arguments): array
    {
        $command = array_map('escapeshellarg', [PHP_BINARY, 'xcat', ...$arguments]);
        exec('cd ' . escapeshellarg($this->path) . ' && echo ' . escapeshellarg($answer) . ' | ' . implode(' ', $command) . ' 2>&1', $output, $code);

        return [$code, implode(PHP_EOL, $output)];
    }

    public function install(): void
    {
        foreach ([['Migration', 'new'], ['Migration', 'latest'], ['Tool', 'importSetting']] as $command) {
            [$code, $output] = $this->xcat(...$command);

            if ($code !== 0) {
                throw new RuntimeException($output);
            }
        }
    }

    public function request(string $method, string $path, array $options = []): ResponseInterface
    {
        return $this->requestAsync($method, $path, $options)->wait();
    }

    /**
     * For requests at the same time, which need PHP_CLI_SERVER_WORKERS in the environment when the panel is made
     */
    public function requestAsync(string $method, string $path, array $options = []): PromiseInterface
    {
        return $this->client->requestAsync($method, 'http://127.0.0.1:' . $this->port . $path, [
            'headers' => ['Host' => 'test.example.com', 'User-Agent' => 'pest'],
            'http_errors' => false,
            'allow_redirects' => false,
            ...$options,
        ]);
    }

    private function startServer(): void
    {
        $log = $this->path . '/server.log';

        for ($attempt = 0; $attempt < 10; $attempt++) {
            // Below the ephemeral ports: a connection to one of those that nobody listens on can end up at itself.
            $port = random_int(20000, 32767);
            $server = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . $port, 'public/index.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'w']],
                $pipes,
                $this->path
            );

            while (proc_get_status($server)['running']) {
                if (str_contains(file_get_contents($log), 'started')) {
                    $this->server = $server;
                    $this->port = $port;

                    return;
                }

                usleep(20000);
            }

            proc_close($server);
        }

        throw new RuntimeException('could not start the PHP built-in server: ' . file_get_contents($log));
    }
}

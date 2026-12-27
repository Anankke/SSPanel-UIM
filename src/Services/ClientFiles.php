<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Services\Config\ClientConfig;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use RuntimeException;
use Throwable;
use function array_filter;
use function array_keys;
use function array_map;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function mb_strimwidth;
use function rawurlencode;
use function rename;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use const BASE_PATH;
use const LOCK_EX;
use const LOCK_NB;
use const PHP_EOL;

/**
 * The client programs that users download from this site, or from R2: those of config/clients.json, taken from GitHub.
 * With each file goes the URL it came from, in LocalClientVersion.json or in the metadata of the R2 object.
 *
 * @phpstan-type Download array{sourceName: string, saveName: string}
 * @phpstan-type Program array{name: string, tagMethod: string, gitRepo: string, savePath: string, downloads: list<Download>}
 */
final class ClientFiles
{
    public const JOB = 'client_download';

    private const SOURCES = '/storage/LocalClientVersion.json';
    private const TIME_LIMIT = 7200;

    private readonly bool $r2;
    private readonly int $deadline;
    /** @var array<string, string> */
    private array $sources;

    public function __construct(private readonly string $root = BASE_PATH, private readonly Client $http = new Client())
    {
        $this->r2 = (bool) Config::obtain('enable_r2_client_download');
        $this->deadline = time() + self::TIME_LIMIT;
        $file = $this->root . self::SOURCES;
        $sources = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $this->sources = is_array($sources) ? $sources : [];
    }

    public static function inUse(): bool
    {
        return Config::obtain('enable_r2_client_download') || is_file(BASE_PATH . self::SOURCES);
    }

    /**
     * Gets what is missing or what clients.json takes from another place now, but no newer releases.
     */
    public static function complete(): void
    {
        (new self())->get(false);
    }

    /**
     * @param bool $latest whether to replace files of earlier releases too
     */
    public function get(bool $latest): void
    {
        $manifest = fopen($this->root . '/config/clients.json', 'r');

        if ($manifest === false || ! flock($manifest, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('读不了 config/clients.json，或者另一个进程正在下载');
        }

        /** @var array{clients: list<Program>} $list */
        $list = json_decode((string) stream_get_contents($manifest), true);
        $failed = [];

        foreach ($list['clients'] as $program) {
            try {
                $wanted = $latest
                    ? $program['downloads']
                    : array_filter($program['downloads'], fn (array $download): bool => ! $this->isThere($program, $download));

                if ($wanted === []) {
                    continue;
                }

                echo $program['name'] . PHP_EOL;
                $tag = $this->latestTag($program);
            } catch (Throwable $e) {
                $failed[self::reason($e)][] = $program['name'];
                continue;
            }

            foreach ($wanted as $download) {
                $file = self::fill(ClientConfig::getSaveName($download), $program, $tag);

                echo "- {$file} {$tag}：";

                try {
                    echo ($this->save($program, $file, self::url($program, $download, $tag)) ? '已下载' : '已是最新') . PHP_EOL;
                } catch (Throwable $e) {
                    echo '失败，' . self::reason($e) . PHP_EOL;
                    $failed[self::reason($e)][] = $file;
                }
            }
        }

        if ($failed !== []) {
            throw new RuntimeException(implode('；', array_map(
                static fn (array $names, string $reason): string => implode('、', $names) . '：' . $reason,
                $failed,
                array_keys($failed)
            )));
        }
    }

    /**
     * @param Program $program
     * @param Download $download
     */
    private function isThere(array $program, array $download): bool
    {
        $file = ClientConfig::getSaveName($download);
        $source = $this->source($program, $file);
        $releases = self::releases($program);

        return str_starts_with($source, $releases)
            && $source === self::url($program, $download, explode('/', substr($source, strlen($releases)))[0]);
    }

    /**
     * @param Program $program
     *
     * @return string '' if the file is not there
     */
    private function source(array $program, string $file): string
    {
        return $this->r2
            ? Cloudflare::getR2Metadata($file)['source'] ?? ''
            : (is_file($this->root . '/' . $program['savePath'] . $file) ? $this->sources[$file] ?? '' : '');
    }

    /**
     * @param Program $program
     */
    private function latestTag(array $program): string
    {
        $latest = $program['tagMethod'] !== 'github_pre_release';
        $token = Config::obtain('github_access_token');
        $response = $this->http->get(
            'https://api.github.com/repos/' . $program['gitRepo'] . '/releases' . ($latest ? '/latest' : ''),
            [
                RequestOptions::HEADERS => is_string($token) && $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [],
                RequestOptions::TIMEOUT => 30,
            ]
        );
        $releases = json_decode((string) $response->getBody(), true);

        return $latest ? $releases['tag_name'] : $releases[0]['tag_name'];
    }

    /**
     * @param Program $program
     *
     * @return bool false if it was there already
     */
    private function save(array $program, string $file, string $url): bool
    {
        if ($this->source($program, $file) === $url) {
            return false;
        }

        $this->r2 ? $this->saveToR2($file, $url) : $this->saveHere($program['savePath'], $file, $url);

        return true;
    }

    private function saveToR2(string $file, string $url): void
    {
        $temporary = (string) tempnam(sys_get_temp_dir(), 'client');

        try {
            $this->download($url, $temporary);
            Cloudflare::uploadR2($file, fopen($temporary, 'rb'), ['source' => $url]);
        } finally {
            unlink($temporary);
        }
    }

    private function saveHere(string $directory, string $file, string $url): void
    {
        $sources = $this->root . self::SOURCES;
        $path = $this->root . '/' . $directory . $file;

        // Before the download, or it would be repeated every time.
        foreach ([$this->root . '/' . $directory, is_file($sources) ? $sources : $this->root . '/storage'] as $place) {
            if (! is_writable($place)) {
                throw new RuntimeException('写不了 ' . $place);
            }
        }

        try {
            $this->download($url, $path . '.part');

            if (! rename($path . '.part', $path)) {
                throw new RuntimeException('写不了 ' . $path);
            }
        } finally {
            if (is_file($path . '.part')) {
                unlink($path . '.part');
            }
        }

        $this->sources[$file] = $url;
        file_put_contents($sources, json_encode($this->sources));
    }

    private function download(string $url, string $path): void
    {
        if (time() >= $this->deadline) {
            throw new RuntimeException('这一次时间用完了，下一次接着下');
        }

        $this->http->get($url, [
            RequestOptions::SINK => $path,
            RequestOptions::CONNECT_TIMEOUT => 30,
            RequestOptions::TIMEOUT => $this->deadline - time(),
        ]);
    }

    /**
     * @param Program $program
     */
    private static function releases(array $program): string
    {
        return 'https://github.com/' . $program['gitRepo'] . '/releases/download/';
    }

    /**
     * @param Program $program
     * @param Download $download
     */
    private static function url(array $program, array $download, string $tag): string
    {
        return self::releases($program) . $tag . '/' . rawurlencode(self::fill($download['sourceName'], $program, $tag));
    }

    /**
     * @param Program $program
     */
    private static function fill(string $name, array $program, string $tag): string
    {
        return str_replace(['%taskName%', '%tagName%', '%tagName1%'], [$program['name'], $tag, substr($tag, 1)], $name);
    }

    private static function reason(Throwable $e): string
    {
        return mb_strimwidth($e->getMessage(), 0, 200, '…');
    }
}

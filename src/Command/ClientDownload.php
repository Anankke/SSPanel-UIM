<?php

declare(strict_types=1);

namespace App\Command;

use App\Models\Config;
use App\Services\Cloudflare;
use App\Services\Config\ClientConfig;
use App\Utils\Tools;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function get_current_user;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function php_uname;
use function posix_geteuid;
use function posix_getpwuid;
use function rawurlencode;
use function rename;
use function str_contains;
use function str_replace;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;
use const BASE_PATH;
use const PHP_EOL;
use const PHP_OS;

final class ClientDownload extends Command
{
    public string $description = '├─=: php xcat ClientDownload - 更新客户端' . PHP_EOL;
    private Client $client;
    private string $basePath = BASE_PATH . '/';
    private array $version = [];

    /**
     * @throws GuzzleException
     */
    public function boot(): void
    {
        $this->client = new Client();
        $clientsPath = BASE_PATH . '/config/clients.json';

        if (! is_file($clientsPath)) {
            echo 'clients.json 不存在，脚本中止。' . PHP_EOL;
            exit(0);
        }

        if (! Config::obtain('enable_r2_client_download')) {
            $this->checkFileOwner();
            $this->version = $this->getLocalVersions();
        }

        $clients = json_decode(file_get_contents($clientsPath), true);

        foreach ($clients['clients'] as $client) {
            $this->getSoft($client);
        }
    }

    private function checkFileOwner(): void
    {
        if (PHP_OS === 'WINNT' || str_contains(php_uname(), 'Windows NT')) {
            return;
        }

        $runningUser = posix_getpwuid(posix_geteuid())['name'];
        $fileOwner = get_current_user();

        if ($runningUser !== $fileOwner) {
            echo '当前用户为 ' . $runningUser . '，与文件所有者 ' . $fileOwner . ' 不符，脚本中止。' . PHP_EOL;
            exit(0);
        }
    }

    /**
     * 下载远程文件
     */
    private function getSourceFile(string $fileName, string $filePath, string $url): bool
    {
        try {
            echo '- 开始下载 ' . $fileName . '...' . PHP_EOL;
            $this->client->get($url, ['sink' => $filePath]);
            echo '- 下载 ' . $fileName . ' 成功，正在保存...' . PHP_EOL;

            return true;
        } catch (GuzzleException | RuntimeException $e) {
            echo '- 下载 ' . $fileName . ' 失败...' . PHP_EOL;
            echo $e->getMessage() . PHP_EOL;

            return false;
        }
    }

    /**
     * @throws GuzzleException
     */
    private function getGitHubApi(string $path): array
    {
        $token = Config::obtain('github_access_token');
        $request = $this->client->get('https://api.github.com/repos/' . $path, [
            'headers' => $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [],
        ]);

        return json_decode($request->getBody()->getContents(), true);
    }

    /**
     * 获取 GitHub 常规 Release
     *
     * @throws GuzzleException
     */
    private function getLatestReleaseTagName(string $repo): string
    {
        return $this->getGitHubApi($repo . '/releases/latest')['tag_name'];
    }

    /**
     * 获取 GitHub Pre-Release
     *
     * @throws GuzzleException
     */
    private function getLatestPreReleaseTagName(string $repo): string
    {
        return $this->getGitHubApi($repo . '/releases')[0]['tag_name'];
    }

    /**
     * 获取本地软体版本库
     *
     * @return array
     */
    private function getLocalVersions(): array
    {
        $fileName = 'LocalClientVersion.json';
        $filePath = BASE_PATH . '/storage/' . $fileName;

        if (! is_file($filePath)) {
            echo '本地软体版本库 LocalClientVersion.json 不存在，创建文件中...' . PHP_EOL;

            $result = file_put_contents(
                $filePath,
                json_encode(
                    [
                        'createTime' => time(),
                    ]
                )
            );

            if (! $result) {
                echo 'LocalClientVersion.json 创建失败，脚本中止。' . PHP_EOL;
                exit(0);
            }
        }

        $fileContent = file_get_contents($filePath);

        if (! Tools::isJson($fileContent)) {
            echo 'LocalClientVersion.json 文件格式异常，脚本中止。' . PHP_EOL;
            exit(0);
        }

        return json_decode($fileContent, true);
    }

    /**
     * 储存本地软体版本库
     *
     * @param array $versions
     */
    private function setLocalVersions(array $versions): void
    {
        $fileName = 'LocalClientVersion.json';
        $filePath = BASE_PATH . '/storage/' . $fileName;

        file_put_contents(
            $filePath,
            json_encode(
                $versions
            )
        );
    }

    private static function getNames($name, $taskName, $tagName): array|string
    {
        return str_replace(
            [
                '%taskName%',
                '%tagName%',
                '%tagName1%',
            ],
            [
                $taskName,
                $tagName,
                substr($tagName, 1),
            ],
            $name
        );
    }

    /**
     * @param array $task
     *
     * @throws GuzzleException
     */
    private function getSoft(array $task): void
    {
        $savePath = $this->basePath . $task['savePath'];
        echo '====== ' . $task['name'] . ' 开始 ======' . PHP_EOL;

        $tagName = match ($task['tagMethod']) {
            'github_pre_release' => $this->getLatestPreReleaseTagName($task['gitRepo']),
            default => $this->getLatestReleaseTagName($task['gitRepo']),
        };

        echo '- 检测到当前最新版本为 ' . $tagName . PHP_EOL;

        foreach ($task['downloads'] as $download) {
            $fileName = self::getNames(ClientConfig::getSaveName($download), $task['name'], $tagName);
            $sourceName = self::getNames($download['sourceName'], $task['name'], $tagName);
            $downloadUrl = 'https://github.com/' . $task['gitRepo'] .
                '/releases/download/' . $tagName . '/' . rawurlencode($sourceName);

            if (Config::obtain('enable_r2_client_download')) {
                $this->saveToR2($fileName, $downloadUrl);
            } else {
                $this->saveToLocal($fileName, $savePath, $downloadUrl);
            }
        }

        echo '====== ' . $task['name'] . ' 结束 ======' . PHP_EOL;
    }

    private function saveToLocal(string $fileName, string $savePath, string $url): void
    {
        $filePath = $savePath . $fileName;

        if (is_file($filePath) && ($this->version[$fileName] ?? '') === $url) {
            echo '- ' . $fileName . ' 已是最新版本，跳过。' . PHP_EOL;
            return;
        }

        if (! is_dir($savePath)) {
            echo '目标文件夹 ' . $savePath . ' 不存在，下載失败。' . PHP_EOL;
            return;
        }

        $partPath = $filePath . '.part';

        if ($this->getSourceFile($fileName, $partPath, $url) && rename($partPath, $filePath)) {
            $this->version[$fileName] = $url;
            $this->setLocalVersions($this->version);
            echo '- 保存 ' . $fileName . ' 至 ' . $savePath . ' 成功。' . PHP_EOL;
        } elseif (is_file($partPath)) {
            unlink($partPath);
        }
    }

    private function saveToR2(string $fileName, string $url): void
    {
        if ((Cloudflare::getR2Metadata($fileName)['source'] ?? '') === $url) {
            echo '- ' . $fileName . ' 已是最新版本，跳过。' . PHP_EOL;
            return;
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'client');

        if ($this->getSourceFile($fileName, $tempPath, $url) &&
            Cloudflare::uploadR2($fileName, fopen($tempPath, 'rb'), ['source' => $url])) {
            echo '- 保存 ' . $fileName . ' 至 R2 成功。' . PHP_EOL;
        }

        unlink($tempPath);
    }
}

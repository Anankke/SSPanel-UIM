<?php

declare(strict_types=1);

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use function is_string;
use function json_decode;
use function preg_match;

final class Release
{
    private const LATEST_URL = 'https://api.github.com/repos/Anankke/SSPanel-UIM/releases/latest';

    public function __construct(private readonly ClientInterface $client = new Client())
    {
    }

    /**
     * @throws RuntimeException
     */
    public function getLatestVersion(): string
    {
        try {
            $response = $this->client->request('GET', self::LATEST_URL, ['timeout' => 5]);
        } catch (BadResponseException $e) {
            throw new RuntimeException('GitHub 返回 ' . $e->getResponse()->getStatusCode(), 0, $e);
        } catch (GuzzleException $e) {
            throw new RuntimeException('连不上 GitHub', 0, $e);
        }

        $version = json_decode($response->getBody()->getContents(), true)['tag_name'] ?? null;

        if (! is_string($version) || preg_match('/^\d+(\.\d+)+$/', $version) !== 1) {
            throw new RuntimeException('GitHub 返回的内容里没有版本号');
        }

        return $version;
    }
}

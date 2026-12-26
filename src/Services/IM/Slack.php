<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Models\Config;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use function json_decode;

final class Slack extends Base
{
    private string $token;
    private Client $client;

    public function __construct(?Client $client = null)
    {
        $this->token = Config::obtain('slack_token');
        $this->client = $client ?? new Client();
    }

    /**
     * @throws GuzzleException
     */
    public function send(string $to, string $msg): void
    {
        $url = 'https://slack.com/api/chat.postMessage';

        $headers = [
            'Authorization' => 'Bearer '.$this->token,
            'Content-Type' => 'application/json',
        ];

        $body = [
            'channel' => $to,
            'text' => $msg,
        ];

        $response = $this->client->post($url, [
            'headers' => $headers,
            'json' => $body,
        ]);

        $result = $response->getBody()->getContents();

        // Slack answers 200 to a refused message as well.
        if ($response->getStatusCode() !== 200 || ! (json_decode($result)->ok ?? false)) {
            throw new TransferException($result);
        }
    }
}

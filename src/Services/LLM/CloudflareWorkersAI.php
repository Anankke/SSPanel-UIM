<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use function json_decode;

final class CloudflareWorkersAI extends Base
{
    public function textPrompt(string $q): string
    {
        return $this->makeRequest([
            [
                'role' => 'user',
                'content' => $q,
            ],
        ]);
    }

    private function makeRequest(array $conversation): string
    {
        if (Config::obtain('cf_workers_ai_account_id') === '' ||
            Config::obtain('cf_workers_ai_api_token') === '') {
            throw new LLMFailed('没有填写 Cloudflare Workers AI 的 Account ID 或 API Token');
        }

        $api_url = 'https://api.cloudflare.com/client/v4/accounts/' .
            Config::obtain('cf_workers_ai_account_id') . '/ai/run/' . Config::obtain('cf_workers_ai_model_id');

        $headers = [
            'Authorization' => 'Bearer ' . Config::obtain('cf_workers_ai_api_token'),
            'Content-Type' => 'application/json',
        ];

        $data = [
            'messages' => $conversation,
        ];

        $response = json_decode($this->client->post($api_url, [
            'headers' => $headers,
            'json' => $data,
            'timeout' => 30,
        ])->getBody()->getContents(), true);

        // Newer models answer like OpenAI, older ones with the text alone.
        return $response['result']['choices'][0]['message']['content'] ?? $response['result']['response'] ?? '';
    }
}

<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use function json_decode;

final class HuggingFace extends Base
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
        if (Config::obtain('huggingface_api_key') === '' ||
            Config::obtain('huggingface_endpoint_url') === '') {
            throw new LLMFailed('没有填写 Hugging Face 的 API Key 或 Endpoint URL');
        }

        $headers = [
            'Authorization' => 'Bearer ' . Config::obtain('huggingface_api_key'),
            'Content-Type' => 'application/json',
        ];

        $data = [
            'inputs' => [
                'question' => $conversation[0]['content'],
            ],
        ];

        $response = json_decode($this->client->post(Config::obtain('huggingface_endpoint_url'), [
            'headers' => $headers,
            'json' => $data,
            'timeout' => 30,
        ])->getBody()->getContents(), true);

        return $response['answer'] ?? '';
    }
}

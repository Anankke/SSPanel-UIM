<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use function array_column;
use function implode;
use function json_decode;

final class Anthropic extends Base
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

    public function textPromptWithContext(array $context): string
    {
        return $this->makeRequest($context);
    }

    private function makeRequest(array $conversation): string
    {
        if (Config::obtain('anthropic_api_key') === '') {
            throw new LLMFailed('没有填写 Anthropic 的 API Key');
        }

        $api_url = 'https://api.anthropic.com/v1/messages';

        $headers = [
            'x-api-key' => Config::obtain('anthropic_api_key'),
            'anthropic-version' => '2026-10-21',
            'content-type' => 'application/json',
        ];

        $data = [
            'model' => Config::obtain('anthropic_model_id'),
            // What the model thinks counts too, not only what it says.
            'max_tokens' => 8192,
            'messages' => $conversation,
        ];

        $response = json_decode($this->client->post($api_url, [
            'headers' => $headers,
            'json' => $data,
            'timeout' => 30,
        ])->getBody()->getContents(), true);

        // Blocks of another type, such as thinking, may come before the text.
        return implode('', array_column($response['content'] ?? [], 'text'));
    }
}

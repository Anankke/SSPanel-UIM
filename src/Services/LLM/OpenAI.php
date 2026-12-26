<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use OpenAI as OpenAISDK;

final class OpenAI extends Base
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
        return $this->makeRequest([
            [
                'role' => 'system',
                'content' => 'You are a helpful assistant.',
            ],
            ...$context,
        ]);
    }

    private function makeRequest(array $conversation): string
    {
        if (Config::obtain('openai_api_key') === '') {
            throw new LLMFailed('没有填写 OpenAI 的 API Key');
        }

        $client = OpenAISDK::client(Config::obtain('openai_api_key'));

        $response = $client->chat()->create([
            'model' => Config::obtain('openai_model_id'),
            'temperature' => 1,
            'messages' => $conversation,
        ]);

        return $response->choices[0]->message->content ?? '';
    }
}

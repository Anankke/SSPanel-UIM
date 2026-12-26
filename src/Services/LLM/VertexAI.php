<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use function array_column;
use function implode;
use function json_decode;

final class VertexAI extends Base
{
    public function textPrompt(string $q): string
    {
        return $this->makeRequest([
            [
                'parts' => [
                    [
                        'text' => $q,
                    ],
                ],
                'role' => 'user',
            ],
        ]);
    }

    public function textPromptWithContext(array $context): string
    {
        $conversation = [];

        foreach ($context as $message) {
            $conversation[] = [
                'parts' => [
                    [
                        'text' => $message['content'],
                    ],
                ],
                'role' => $message['role'] === 'user' ? 'user' : 'model',
            ];
        }

        return $this->makeRequest($conversation);
    }

    private function makeRequest(array $conversation): string
    {
        if (Config::obtain('vertex_ai_access_token') === '') {
            throw new LLMFailed('没有填写 Vertex AI 的 Access Token');
        }

        $location = Config::obtain('vertex_ai_location');
        $host = match ($location) {
            'global' => 'aiplatform.googleapis.com',
            'us', 'eu' => 'aiplatform.' . $location . '.rep.googleapis.com',
            default => $location . '-aiplatform.googleapis.com',
        };
        $api_url = 'https://' . $host . '/v1/projects/' .
            Config::obtain('vertex_ai_project_id') . '/locations/' . $location .
            '/publishers/google/models/' . Config::obtain('vertex_ai_model_id') . ':generateContent';

        $headers = [
            'Authorization' => 'Bearer ' . Config::obtain('vertex_ai_access_token'),
            'Content-Type' => 'application/json',
        ];

        $data = [
            'contents' => $conversation,
            'generationConfig' => [
                'temperature' => 1,
                'candidateCount' => 1,
            ],
            'safetySettings' => [
                [
                    'category' => 'HARM_CATEGORY_HARASSMENT',
                    'threshold' => 'BLOCK_NONE',
                ],
                [
                    'category' => 'HARM_CATEGORY_HATE_SPEECH',
                    'threshold' => 'BLOCK_NONE',
                ],
                [
                    'category' => 'HARM_CATEGORY_SEXUALLY_EXPLICIT',
                    'threshold' => 'BLOCK_NONE',
                ],
                [
                    'category' => 'HARM_CATEGORY_DANGEROUS_CONTENT',
                    'threshold' => 'BLOCK_NONE',
                ],
            ],
        ];

        $response = json_decode($this->client->post($api_url, [
            'headers' => $headers,
            'json' => $data,
            'timeout' => 30,
        ])->getBody()->getContents(), true);

        return implode('', array_column($response['candidates'][0]['content']['parts'] ?? [], 'text'));
    }
}

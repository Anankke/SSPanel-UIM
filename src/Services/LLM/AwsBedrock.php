<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Models\Config;
use App\Services\LLMFailed;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\Credentials\Credentials;
use Aws\Handler\Guzzle\GuzzleHandler;
use function array_column;
use function array_map;
use function implode;

final class AwsBedrock extends Base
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
        if (Config::obtain('aws_bedrock_access_key_id') === '' ||
            Config::obtain('aws_bedrock_access_key_secret') === '') {
            throw new LLMFailed('没有填写 AWS Bedrock 的 Access Key ID 或 Access Key Secret');
        }

        $client = new BedrockRuntimeClient([
            'region' => Config::obtain('aws_bedrock_region'),
            'version' => 'latest',
            'credentials' => new Credentials(
                Config::obtain('aws_bedrock_access_key_id'),
                Config::obtain('aws_bedrock_access_key_secret'),
            ),
            'http_handler' => new GuzzleHandler($this->client),
        ]);

        $result = $client->converse([
            'modelId' => Config::obtain('aws_bedrock_model_id'),
            'messages' => array_map(static fn (array $message): array => [
                'role' => $message['role'],
                'content' => [['text' => $message['content']]],
            ], $conversation),
        ]);

        // Blocks of another type, such as reasoning, may come before the text.
        return implode('', array_column($result['output']['message']['content'] ?? [], 'text'));
    }
}

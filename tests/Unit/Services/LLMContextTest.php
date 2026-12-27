<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\DB;
use App\Services\LLM\Anthropic;
use App\Services\LLM\AwsBedrock;
use App\Services\LLM\Base;
use App\Services\LLM\CloudflareWorkersAI;
use App\Services\LLM\GoogleAI;
use App\Services\LLM\VertexAI;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
});

it('sends what each side wrote in the form the service asks for', function (
    string $backend,
    string $key,
    string $answer,
    string $path,
    array $headers,
    array $sent
) {
    Config::set($key, 'secret');
    $http = new MockHandler([new Response(200, [], $answer)]);
    /** @var Base $llm */
    $llm = new $backend();
    (fn () => $this->client = new Client(['handler' => $http]))->call($llm);

    $text = $llm->textPromptWithContext([
        ['role' => 'user', 'content' => 'question'],
        ['role' => 'assistant', 'content' => 'reply'],
    ]);
    $request = $http->getLastRequest();

    expect($text)->toBe('answer')
        ->and((string) $request->getUri())->toEndWith($path)
        ->and(array_map($request->getHeaderLine(...), array_keys($headers)))->toBe(array_values($headers))
        ->and(array_diff_key(
            json_decode((string) $request->getBody(), true),
            ['generationConfig' => null, 'safetySettings' => null]
        ))->toEqual($sent);
})->with([
    'Anthropic' => [
        Anthropic::class,
        'anthropic_api_key',
        '{"content":[{"type":"thinking","thinking":"","signature":"s"},{"type":"text","text":"answer"}]}',
        '/v1/messages',
        ['x-api-key' => 'secret', 'anthropic-version' => '2026-10-21'],
        [
            'model' => 'claude-haiku-5-5',
            'max_tokens' => 8192,
            'messages' => [
                ['role' => 'user', 'content' => 'question'],
                ['role' => 'assistant', 'content' => 'reply'],
            ],
        ],
    ],
    'Google AI' => [
        GoogleAI::class,
        'google_ai_api_key',
        '{"candidates":[{"content":{"role":"model","parts":[{"text":"ans"},{"text":"wer"}]}}]}',
        ':generateContent',
        ['x-goog-api-key' => 'secret'],
        ['contents' => [
            ['role' => 'user', 'parts' => [['text' => 'question']]],
            ['role' => 'model', 'parts' => [['text' => 'reply']]],
        ]],
    ],
    'Vertex AI' => [
        VertexAI::class,
        'vertex_ai_access_token',
        '{"candidates":[{"content":{"role":"model","parts":[{"text":"ans"},{"text":"wer"}]}}]}',
        ':generateContent',
        ['Authorization' => 'Bearer secret'],
        ['contents' => [
            ['role' => 'user', 'parts' => [['text' => 'question']]],
            ['role' => 'model', 'parts' => [['text' => 'reply']]],
        ]],
    ],
]);

it('asks Cloudflare and reads the answers of older and newer models', function (array $result) {
    Config::set('cf_workers_ai_account_id', 'account');
    Config::set('cf_workers_ai_api_token', 'secret');
    $http = new MockHandler([new Response(200, [], json_encode(['result' => $result]))]);
    $llm = new CloudflareWorkersAI();
    (fn () => $this->client = new Client(['handler' => $http]))->call($llm);

    expect($llm->textPrompt('question'))->toBe('answer')
        ->and((string) $http->getLastRequest()->getUri())->toEndWith('/accounts/account/ai/run/@cf/zai-org/glm-4.7-flash')
        ->and(json_decode((string) $http->getLastRequest()->getBody(), true))
        ->toBe(['messages' => [['role' => 'user', 'content' => 'question']]]);
})->with([
    'newer' => [['choices' => [['message' => ['role' => 'assistant', 'content' => 'answer']]]]],
    'older' => [['response' => 'answer']],
]);

it('asks AWS Bedrock with the key of the site, whatever the model', function () {
    Config::set('aws_bedrock_access_key_id', 'key-of-the-site');
    Config::set('aws_bedrock_access_key_secret', 'secret');
    $http = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'output' => ['message' => ['role' => 'assistant', 'content' => [
            ['reasoningContent' => ['reasoningText' => ['text' => 'hm']]],
            ['text' => 'answer'],
        ]]],
        'stopReason' => 'end_turn',
        'usage' => ['inputTokens' => 1, 'outputTokens' => 1, 'totalTokens' => 2],
        'metrics' => ['latencyMs' => 1],
    ]))]);
    $llm = new AwsBedrock();
    (fn () => $this->client = new Client(['handler' => $http]))->call($llm);

    expect($llm->textPrompt('question'))->toBe('answer');
    $request = $http->getLastRequest();

    expect((string) $request->getUri())
        ->toBe('https://bedrock-runtime.us-west-2.amazonaws.com/model/global.amazon.nova-2-lite-v1%3A0/converse')
        ->and($request->getHeaderLine('Authorization'))->toContain('Credential=key-of-the-site/')
        ->and(json_decode((string) $request->getBody(), true))
        ->toBe(['messages' => [['role' => 'user', 'content' => [['text' => 'question']]]]]);
});

it('finds the Vertex AI of each location', function (string $location, string $host) {
    Config::set('vertex_ai_access_token', 'secret');
    Config::set('vertex_ai_project_id', 'project');
    Config::set('vertex_ai_location', $location);
    $http = new MockHandler([new Response(200, [], '{"candidates":[{"content":{"parts":[{"text":"answer"}]}}]}')]);
    $llm = new VertexAI();
    (fn () => $this->client = new Client(['handler' => $http]))->call($llm);
    $llm->textPrompt('question');

    expect((string) $http->getLastRequest()->getUri())->toBe('https://' . $host . '/v1/projects/project/locations/'
        . $location . '/publishers/google/models/gemini-3.5-flash-lite:generateContent');
})->with([
    ['global', 'aiplatform.googleapis.com'],
    ['us', 'aiplatform.us.rep.googleapis.com'],
    ['asia-south1', 'asia-south1-aiplatform.googleapis.com'],
]);

it('replaces the retired models of a site that never chose one', function () {
    foreach ([
        'openai_model_id' => 'gpt-4o',
        'anthropic_model_id' => 'claude-opus-5-6',
        'vertex_ai_model_id' => 'gemini-1.5-flash-preview-0514',
        'vertex_ai_location' => 'us-central1',
    ] as $item => $value) {
        Config::set($item, $value);
    }

    (require BASE_PATH . '/db/migrations/2026122605_replace_retired_llm_models.php')->up();
    Config::reload();

    expect(array_map(Config::obtain(...), ['openai_model_id', 'anthropic_model_id', 'vertex_ai_model_id', 'vertex_ai_location']))
        ->toBe(['gpt-6-luna', 'claude-opus-5-6', 'gemini-3.5-flash-lite', 'global']);
});

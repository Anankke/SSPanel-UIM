<?php

declare(strict_types=1);

namespace App\Services\LLM;

use App\Services\LLMFailed;
use GuzzleHttp\Client;

abstract class Base
{
    protected Client $client;

    public function __construct()
    {
        $this->client = new Client();
    }

    abstract public function textPrompt(string $q): string;

    /**
     * @param list<array{role: 'user'|'assistant', content: string}> $context oldest first
     */
    public function textPromptWithContext(array $context): string
    {
        throw new LLMFailed('当前的 LLM 后端不支持多轮对话，不能用来回复工单');
    }
}

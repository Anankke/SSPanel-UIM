<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Services\LLM\Anthropic;
use App\Services\LLM\AwsBedrock;
use App\Services\LLM\Base;
use App\Services\LLM\CloudflareWorkersAI;
use App\Services\LLM\GoogleAI;
use App\Services\LLM\HuggingFace;
use App\Services\LLM\OpenAI;
use App\Services\LLM\VertexAI;
use Closure;
use Throwable;
use function error_log;
use function trim;

final class LLM
{
    public static function getBackend(): VertexAI|CloudflareWorkersAI|GoogleAI|HuggingFace|OpenAI|Anthropic|AwsBedrock
    {
        return match (Config::obtain('llm_backend')) {
            'google-ai' => new GoogleAI(),
            'vertex-ai' => new VertexAI(),
            'huggingface' => new HuggingFace(),
            'cf-workers-ai' => new CloudflareWorkersAI(),
            'anthropic' => new Anthropic(),
            'aws-bedrock' => new AwsBedrock(),
            default => new OpenAI(),
        };
    }

    /**
     * @throws LLMFailed
     */
    public static function genTextResponse(string $q): string
    {
        if ($q === '') {
            throw new LLMFailed('请填写问题');
        }

        return self::ask(static fn (Base $backend): string => $backend->textPrompt($q));
    }

    /**
     * @param list<array{role: 'user'|'assistant', content: string}> $context oldest first
     *
     * @throws LLMFailed
     */
    public static function genTextResponseWithContext(array $context): string
    {
        return self::ask(static fn (Base $backend): string => $backend->textPromptWithContext($context));
    }

    /**
     * @param Closure(Base): string $question
     */
    private static function ask(Closure $question): string
    {
        if (Config::obtain('llm_backend') === '') {
            throw new LLMFailed('没有配置 LLM 后端');
        }

        try {
            $answer = $question(self::getBackend());
        } catch (LLMFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            error_log($e->getMessage());

            throw new LLMFailed('请求 LLM 后端失败，原因见 PHP 错误日志', 0, $e);
        }

        if (trim($answer) === '') {
            throw new LLMFailed('LLM 后端没有给出回答');
        }

        return $answer;
    }
}

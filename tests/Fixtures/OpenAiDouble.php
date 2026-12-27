<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use GuzzleHttp\Psr7\Response;
use Http\Discovery\Psr18ClientDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Stands in for api.openai.com: once installed, the OpenAI client sends its requests here and gets $answer.
 */
final class OpenAiDouble implements ClientInterface, DiscoveryStrategy
{
    /**
     * @var list<array<string, mixed>>
     */
    public static array $sent = [];

    public static string $answer = 'answer';

    /**
     * What happens while the answer is being written.
     */
    public static ?Closure $meanwhile = null;

    public static function install(): void
    {
        self::$sent = [];
        self::$answer = 'answer';
        self::$meanwhile = null;
        Psr18ClientDiscovery::prependStrategy(self::class);
    }

    public static function remove(): void
    {
        Psr18ClientDiscovery::setStrategies(array_values(array_diff([...Psr18ClientDiscovery::getStrategies()], [self::class])));
    }

    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => self::class]] : [];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        self::$sent[] = json_decode((string) $request->getBody(), true);
        self::$meanwhile?->__invoke();

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-1',
            'object' => 'chat.completion',
            'created' => 0,
            'model' => 'gpt-4o',
            'choices' => [
                ['index' => 0, 'message' => ['role' => 'assistant', 'content' => self::$answer], 'finish_reason' => 'stop'],
            ],
        ]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use GuzzleHttp\Psr7\Response;
use Telegram\Bot\Exceptions\TelegramResponseException;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\TelegramRequest;
use Telegram\Bot\TelegramResponse;

/**
 * Telegram with one bot, in place of Telegram\Bot\Api
 */
final class TelegramApiSpy
{
    public const TOKEN = '123456:test-token';

    public static bool $reachable;
    public static bool $polled;
    public static ?string $refusal;
    public static string $webhookUrl;
    public static ?string $webhookSecret;

    /**
     * @var list<string>
     */
    public static array $calls;

    public function __construct(private readonly string $token)
    {
    }

    public static function install(): void
    {
        if (! class_exists('Telegram\Bot\Api', false)) {
            class_alias(self::class, 'Telegram\Bot\Api');
        }

        self::$reachable = true;
        self::$polled = false;
        self::$refusal = null;
        self::$webhookUrl = '';
        self::$webhookSecret = null;
        self::$calls = [];
    }

    public function setConnectTimeOut(int $seconds): self
    {
        return $this;
    }

    public function setTimeOut(int $seconds): self
    {
        return $this;
    }

    public function getMe(): object
    {
        $this->answer('getMe');

        return (object) ['username' => 'test_bot'];
    }

    public function getWebhookInfo(): object
    {
        $this->answer('getWebhookInfo');

        return (object) ['url' => self::$webhookUrl];
    }

    public function getUpdates(array $params, bool $dispatch): array
    {
        $this->answer('getUpdates');

        if (self::$polled) {
            self::fail(409, 'Conflict: terminated by other getUpdates request; make sure that only one bot instance is running');
        }

        return [];
    }

    public function setWebhook(array $params): bool
    {
        $this->answer('setWebhook');

        if (self::$refusal !== null) {
            self::fail(400, self::$refusal);
        }

        self::$webhookUrl = $params['url'];
        self::$webhookSecret = $params['secret_token'] ?? null;

        return true;
    }

    private function answer(string $method): void
    {
        self::$calls[] = $method;

        if (! self::$reachable) {
            throw new TelegramSDKException('cURL error 28: Connection timed out');
        }

        if ($this->token !== self::TOKEN) {
            self::fail(401, 'Unauthorized');
        }
    }

    private static function fail(int $code, string $description): never
    {
        throw TelegramResponseException::create(new TelegramResponse(
            new TelegramRequest(self::TOKEN, 'POST', 'setWebhook'),
            new Response($code, [], json_encode(['ok' => false, 'error_code' => $code, 'description' => $description]))
        ));
    }
}

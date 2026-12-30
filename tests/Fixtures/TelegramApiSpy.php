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

    /**
     * @var list<array<string, mixed>>
     */
    public static array $messages;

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
        self::$messages = [];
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

    public function sendMessage(array $params): void
    {
        $this->answer('sendMessage');
        self::$messages[] = $params;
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

    /**
     * @return list<array{string, list<array{string, string}>}>
     */
    public static function shown(): array
    {
        return array_map(self::show(...), self::$messages);
    }

    /**
     * @return array{string, list<array{string, string}>}
     */
    private static function show(array $message): array
    {
        $units = mb_convert_encoding($message['text'], 'UTF-16LE', 'UTF-8');
        $length = intdiv(strlen($units), 2);
        $formats = [];
        $taken = [];
        expect($message)->not->toHaveKey('parse_mode')
            ->and(mb_check_encoding($message['text'], 'UTF-8'))->toBeTrue()
            ->and($length)->toBeGreaterThan(0)->toBeLessThanOrEqual(4096);

        foreach (json_decode($message['entities'], true, flags: JSON_THROW_ON_ERROR) as $entity) {
            [$start, $end] = [$entity['offset'], $entity['offset'] + $entity['length']];
            $part = mb_convert_encoding(substr($units, $start * 2, $entity['length'] * 2), 'UTF-8', 'UTF-16LE');
            expect($entity['type'])->toBeIn(['bold', 'italic', 'underline', 'strikethrough', 'code', 'text_link'])
                ->and($start)->toBeGreaterThanOrEqual(0)
                ->and($entity['length'])->toBeGreaterThan(0)
                ->and($end)->toBeLessThanOrEqual($length)
                ->and($message['text'])->toContain($part);

            foreach ($taken as [$type, $from, $to]) {
                if ($start < $to && $from < $end) {
                    expect(($start >= $from && $end <= $to) || ($from >= $start && $to <= $end))->toBeTrue()
                        ->and([$type, $entity['type']])->not->toContain('code');
                }
            }

            if ($entity['type'] === 'text_link') {
                expect(filter_var($entity['url'], FILTER_VALIDATE_URL))->toMatch('~^https?://~');
            }

            $taken[] = [$entity['type'], $start, $end];
            $formats[] = [$entity['type'] . (isset($entity['url']) ? ' ' . $entity['url'] : ''), $part];
        }

        return [$message['text'], $formats];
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

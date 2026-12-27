<?php

declare(strict_types=1);

namespace Tests\Unit\Controllers\Admin\Setting;

use App\Controllers\Admin\Setting\ImController;
use App\Models\Config;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Tests\Fixtures\TelegramApiSpy;

final class ImControllerTest extends TestCase
{
    private Manager $database;

    protected function setUp(): void
    {
        TelegramApiSpy::install();

        $this->database = new Manager();
        $this->database->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $this->database->setAsGlobal();
        $this->database->bootEloquent();
        $this->database->schema()->create('config', static function ($table): void {
            $table->increments('id');
            $table->string('item');
            $table->text('value');
            $table->string('class')->default('');
            $table->unsignedTinyInteger('is_public')->default(0);
            $table->string('type')->default('string');
        });

        Config::query()->create(['item' => 'telegram_token', 'value' => '', 'type' => 'string']);
        $_ENV['baseUrl'] = 'https://example.com';
    }

    public function testSetWebhookWithoutABotTokenDoesNotAskTelegram(): void
    {
        $json = $this->setWebhook('');

        self::assertSame([], TelegramApiSpy::$calls);
        self::assertSame(['ret' => 0, 'msg' => '请先填写 Bot Token'], $json);
    }

    public static function unusableSecrets(): iterable
    {
        yield 'empty' => ['', 'string'];
        yield 'not a string' => ['1', 'int'];
    }

    #[DataProvider('unusableSecrets')]
    public function testSetWebhookMakesASecretInPlaceOfAnUnusableOne(string $value, string $type): void
    {
        Config::query()->create(['item' => 'telegram_webhook_token', 'value' => $value, 'type' => $type]);

        self::assertSame(1, $this->setWebhook()['ret']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', TelegramApiSpy::$webhookSecret);
        self::assertSame(TelegramApiSpy::$webhookSecret, Config::query()->where('item', 'telegram_webhook_token')->value('value'));
    }

    public function testSetWebhookUsesProvisionedSecret(): void
    {
        Config::query()->create(['item' => 'telegram_webhook_token', 'value' => 'webhook-secret', 'type' => 'string']);

        $json = $this->setWebhook();

        self::assertSame('https://example.com/callback/telegram', TelegramApiSpy::$webhookUrl);
        self::assertSame('webhook-secret', TelegramApiSpy::$webhookSecret);
        self::assertSame(1, $json['ret']);
    }

    public function testSetWebhookUsesTheCallbackAddress(): void
    {
        $env = $_ENV;
        $urls = [];

        foreach (['https://hooks.example', '', null] as $_ENV['callbackUrl']) {
            $this->setWebhook();
            $urls[] = TelegramApiSpy::$webhookUrl;
        }

        $_ENV = $env;

        self::assertSame([
            'https://hooks.example/callback/telegram',
            'https://example.com/callback/telegram',
            'https://example.com/callback/telegram',
        ], $urls);
    }

    private function setWebhook(string $bot_token = TelegramApiSpy::TOKEN): array
    {
        Config::reload();

        return $this->json($this->controller()->setWebhook(
            $this->request(['bot_token' => $bot_token]),
            $this->response(),
            ['type' => 'telegram'],
        ));
    }

    private function controller(): ImController
    {
        return (new \ReflectionClass(ImController::class))->newInstanceWithoutConstructor();
    }

    private function request(array $params): ServerRequest
    {
        $factory = new HttpFactory();
        $request = (new DecoratedServerRequestFactory($factory))
            ->createServerRequest('POST', '/admin/setting/im/telegram/webhook');

        return $request->withParsedBody($params);
    }

    private function response(): Response
    {
        $factory = new HttpFactory();

        return (new DecoratedResponseFactory($factory, $factory))->createResponse();
    }

    private function json(Response $response): array
    {
        $response->getBody()->rewind();

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}

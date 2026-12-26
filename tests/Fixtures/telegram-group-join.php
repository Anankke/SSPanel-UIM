<?php

declare(strict_types=1);

use App\Models\Config;
use App\Services\Bot\Telegram\Message;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Capsule\Manager;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Telegram\Bot\Objects\Message as TelegramMessage;

require_once __DIR__ . '/../../vendor/autoload.php';

$database = new Manager();
$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$database->setAsGlobal();
$database->bootEloquent();
$database->schema()->create('config', static function ($table): void {
    $table->increments('id');
    $table->string('item');
    $table->text('value');
    $table->string('class')->default('');
    $table->unsignedTinyInteger('is_public')->default(0);
    $table->string('type');
});

(new Config())->insert([
    ['item' => 'telegram_bot', 'value' => 'panel_bot', 'type' => 'string'],
    ['item' => 'allow_to_join_new_groups', 'value' => '0', 'type' => 'bool'],
    ['item' => 'group_id_allowed_to_join', 'value' => $argv[1], 'type' => 'array'],
]);

$history = [];
$stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"ok":true,"result":true}')]));
$stack->push(Middleware::history($history));

new Message(
    new Api('123456:test-token', false, new GuzzleHttpClient(new Client(['handler' => $stack]))),
    new TelegramMessage([
        'message_id' => 1,
        'chat' => ['id' => -1001234567890, 'type' => 'supergroup'],
        'new_chat_members' => [
            ['id' => 123456, 'is_bot' => true, 'first_name' => 'Panel', 'username' => 'panel_bot'],
        ],
    ])
);

foreach ($history as $transaction) {
    echo basename($transaction['request']->getUri()->getPath());
}

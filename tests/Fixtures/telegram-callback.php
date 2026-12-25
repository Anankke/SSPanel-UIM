<?php

declare(strict_types=1);

// Presses a button of the bot: argv is the chat ID, the callback data and the Telegram ID of the bound user.
// Prints the user before and after and what the bot sent.

use App\Models\Config;
use App\Models\User;
use App\Services\Bot\Telegram\Callback;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Telegram\Bot\Objects\CallbackQuery;

require_once __DIR__ . '/../bootstrap.php';

App\Services\DB::init();
App\Services\DB::connection()->beginTransaction();
importTestSettings();
Config::set('telegram_group_quiet', 0);
Config::set('enable_checkin', 1);

[, $chat, $data, $bound] = $argv;
$user = paymentUser('0');
$user->passwd = bin2hex(random_bytes(8));
$user->im_type = App\Services\IM\ImType::Telegram->value;
$user->im_value = $bound;
$user->save();
$before = User::find($user->id)->only(['passwd', 'uuid', 'last_check_in_time']);

$history = [];
$stack = HandlerStack::create(static fn () => GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], '{"ok":true,"result":true}')));
$stack->push(Middleware::history($history));
$error = null;

try {
    new Callback(
        new Api('123456:test-token', false, new GuzzleHttpClient(new Client(['handler' => $stack]))),
        new CallbackQuery([
            'id' => '1',
            'from' => ['id' => 42, 'first_name' => 'A', 'last_name' => 'B', 'username' => 'ab'],
            'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => (int) $chat]],
            'data' => $data,
        ])
    );
} catch (Throwable $e) {
    $error = $e->getMessage();
}

echo json_encode([
    'error' => $error,
    'before' => $before,
    'after' => User::find($user->id)->only(['passwd', 'uuid', 'last_check_in_time']),
    'sent' => array_map(static fn (array $call): string => basename($call['request']->getUri()->getPath()), $history),
]);
App\Services\DB::connection()->rollBack();

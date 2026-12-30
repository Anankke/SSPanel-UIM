<?php

declare(strict_types=1);

// Presses a button of the bot: argv is the chat ID, the callback data, the Telegram ID of the bound user, settings and changes to $_ENV as JSON.
// Prints the user before and after and what the bot sent.

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\LoginIp;
use App\Models\OnlineLog;
use App\Models\SubscribeLog;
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

$_ENV = [...$_ENV, ...json_decode($argv[5] ?? '{}', true)];
App\Services\DB::init();
App\Services\DB::connection()->beginTransaction();
importTestSettings();
Config::set('telegram_group_quiet', 0);
Config::set('enable_checkin', 1);

foreach (json_decode($argv[4] ?? '{}', true) as $item => $value) {
    Config::set($item, $value);
}

[, $chat, $data, $bound] = $argv;
$user = paymentUser('0');
$user->passwd = bin2hex(random_bytes(8));
$user->im_type = App\Services\IM\ImType::Telegram->value;
$user->im_value = $bound;
$user->save();
LoginIp::query()->insert(['userid' => $user->id, 'ip' => '192.0.2.1', 'datetime' => time(), 'type' => 0]);
OnlineLog::query()->insert(['user_id' => $user->id, 'ip' => '::ffff:192.0.2.1', 'node_id' => 1, 'first_time' => time(), 'last_time' => time()]);
SubscribeLog::query()->insert([
    'user_id' => $user->id, 'type' => 'clash', 'request_ip' => '192.0.2.1', 'request_user_agent' => 'test', 'request_time' => time(),
]);
$fields = ['passwd', 'uuid', 'method', 'last_check_in_time'];
$before = User::find($user->id)->only($fields);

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
    'after' => User::find($user->id)->only($fields),
    'invite' => (new InviteCode())->where('user_id', $user->id)->pluck('code')->all(),
    'sent' => array_map(static fn (array $call): string => basename($call['request']->getUri()->getPath()), $history),
    'bodies' => array_map(static fn (array $call): string => urldecode((string) $call['request']->getBody()), $history),
    'raw' => array_map(static fn (array $call): string => (string) $call['request']->getBody(), $history),
]);
App\Services\DB::connection()->rollBack();

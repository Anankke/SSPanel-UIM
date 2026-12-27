<?php

declare(strict_types=1);

// Someone with an account adds the bot to a group or sends /ping there: argv is join or ping, whether he is an admin, whether he
// has ever written to the bot, and settings as JSON. Prints what the bot did and what the settings page offers.

use App\Models\User;
use App\Services\Bot\Telegram\Commands\PingCommand;
use App\Services\Bot\Telegram\Message;
use App\Services\Cache;
use App\Services\DB;
use App\Services\IM\ImType;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Telegram\Bot\Objects\Update;

require_once __DIR__ . '/../bootstrap.php';

DB::init();
DB::connection()->beginTransaction();
importTestSettings();
[, $action, $admin, $reachable] = $argv;

foreach (['telegram_bot' => 'panel_bot', ...json_decode($argv[4], true)] as $item => $value) {
    siteSetting($item, $value);
}

$user = paymentUser('0');
$user->bindIM(ImType::Telegram, '42');
User::query()->where('id', $user->id)->update(['is_admin' => (int) $admin]);
$redis = (new Cache())->initRedis();
$redis->del('telegram_group');
$did = [];
$telegram = static function (RequestInterface $request) use (&$did, $reachable) {
    $method = basename($request->getUri()->getPath());
    parse_str($request->getBody() . $request->getUri()->getQuery(), $sent);

    if ($method === 'sendMessage' && $sent['chat_id'] === '42' && ! $reachable) {
        return Create::promiseFor(new Response(403, [], '{"ok":false,"error_code":403,"description":"Forbidden"}'));
    }

    if ($method !== 'sendChatAction') {
        $did[] = [$method, $sent['chat_id'], $sent['text'] ?? ''];
    }

    return Create::promiseFor(new Response(200, [], '{"ok":true,"result":true}'));
};
$bot = new Api('123456:test-token', false, new GuzzleHttpClient(new Client(['handler' => $telegram])));
$update = new Update(['update_id' => 1, 'message' => [
    'message_id' => 1,
    'date' => time(),
    'chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Panel <b>'],
    'from' => ['id' => 42, 'is_bot' => false, 'first_name' => 'A'],
    ...($action === 'join' ? ['new_chat_members' => [
        ['id' => 123456, 'is_bot' => true, 'first_name' => 'Panel', 'username' => 'panel_bot'],
    ]] : ['text' => '/ping', 'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 5]]]),
]]);

if ($action === 'join') {
    new Message($bot, $update->message);
} else {
    $bot->addCommand(new PingCommand());
    $bot->processCommand($update);
}

echo json_encode(['did' => $did, 'offer' => json_decode((string) $redis->get('telegram_group'), true)]);
$redis->del('telegram_group');
DB::connection()->rollBack();

<?php

declare(strict_types=1);

// Sends /start messages to the bot: argv is the type of the chat, the messages as JSON, each [Telegram ID of the sender, text], and settings as JSON.
// In a text, {code} is a fresh code of the user, {expired} one whose time is over and {nobody} one of a deleted user. Telegram 7 is bound to someone else,
// and 8 is the ID someone has in Discord.
// Prints what the user and the others are bound to before and after, what the bot sent and whether the fresh code is still there.

use App\Models\User;
use App\Services\Bot\Telegram\Commands\StartCommand;
use App\Services\Cache;
use App\Services\DB;
use App\Services\IM\ImType;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Telegram\Bot\Objects\Update;

require_once __DIR__ . '/../bootstrap.php';

DB::init();
DB::connection()->beginTransaction();
importTestSettings();

foreach (json_decode($argv[3], true) as $item => $value) {
    siteSetting($item, $value);
}

$user = paymentUser('0');
$user->email = 'first_last_' . $user->id . '@example.com';
$user->save();
$others = [paymentUser('0'), paymentUser('0')];
$others[0]->bindIM(ImType::Telegram, '7');
$others[1]->bindIM(ImType::Discord, '8');
$bound = static fn (): array => array_map(
    static fn (User $user): array => array_values(User::find($user->id)->only(['im_type', 'im_value'])),
    [$user, ...$others]
);
$before = $bound();

$redis = (new Cache())->initRedis();
$codes = [];

foreach (['{code}' => $user->id, '{expired}' => $user->id, '{nobody}' => $user->id + 1000] as $name => $id) {
    $codes[$name] = bin2hex(random_bytes(16));
    $redis->setex('telegram_bind:' . $codes[$name], 600, $id);
}

$redis->pexpire('telegram_bind:' . $codes['{expired}'], 1);
usleep(20000);

$history = [];
$stack = HandlerStack::create(static fn () => Create::promiseFor(new Response(200, [], '{"ok":true,"result":true}')));
$stack->push(Middleware::history($history));
$bot = new Api('123456:test-token', false, new GuzzleHttpClient(new Client(['handler' => $stack])));
$bot->addCommand(new StartCommand());

foreach (json_decode($argv[2], true) as [$sender, $text]) {
    $text = strtr($text, $codes);
    $bot->processCommand(new Update(['update_id' => 1, 'message' => [
        'message_id' => 1, 'date' => time(), 'text' => $text,
        'chat' => ['id' => $argv[1] === 'private' ? $sender : -100, 'type' => $argv[1]],
        'from' => ['id' => $sender, 'is_bot' => false, 'first_name' => 'A'],
        'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => strcspn($text, ' ')]],
    ]]));
}

$sent = [];

foreach ($history as $call) {
    if (basename($call['request']->getUri()->getPath()) === 'sendMessage') {
        parse_str((string) $call['request']->getBody(), $sent[]);
    }
}

echo json_encode([
    'email' => $user->email,
    'before' => $before,
    'after' => $bound(),
    'sent' => $sent,
    'left' => $redis->exists('telegram_bind:' . $codes['{code}']) === 1,
]);
$redis->del(array_map(static fn (string $code): string => 'telegram_bind:' . $code, array_values($codes)));
DB::connection()->rollBack();

<?php

declare(strict_types=1);

// Runs what argv names for a user who gets notices in Telegram, while api.telegram.org cannot be reached.

use App\Models\Config;
use App\Models\LoginIp;
use App\Models\SubscribeLog;
use App\Models\User;
use App\Services\DB;
use App\Services\IM\ImType;

require_once __DIR__ . '/../bootstrap.php';

DB::init();
DB::connection()->beginTransaction();
ini_set('error_log', '/dev/stderr');
importTestSettings();

$settings = ['telegram_token' => '123456:bot-secret', 'notify_new_login' => 1, 'notify_new_subscribe' => 1, 'login_log' => 1, 'telegram_unbind_kick_member' => 1, 'telegram_chatid' => -100];

foreach ($settings as $item => $value) {
    Config::set($item, $value);
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$user = paymentUser('0');
$user->im_type = ImType::Telegram->value;
$user->im_value = '42';
$user->contact_method = 2;
$user->save();

match ($argv[1]) {
    'login' => (new LoginIp())->collectLoginIP('192.0.2.1', 0, $user->id),
    'subscribe' => (new SubscribeLog())->add($user, 'clash', 'test'),
    'unbind' => print(json_encode([$user->unbindIM(), User::find($user->id)->im_value])),
};
DB::connection()->rollBack();

<?php

declare(strict_types=1);

// One of the processes that race() starts: waits for the starting shot, does one thing and says how it went.

use App\Controllers\Admin\OrderController as AdminOrderController;
use App\Controllers\Admin\TicketController as AdminTicketController;
use App\Controllers\Admin\WithdrawalController;
use App\Controllers\User\InviteController;
use App\Controllers\User\InvoiceController;
use App\Controllers\User\MoneyController;
use App\Controllers\User\OrderController;
use App\Controllers\User\TicketController;
use App\Models\Node;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Gateway\Epay;
use App\Services\Node\NodeService;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Tests\Fixtures\OpenAiDouble;

require __DIR__ . '/../bootstrap.php';

[, $start, $action, $user_id, $target] = $argv;
$text = $argv[5] ?? '';

DB::init();
OpenAiDouble::install();
$GLOBALS['user'] = (new User())->find($user_id);
$factory = new HttpFactory();
$request = (new DecoratedServerRequestFactory($factory))->createServerRequest('POST', '/')->withParsedBody([
    'product_id' => $target,
    'invoice_id' => $target,
    'coupon' => $text,
    'comment' => $text,
    'giftcard' => $target,
    'amount' => $target,
    'method' => $text,
    'account' => 'racer',
    'reason' => 'racer',
]);
$response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

usleep((int) max(0, ((float) $start - microtime(true)) * 1_000_000));
shippedSettings(['auto_detect_ban_number' => '10']);
ob_start();

$result = match ($action) {
    'buy' => (new OrderController())->product($request, $response, []),
    'balance' => (new InvoiceController())->payBalance($request, $response, []),
    'cancel' => (new AdminOrderController())->cancel($request, $response, ['id' => $target]),
    'notify' => (new Epay())->postPayment($target),
    'cron' => Cron::processOrderActivation(),
    'redeem' => (new MoneyController())->applyGiftCard($request, $response, []),
    'user-reply' => (new TicketController())->reply($request, $response, ['id' => $target]),
    'admin-reply' => (new AdminTicketController())->reply($request, $response, ['id' => $target]),
    'llm-reply' => (new AdminTicketController())->llmReply($request, $response, ['id' => $target]),
    'detect' => NodeService::recordAuditHit((new Node())->forceFill(['id' => $target]), (int) $user_id, 1),
    'audit' => Cron::processAuditBans(),
    'withdraw' => (new InviteController())->withdraw($request, $response, []),
    'transfer' => (new InviteController())->transfer($request, $response, []),
    'pay' => (new WithdrawalController())->pay($request, $response, ['id' => $target]),
    'reject' => (new WithdrawalController())->reject($request, $response, ['id' => $target]),
    'ban' => AccountStanding::ban((int) $user_id, $target),
};

ob_end_clean();

$done = $result === null
    || $result->hasHeader('HX-Redirect')
    || $result->hasHeader('HX-Refresh')
    || str_contains((string) $result->getBody(), '"ret":1');

echo $done ? 'done' : 'refused';

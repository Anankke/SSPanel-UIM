<?php

declare(strict_types=1);

use App\Controllers\Admin\OrderController as AdminOrderController;
use App\Controllers\Admin\TicketController as AdminTicketController;
use App\Controllers\Admin\WithdrawalController;
use App\Controllers\User\InviteController;
use App\Controllers\User\InvoiceController;
use App\Controllers\User\MoneyController;
use App\Controllers\User\OrderController;
use App\Controllers\User\TicketController;
use App\Models\EmailQueue;
use App\Models\Node;
use App\Models\Paylist;
use App\Models\User;
use App\Services\AccountStanding;
use App\Services\Bot\Telegram\Callback;
use App\Services\Cron;
use App\Services\DB;
use App\Services\Gateway\Epay;
use App\Services\MFA\TOTP;
use App\Services\Node\AuditHit;
use App\Services\Node\NodeService;
use App\Services\Node\TrafficDelta;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Telegram\Bot\Api;
use Telegram\Bot\HttpClients\GuzzleHttpClient;
use Telegram\Bot\Objects\CallbackQuery;
use Tests\Fixtures\OpenAiDouble;

require __DIR__ . '/../bootstrap.php';

[, $action, $user_id, $target] = $argv;
$text = $argv[4] ?? '';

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
    'note' => 'racer',
    'reason' => 'racer',
    'part' => 'full',
]);
$response = (new DecoratedResponseFactory($factory, $factory))->createResponse();

function reportTraffic(Node $node, array $user_ids): void
{
    $deltas = array_map(static fn (string $id): TrafficDelta => new TrafficDelta((int) $id, 10, 20), $user_ids);

    for ($i = 0; $i < 10; $i++) {
        NodeService::recordTraffic($node, $deltas);
    }
}

function askBotForInvite(User $user): void
{
    $client = new Client(['handler' => static fn () => Create::promiseFor(new Response(200, [], '{"ok":true,"result":true}'))]);

    new Callback(new Api('123456:test-token', false, new GuzzleHttpClient($client)), new CallbackQuery([
        'id' => '1',
        'from' => ['id' => (int) $user->im_value, 'first_name' => 'A', 'last_name' => 'B', 'username' => 'ab'],
        'message' => ['message_id' => 1, 'date' => time(), 'chat' => ['id' => (int) $user->im_value]],
        'data' => 'user.invite.get',
    ]));
}

$total = $action === 'notify' ? Paylist::query()->where('tradeno', $target)->sole()->total : '';

echo "ready\n";
usleep((int) max(0, ((float) fgets(STDIN) - microtime(true)) * 1_000_000));
shippedSettings(['auto_detect_ban_number' => '10', 'enable_detect_ban' => '1']);
ob_start();

$result = match ($action) {
    'buy' => (new OrderController())->product($request, $response, []),
    'balance' => (new InvoiceController())->payBalance($request, $response, []),
    'cancel' => (new AdminOrderController())->cancel($request, $response, ['id' => $target]),
    'notify' => (new Epay())->postPayment($target, $total),
    'cron' => Cron::processOrderActivation(),
    'renew' => Cron::renewPlans(),
    'refund' => (new AdminOrderController())->refund($request, $response, ['id' => $target]),
    'redeem' => (new MoneyController())->applyGiftCard($request, $response, []),
    'user-reply' => (new TicketController())->reply($request, $response, ['id' => $target]),
    'admin-reply' => (new AdminTicketController())->reply($request, $response, ['id' => $target]),
    'llm-reply' => (new AdminTicketController())->llmReply($request, $response, ['id' => $target]),
    'detect' => NodeService::recordAuditHits((new Node())->forceFill(['id' => $target]), [new AuditHit((int) $user_id, 1)]),
    'audit' => Cron::processAuditBans(),
    'traffic' => reportTraffic((new Node())->find($target), explode(',', $text)),
    'withdraw' => (new InviteController())->withdraw($request, $response, []),
    'transfer' => (new InviteController())->transfer($request, $response, []),
    'invite' => (new InviteController())->add($request, $response, []),
    'invite-bot' => askBotForInvite($GLOBALS['user']),
    'pay' => (new WithdrawalController())->pay($request, $response, ['id' => $target]),
    'reject' => (new WithdrawalController())->reject($request, $response, ['id' => $target]),
    'ban' => AccountStanding::ban((int) $user_id, $target),
    'code' => TOTP::assertHandle($GLOBALS['user'], $text)['ret'] === 1 ? null : $response,
    'wrong-code' => TOTP::assertHandle($GLOBALS['user'], $text)['msg'] === '验证码错误' ? null : $response,
    'add-code' => TOTP::registerHandle($GLOBALS['user'], $text)['ret'] === 1 ? null : $response,
    'hold' => (new EmailQueue())->forceFill(['id' => $target, 'array' => $text])->hold(time() + 120) ? null : $response,
};

ob_end_clean();

$done = $result === null
    || $result->hasHeader('HX-Redirect')
    || $result->hasHeader('HX-Refresh')
    || str_contains((string) $result->getBody(), '"ret":1');

echo $done ? 'done' : 'refused';

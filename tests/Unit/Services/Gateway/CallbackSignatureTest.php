<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Models\SysLog;
use App\Services\DB;
use App\Services\Exchange;
use App\Services\Gateway\Base;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\Epay;
use App\Services\Gateway\PayPal;
use App\Services\Gateway\Smogate;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Stripe\WebhookSignature;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->query = $_GET;
});

afterEach(function () {
    $_GET = $this->query;
    DB::connection()->rollBack();
});

dataset('empty_keys', ['empty' => [''], 'spaces' => ['  '], 'full-width space' => ['　']]);

function callbackPaylist(string $gateway): Paylist
{
    $user = paymentUser('0');
    $paylist = new Paylist();
    $paylist->userid = $user->id;
    $paylist->total = '100';
    $paylist->invoice_id = paymentInvoice($user, '100')->id;
    $paylist->tradeno = bin2hex(random_bytes(8));
    $paylist->gateway = $gateway;
    $paylist->save();

    return $paylist;
}

function callbackSend(Base $gateway, string $body = '', array $headers = []): ResponseInterface
{
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/payment/notify/' . $gateway::_name())
        ->withBody(Utils::streamFor($body));

    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }

    return $gateway->notify($request, (new DecoratedResponseFactory($factory, $factory))->createResponse(), []);
}

function callbackEpay(string $tradeNo, string $key, string $money = '100'): string
{
    $params = ['money' => $money, 'out_trade_no' => $tradeNo, 'pid' => '1000', 'trade_status' => 'TRADE_SUCCESS'];
    $_GET = [
        ...$params,
        'sign' => hash('sha256', "money={$money}&out_trade_no={$tradeNo}&pid=1000&trade_status=TRADE_SUCCESS" . $key),
        'sign_type' => 'SHA256',
    ];

    return (string) callbackSend(new Epay())->getBody();
}

function callbackStripe(string $tradeNo, string $secret, int $amount = 1406, string $currency = 'usd'): int
{
    $payload = json_encode([
        'id' => 'evt_test',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => [
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount_received' => $amount,
            'currency' => $currency,
            'metadata' => ['trade_no' => $tradeNo],
        ]],
    ]);

    return callbackSend(new Stripe(), $payload, [
        'Stripe-Signature' => WebhookSignature::generateSignatureHeader($payload, $secret),
    ])->getStatusCode();
}

/**
 * A PayPal that knows one webhook and says SUCCESS to a notification that is posted back as its documentation asks:
 * https://developer.paypal.com/api/webhooks/v1/verify-webhook-signature-post
 */
function callbackPaypal(string $tradeNo, array $headers, string $webhook): int
{
    $event = '{"id": "WH-1", "event_type": "PAYMENT.CAPTURE.COMPLETED", "summary": "a\/b \u00e9", "resource": '
        . '{"status": "COMPLETED", "invoice_id": "' . $tradeNo . '", "amount": {"value": "14.06", "currency_code": "USD"}}}';
    $transmission = [
        'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
        'PAYPAL-CERT-URL' => 'https://api.paypal.com/v1/notifications/certs/CERT-1',
        'PAYPAL-TRANSMISSION-ID' => 'b2384410-f8d2-11ef-a0a9-37ea9ae0a5aa',
        'PAYPAL-TRANSMISSION-SIG' => 'c2lnbmF0dXJl',
        'PAYPAL-TRANSMISSION-TIME' => '2026-12-25T06:00:00Z',
    ];
    $posted_back = [
        'auth_algo' => 'SHA256withRSA',
        'cert_url' => 'https://api.paypal.com/v1/notifications/certs/CERT-1',
        'transmission_id' => 'b2384410-f8d2-11ef-a0a9-37ea9ae0a5aa',
        'transmission_sig' => 'c2lnbmF0dXJl',
        'transmission_time' => '2026-12-25T06:00:00Z',
        'webhook_id' => '8PT597110X687430L',
    ];
    $paypal = static function (RequestInterface $request) use ($event, $posted_back, $webhook): PromiseInterface {
        $body = (string) $request->getBody();
        $sent = json_decode($body, true) ?? [];
        unset($sent['webhook_event']);
        ksort($sent);

        return Create::promiseFor(new Response(200, [], match ($request->getUri()->getPath()) {
            '/v1/oauth2/token' => '{"access_token":"token","token_type":"Bearer"}',
            '/v1/notifications/webhooks' => json_encode(['webhooks' => [
                ['id' => '0EH40505U7160970P', 'url' => 'https://other.example.com/payment/notify/paypal'],
                ['id' => '8PT597110X687430L', 'url' => $webhook],
            ]]),
            '/v1/notifications/verify-webhook-signature' => $sent === $posted_back && str_contains($body, $event)
                ? '{"verification_status":"SUCCESS"}'
                : '{"verification_status":"FAILURE"}',
        }));
    };

    return callbackSend(
        new PayPal(new Exchange(), new Client(['handler' => $paypal])),
        $event,
        array_filter($headers + $transmission)
    )->getStatusCode();
}

function callbackPaid(Paylist $paylist): array
{
    return [
        (new Paylist())->find($paylist->id)->status,
        (new Invoice())->find($paylist->invoice_id)->status,
    ];
}

it('accepts an EPay notification signed with the merchant key', function () {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');

    expect(callbackEpay($paylist->tradeno, 'merchant-key'))->toBe('success')
        ->and(callbackPaid($paylist))->toBe([1, 'paid_gateway']);
});

it('refuses EPay notifications while the merchant key is empty', function (string $key) {
    Config::set('epay_key', $key);
    $paylist = callbackPaylist('EPay Alipay');

    expect(callbackEpay($paylist->tradeno, $key))->toBe('failed')
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with('empty_keys');

it('refuses Smogate notifications while the app secret is empty', function (string $key) {
    $data = ['out_trade_no' => 'test', 'total_amount' => '100'];

    Config::set('smogate_app_secret', 'app-secret');
    expect((new Smogate())->verify($data, md5('out_trade_no=test&total_amount=100app-secret')))->toBeTrue();

    Config::set('smogate_app_secret', $key);
    expect((new Smogate())->verify($data, md5('out_trade_no=test&total_amount=100' . $key)))->toBeFalse();
})->with('empty_keys');

it('accepts a Stripe event signed with the endpoint secret', function () {
    Config::set('stripe_endpoint_secret', 'whsec_test');
    $paylist = callbackPaylist('Stripe');

    expect(callbackStripe($paylist->tradeno, 'whsec_test'))->toBe(204)
        ->and(callbackPaid($paylist))->toBe([1, 'paid_gateway']);
});

it('refuses Stripe events while the endpoint secret is empty', function (string $secret) {
    Config::set('stripe_endpoint_secret', $secret);
    $paylist = callbackPaylist('Stripe');

    expect(callbackStripe($paylist->tradeno, $secret))->toBe(400)
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with('empty_keys');

it('refuses Cryptomus notifications while the API key is empty', function (string $key) {
    $data = ['additional_data' => '{"tradeno":"test"}', 'is_final' => true, 'status' => 'paid'];
    $signed = static fn (string $key): array => [
        ...$data,
        'sign' => md5(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $key),
    ];
    // notify() 直接读 php://input，命令行下喂不进数据
    $verify = new ReflectionMethod(Cryptomus::class, 'hashEqual');

    Config::set('cryptomus_api_key', 'api-key');
    expect($verify->invoke(new Cryptomus(), $signed('api-key')))->toBeTrue();

    Config::set('cryptomus_api_key', $key);
    expect($verify->invoke(new Cryptomus(), $signed($key)))->toBeFalse()
        ->and($verify->invoke(new Cryptomus(), $signed('')))->toBeFalse();
})->with('empty_keys');

it('compares the amount of a payment', function (string $money, array $paid) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');
    $paylist->update(['asked_amount' => '100', 'asked_currency' => 'CNY']);

    callbackEpay($paylist->tradeno, 'merchant-key', $money);

    expect(callbackPaid($paylist))->toBe($paid)
        ->and((new SysLog())->where('message', 'like', '%' . $paylist->tradeno . '%')->exists())->toBe($paid[0] === 0);
})->with([
    ['100.00', [1, 'paid_gateway']],
    ['0.01', [0, 'unpaid']],
]);

it('compares the currency of a payment', function (int $amount, string $currency, array $paid) {
    Config::set('stripe_endpoint_secret', 'whsec_test');
    $paylist = callbackPaylist('Stripe');
    $paylist->update(['asked_amount' => '1406', 'asked_currency' => 'USD']);

    callbackStripe($paylist->tradeno, 'whsec_test', $amount, $currency);

    expect(callbackPaid($paylist))->toBe($paid);
})->with([
    [1406, 'usd', [1, 'paid_gateway']],
    [1406, 'jpy', [0, 'unpaid']],
    [1, 'usd', [0, 'unpaid']],
]);

it('checks the parameters of an EPay notification', function (array $params) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');
    $params += ['out_trade_no' => $paylist->tradeno, 'trade_status' => 'TRADE_SUCCESS'];
    ksort($params);
    $_GET = [...$params, 'sign' => hash('sha256', urldecode(http_build_query($params)) . 'merchant-key')];

    expect((string) callbackSend(new Epay())->getBody())->toBe('failed')
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with([
    'value' => [['name' => 'a&b']],
    'name' => [['name=a&b' => 'c']],
    'notify_url' => [['notify_url' => 'https://example.com/']],
]);

it('settles a PayPal notification that PayPal confirms', function (array $headers, ?string $webhook, int $status, array $paid) {
    Config::set('paypal_client_id', 'test-id');
    Config::set('paypal_client_secret', 'test-secret');
    $paylist = callbackPaylist('PayPal');
    $paylist->update(['asked_amount' => '14.06', 'asked_currency' => 'USD']);

    expect(callbackPaypal($paylist->tradeno, $headers, $webhook ?? PayPal::getCallbackUrl()))->toBe($status)
        ->and(callbackPaid($paylist))->toBe($paid);
})->with([
    'as PayPal sends it' => [[], null, 204, [1, 'paid_gateway']],
    'another signature' => [['PAYPAL-TRANSMISSION-SIG' => 'b3RoZXI='], null, 400, [0, 'unpaid']],
    'no signature' => [['PAYPAL-TRANSMISSION-SIG' => ''], null, 400, [0, 'unpaid']],
    // PayPal sends it again after an answer that is no 2xx.
    'webhook not set up for this site' => [[], 'https://example.org/payment/notify/paypal', 503, [0, 'unpaid']],
]);

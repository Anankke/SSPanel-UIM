<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Services\DB;
use App\Services\Gateway\Base;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\Epay;
use App\Services\Gateway\Smogate;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Utils;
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

function callbackEpay(string $tradeNo, string $key): string
{
    $params = ['out_trade_no' => $tradeNo, 'pid' => '1000', 'trade_status' => 'TRADE_SUCCESS'];
    $_GET = [
        ...$params,
        'sign' => hash('sha256', "out_trade_no={$tradeNo}&pid=1000&trade_status=TRADE_SUCCESS" . $key),
        'sign_type' => 'SHA256',
    ];

    return (string) callbackSend(new Epay())->getBody();
}

function callbackStripe(string $tradeNo, string $secret): int
{
    $payload = json_encode([
        'id' => 'evt_test',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => [
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'metadata' => ['trade_no' => $tradeNo],
        ]],
    ]);

    return callbackSend(new Stripe(), $payload, [
        'Stripe-Signature' => WebhookSignature::generateSignatureHeader($payload, $secret),
    ])->getStatusCode();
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

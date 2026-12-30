<?php

declare(strict_types=1);

use Alipay\OpenAPISDK\ApiException;
use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Models\SysLog;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\DB;
use App\Services\Gateway\AlipayF2F;
use App\Services\Gateway\Base;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\Epay;
use App\Services\Gateway\PayPal;
use App\Services\Gateway\Smogate;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
});

afterEach(function () {
    DB::connection()->rollBack();
});

function paymentAttempt(User $user, Invoice $invoice, string $total, string $gateway = 'Test'): Paylist
{
    $paylist = new Paylist();
    $paylist->userid = $user->id;
    $paylist->total = $total;
    $paylist->invoice_id = $invoice->id;
    $paylist->tradeno = bin2hex(random_bytes(8));
    $paylist->gateway = $gateway;
    $paylist->save();

    return $paylist;
}

function epayCheckout(User $user, Invoice $invoice): void
{
    paymentSetting('epay_sign_type', 'sha256');
    $GLOBALS['user'] = $user;

    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/user/payment/purchase/epay')
        ->withParsedBody(['invoice_id' => (string) $invoice->id, 'type' => 'alipay', 'redir' => '']);
    (new Epay())->purchase($request, (new DecoratedResponseFactory($factory, $factory))->createResponse(), []);

    unset($GLOBALS['user']);
}

function paymentGateway(): Base
{
    return new class() extends Base {
        public function purchase(ServerRequest $request, Response $response, array $args): ResponseInterface
        {
            return $response;
        }

        public function notify(ServerRequest $request, Response $response, array $args): ResponseInterface
        {
            return $response;
        }

        public static function _name(): string
        {
            return 'test';
        }

        public static function _enable(): bool
        {
            return false;
        }

        public static function _readableName(): string
        {
            return 'Test';
        }

        public static function getPurchaseHTML(): string
        {
            return '';
        }
    };
}

it('settles nothing without an amount', function (string $currency) {
    $user = paymentUser('0');
    $paylist = paymentAttempt($user, paymentInvoice($user, '100'), '100');

    paymentGateway()->postPayment($paylist->tradeno, '', $currency);

    expect((new Paylist())->find($paylist->id)->status)->toBe(0)
        ->and((new SysLog())->where('message', 'like', '%' . $paylist->tradeno . '%')->exists())->toBeTrue();
})->with(['CNY', 'USD']);

it('marks the invoice paid on the first notification', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');
    $paylist = paymentAttempt($user, $invoice, '100');

    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);

    expect((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway')
        ->and((new Paylist())->find($paylist->id)->status)->toBe(1)
        ->and((new User())->find($user->id)->money)->toBe(0.0);
});

it('credits the amount paid above the invoice price only once when the notification repeats', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '70', 'partially_paid');
    $paylist = paymentAttempt($user, $invoice, '100');

    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);
    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);
    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);

    expect((new User())->find($user->id)->money)->toBe(30.0)
        ->and((new UserMoneyLog())->where('user_id', $user->id)->count())->toBe(1)
        ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway');
});

it('records each checkout at the amount due when it starts', function () {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');

    epayCheckout($user, $invoice);
    $invoice->price = '70';
    $invoice->status = 'partially_paid';
    $invoice->save();
    epayCheckout($user, $invoice);

    $attempt = (new Paylist())->where('invoice_id', $invoice->id)->orderByDesc('id')->first();
    (new Epay())->postPayment($attempt->tradeno, $attempt->asked_amount);

    expect($attempt->total)->toBe('70.00')
        ->and((new User())->find($user->id)->money)->toBe(0.0)
        ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway');
});

it('adds the whole payment to balance once when the invoice no longer takes payments', function (string $status) {
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100', $status);
    $paylist = paymentAttempt($user, $invoice, '100');

    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);
    paymentGateway()->postPayment($paylist->tradeno, $paylist->total);

    $logs = (new UserMoneyLog())->where('user_id', $user->id)->get();

    expect((new User())->find($user->id)->money)->toBe(100.0)
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]->remark)->toContain('#' . $invoice->id)->toContain($paylist->tradeno)
        ->and((new Invoice())->find($invoice->id)->status)->toBe($status);
})->with(['cancelled', 'paid_gateway', 'refunded_balance']);

/**
 * paylist.gateway 里各网关已经写过的值
 */
function paymentGatewayNames(): array
{
    return [
        AlipayF2F::class => ['Alipay F2F'],
        Cryptomus::class => ['Cryptomus'],
        Epay::class => ['EPay Alipay', 'EPay WeChat', 'EPay QQ', 'EPay USDT'],
        PayPal::class => ['PayPal'],
        Smogate::class => ['支付宝在线充值'],
        Stripe::class => ['Stripe'],
    ];
}

it('settles payments recorded by the same gateway', function (string $gateway) {
    importTestSettings();
    $user = paymentUser('0');

    foreach (paymentGatewayNames()[$gateway] as $name) {
        $invoice = paymentInvoice($user, '100');
        $paylist = paymentAttempt($user, $invoice, '100', $name);

        (new $gateway())->postPayment($paylist->tradeno, $gateway === Stripe::class ? '10000' : '100');

        expect((new Paylist())->find($paylist->id)->status)->toBe(1, $name)
            ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway', $name);
    }
})->with(array_keys(paymentGatewayNames()));

it('ignores payments recorded by another gateway', function (string $gateway) {
    importTestSettings();
    $names = paymentGatewayNames();
    unset($names[$gateway]);
    $user = paymentUser('0');

    foreach ([...array_merge(...array_values($names)), ''] as $name) {
        $invoice = paymentInvoice($user, '100');
        $paylist = paymentAttempt($user, $invoice, '150', $name);
        $before = (new Paylist())->find($paylist->id)->getAttributes();

        (new $gateway())->postPayment($paylist->tradeno, $gateway === Stripe::class ? '15000' : '150');

        expect((new Paylist())->find($paylist->id)->getAttributes())->toBe($before, $name)
            ->and((new Invoice())->find($invoice->id)->status)->toBe('unpaid', $name)
            ->and((new User())->find($user->id)->money)->toBe(0.0, $name);
    }
})->with(array_keys(paymentGatewayNames()));

it('settles payments started through its own checkout', function (string $gateway, array $params, string $name) {
    importTestSettings();
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    Config::set('f2f_pay_private_key', preg_replace('/-----[^-]+-----|\s/', '', $pem));
    Config::set('epay_url', 'http://127.0.0.1:9/');
    Config::set('stripe_api_key', 'sk_test');
    Config::set('cryptomus_api_key', 'test-key');
    Config::set('cryptomus_uuid', 'test-uuid');
    Config::set('paypal_client_id', 'test-id');
    Config::set('paypal_client_secret', 'test-secret');
    exchangeRates(['USD' => 0.14]);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    // 支付记录在请求网关之前写入，出网全部指向本机关闭的端口
    putenv('HTTPS_PROXY=http://127.0.0.1:9');

    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');

    try {
        paymentCheckout(new $gateway(), $user, $invoice, $params);
    } catch (ApiException) {
    } finally {
        putenv('HTTPS_PROXY');
        exchangeRates(null);
    }

    $paylist = (new Paylist())->where('invoice_id', $invoice->id)->sole();
    (new $gateway())->postPayment($paylist->tradeno, $paylist->asked_amount, $paylist->asked_currency);

    expect($paylist->gateway)->toBe($name)
        ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway');
})->with([
    'Alipay F2F' => [AlipayF2F::class, [], 'Alipay F2F'],
    'Cryptomus' => [Cryptomus::class, [], 'Cryptomus'],
    'EPay alipay' => [Epay::class, ['type' => 'alipay'], 'EPay Alipay'],
    'EPay wxpay' => [Epay::class, ['type' => 'wxpay'], 'EPay WeChat'],
    'EPay qqpay' => [Epay::class, ['type' => 'qqpay'], 'EPay QQ'],
    'EPay epusdt' => [Epay::class, ['type' => 'epusdt'], 'EPay USDT'],
    'EPay usdt' => [Epay::class, ['type' => 'usdt'], 'EPay USDT'],
    'PayPal' => [PayPal::class, [], 'PayPal'],
    'Smogate' => [Smogate::class, [], '支付宝在线充值'],
    'Stripe' => [Stripe::class, [], 'Stripe'],
]);

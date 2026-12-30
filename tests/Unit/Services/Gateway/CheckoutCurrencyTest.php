<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Paylist;
use App\Services\DB;
use App\Services\Exchange;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\PayPal;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class StripeCheckoutApi implements ClientInterface
{
    public array $unitAmounts = [];

    public function request(
        $method,
        $absUrl,
        $headers,
        $params,
        $hasFile,
        $apiMode = 'v1',
        $maxNetworkRetries = null
    ) {
        $this->unitAmounts[] = $params['line_items'][0]['price_data']['unit_amount'];

        return [
            '{"id":"cs_test","object":"checkout.session","url":"https://checkout.stripe.com/c/pay/cs_test"}',
            200,
            [],
        ];
    }
}

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    Config::set('stripe_api_key', 'sk_test');
    Config::set('paypal_client_id', 'test-id');
    Config::set('paypal_client_secret', 'test-secret');
    $this->stripeApi = new StripeCheckoutApi();
    ApiRequestor::setHttpClient($this->stripeApi);
    // 这个端口没人监听，漏打桩的请求不会出网
    putenv('HTTPS_PROXY=http://127.0.0.1:9');
});

afterEach(function () {
    putenv('HTTPS_PROXY');
    exchangeRates(null);
    ApiRequestor::setHttpClient(null);
    DB::connection()->rollBack();
});

it('charges Stripe amounts in the unit of the currency', function (string $currency, string $rate, int $unitAmount) {
    Config::set('stripe_currency', $currency);
    exchangeRates([Exchange::currency($currency) => $rate]);
    $user = paymentUser('0');
    $response = paymentCheckout(new Stripe(), $user, paymentInvoice($user, '100'));

    expect($response->getHeaderLine('HX-Redirect'))->toBe('https://checkout.stripe.com/c/pay/cs_test')
        ->and($this->stripeApi->unitAmounts)->toBe([$unitAmount]);
})->with([
    'ISK drops the fraction and keeps two decimals' => ['ISK', '17.4375', 174300],
    'UGX drops the fraction and keeps two decimals' => ['UGX', '502.6575', 5026500],
    'JPY drops the fraction' => ['JPY', '21.0575', 2105],
    'USD keeps cents' => ['USD', '0.140625', 1406],
    'USD keeps the last cent of 19.99' => ['USD', '0.1999', 1999],
    'EUR keeps the last cent of 2.01' => ['EUR', '0.0201', 201],
    'JPY in lower case drops the fraction too' => [' jpy', '21.0575', 2105],
]);

it('asks PayPal for amounts the currency can have', function (string $currency, string $rate, string $value) {
    Config::set('paypal_currency', $currency);
    exchangeRates([$currency => $rate]);
    $sent = [];
    $paypal = HandlerStack::create(new MockHandler([
        new Response(200, [], '{"access_token":"token","token_type":"Bearer"}'),
        new Response(201, [], '{"id":"5O190127TN364715T","status":"CREATED"}'),
    ]));
    $paypal->push(Middleware::history($sent));
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');
    $response = paymentCheckout(new PayPal(new Exchange(), new Client(['handler' => $paypal])), $user, $invoice);

    expect((float) (new Paylist())->where('invoice_id', $invoice->id)->value('asked_amount'))->toBe((float) $value)
        ->and(assertJsonResponse($response)['id'] ?? null)->toBe('5O190127TN364715T')
        ->and(json_decode((string) $sent[1]['request']->getBody(), true)['purchase_units'][0]['amount'])
        ->toBe(['currency_code' => $currency, 'value' => $value]);
})->with([
    ['JPY', '21.0575', '2106'],
    ['HUF', '50.124', '5012'],
    ['TWD', '4.5', '450'],
    ['USD', '0.140625', '14.06'],
    ['EUR', '0.13', '13.00'],
]);

it('says which currencies Cryptomus takes', function () {
    $answers = new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(200, [], '{"state":0,"result":[{"from":"USDT","to":"TRX","course":"3.1"}]}'),
        new Response(200, [], '{"state":0,"result":[]}'),
        new Response(503),
    ]))]);

    expect(Cryptomus::takes('USDT', $answers))->toBeTrue()
        ->and(Cryptomus::takes('XYZ', $answers))->toBeFalse()
        ->and(Cryptomus::takes('US D', $answers))->toBeFalse()
        ->and(Cryptomus::takes('XYZ', $answers))->toBeTrue();
});

it('refuses to start a payment in a currency missing from the rate table', function (
    string $gateway,
    string $setting,
    string $currency
) {
    Config::set($setting, $currency);
    exchangeRates(['USD' => 0.14]);
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');

    $response = paymentCheckout(
        new $gateway(new Exchange()),
        $user,
        $invoice
    );

    expect($this->stripeApi->unitAmounts)->toBe([])
        ->and((new Paylist())->where('invoice_id', $invoice->id)->count())->toBe(0);

    $result = assertJsonResponse($response);

    expect($result['ret'])->toBe(0)
        ->and($result['msg'])->toContain('「' . $currency . '」')->toContain('大写');
})->with([
    'Stripe' => [Stripe::class, 'stripe_currency', 'XXX'],
    'PayPal' => [PayPal::class, 'paypal_currency', 'XXX'],
    'PayPal in lower case' => [PayPal::class, 'paypal_currency', 'usd'],
]);

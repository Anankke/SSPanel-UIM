<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Paylist;
use App\Services\Cache;
use App\Services\DB;
use App\Services\Exchange;
use App\Services\Gateway\PayPal;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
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
    $this->stripeApi = new StripeCheckoutApi();
    ApiRequestor::setHttpClient($this->stripeApi);
    // 漏打桩的请求落到本机关闭的端口，不出网
    putenv('HTTPS_PROXY=http://127.0.0.1:9');
});

afterEach(function () {
    putenv('HTTPS_PROXY');
    ApiRequestor::setHttpClient(null);
    DB::connection()->rollBack();
});

it('charges Stripe amounts in the unit of the currency', function (string $currency, string $rate, int $unitAmount) {
    Config::set('stripe_currency', $currency);
    $redis = (new Cache())->initRedis();
    $redis->setex('exchange_rate:CNY_' . $currency, 60, $rate);
    $user = paymentUser('0');

    try {
        $response = paymentCheckout(new Stripe(), $user, paymentInvoice($user, '100'));
    } finally {
        $redis->del('exchange_rate:CNY_' . $currency);
    }

    expect($response->getHeaderLine('HX-Redirect'))->toBe('https://checkout.stripe.com/c/pay/cs_test')
        ->and($this->stripeApi->unitAmounts)->toBe([$unitAmount]);
})->with([
    'ISK drops the fraction and keeps two decimals' => ['ISK', '17.4375', 174300],
    'UGX drops the fraction and keeps two decimals' => ['UGX', '502.6575', 5026500],
    'JPY drops the fraction' => ['JPY', '21.0575', 2105],
    'USD keeps cents' => ['USD', '0.140625', 1406],
    'USD keeps the last cent of 19.99' => ['USD', '0.1999', 1999],
    'EUR keeps the last cent of 2.01' => ['EUR', '0.0201', 201],
]);

it('refuses to start a payment in a currency missing from the rate table', function (
    string $gateway,
    string $setting,
    string $currency
) {
    Config::set($setting, $currency);
    $rates = new MockHandler([new Response(200, [], '{"base":"USD","rates":{"CNY":7.1,"USD":1}}')]);
    $user = paymentUser('0');
    $invoice = paymentInvoice($user, '100');

    $response = paymentCheckout(
        new $gateway(new Exchange(new Client(['handler' => HandlerStack::create($rates)]))),
        $user,
        $invoice
    );

    expect($this->stripeApi->unitAmounts)->toBe([])
        ->and((new Paylist())->where('invoice_id', $invoice->id)->count())->toBe(0);

    $result = assertJsonResponse($response);

    expect($result['ret'])->toBe(0)
        ->and($result['msg'])->toContain('「' . $currency . '」')->toContain('大写');
})->with([
    'Stripe' => [Stripe::class, 'stripe_currency'],
    'PayPal' => [PayPal::class, 'paypal_currency'],
])->with(['usd', 'XXX']);

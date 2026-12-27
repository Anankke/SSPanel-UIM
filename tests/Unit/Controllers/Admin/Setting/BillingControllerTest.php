<?php

declare(strict_types=1);

use App\Controllers\Admin\Setting\BillingController;
use App\Models\Config;
use App\Services\DB;
use App\Services\Gateway\Stripe as StripeGateway;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = paymentUser('0');
    // Nothing listens there, so no request leaves this host.
    putenv('HTTPS_PROXY=http://127.0.0.1:9');
});

afterEach(function () {
    putenv('HTTPS_PROXY');
    exchangeRates(null);
    ApiRequestor::setHttpClient(null);
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

function billingRequest(string $action, array $params): array
{
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/admin/setting/billing')
        ->withParsedBody($params);

    return assertJsonResponse((new BillingController())->{$action}(
        $request,
        (new DecoratedResponseFactory($factory, $factory))->createResponse(),
        []
    ));
}

/**
 * 财务设置页提交的整张表单：库里的当前值，加上这次改动的字段
 */
function billingSave(array $changes): array
{
    $form = array_map(strval(...), array_diff_key(billingStored(), ['payment_gateway' => '']));

    return billingRequest('save', [...$form, ...$changes]);
}

function billingStored(): array
{
    return (new Config())->where('class', 'billing')->orderBy('id')->pluck('value', 'item')->all();
}

/**
 * A Stripe account whose endpoints are id => URL
 */
function stripeAccount(array $endpoints): object
{
    $account = new class($endpoints) implements ClientInterface {
        public function __construct(public array $endpoints)
        {
        }

        public function request(
            $method,
            $absUrl,
            $headers,
            $params,
            $hasFile,
            $apiMode = 'v1',
            $maxNetworkRetries = null
        ) {
            $answer = match ($method) {
                'get' => ['object' => 'list', 'url' => '/v1/webhook_endpoints', 'has_more' => false, 'data' => array_map(
                    static fn (string $id, string $url): array => ['id' => $id, 'object' => 'webhook_endpoint', 'url' => $url],
                    array_keys($this->endpoints),
                    array_values($this->endpoints)
                )],
                'post' => ['id' => 'we_new', 'object' => 'webhook_endpoint', 'url' => $params['url'], 'secret' => 'whsec_new'],
                'delete' => ['id' => basename($absUrl), 'object' => 'webhook_endpoint', 'deleted' => true],
            };

            if ($method === 'post') {
                $this->endpoints['we_new'] = $params['url'];
            } elseif ($method === 'delete') {
                unset($this->endpoints[basename($absUrl)]);
            }

            return [json_encode($answer), 200, []];
        }
    };
    ApiRequestor::setHttpClient($account);

    return $account;
}

function stripeApiReturns(int $status, array $body): void
{
    ApiRequestor::setHttpClient(new class($status, $body) implements ClientInterface {
        public function __construct(private int $status, private array $body)
        {
        }

        public function request(
            $method,
            $absUrl,
            $headers,
            $params,
            $hasFile,
            $apiMode = 'v1',
            $maxNetworkRetries = null
        ) {
            return [json_encode($this->body), $this->status, []];
        }
    });
}

dataset('signing_keys', [
    'EPay' => ['epay', 'epay_key'],
    'Smogate' => ['smogate', 'smogate_app_secret'],
    'Stripe' => ['stripe', 'stripe_endpoint_secret'],
    'Cryptomus' => ['cryptomus', 'cryptomus_api_key'],
]);

it('writes nothing when a gateway is enabled with an empty signing key', function (
    string $gateway,
    string $item,
    ?string $key
) {
    Config::set($item, 'stored-key');
    $stored = billingStored();

    $result = billingSave([$gateway => 'true', $item => $key, 'stripe_currency' => 'EUR']);

    expect($result['ret'])->toBe(0)
        ->and($result['msg'])->toContain('为空')
        ->and(billingStored())->toBe($stored);
})->with('signing_keys')->with(['empty' => [''], 'spaces' => ['  '], 'full-width space' => ['　'], 'missing' => [null]]);

it('enables a gateway whose signing key is filled in by the same save', function (string $gateway, string $item) {
    expect(billingStored()[$item])->toBe('');

    expect(billingSave([$gateway => 'true', $item => 'new-key'])['ret'])->toBe(1)
        ->and(billingStored()[$item])->toBe('new-key')
        ->and(Config::obtain('payment_gateway'))->toBe([$gateway]);
})->with('signing_keys');

it('saves empty signing keys while the gateways are off', function () {
    expect(billingSave(['paypal' => 'true', 'stripe_currency' => 'EUR'])['ret'])->toBe(1)
        ->and(billingStored()['stripe_currency'])->toBe('EUR')
        ->and(Config::obtain('payment_gateway'))->toBe(['paypal']);
});

it('keeps the currency in capitals and refuses one that does not exist', function () {
    $form = ['stripe' => 'true', 'stripe_endpoint_secret' => 'whsec', 'cryptomus_currency' => 'usdt '];
    exchangeRates(['EUR' => 0.13]);
    expect(billingSave([...$form, 'stripe_currency' => ' eur'])['ret'])->toBe(1);

    $stored = billingStored();
    expect($stored)->toMatchArray(['stripe_currency' => 'EUR', 'cryptomus_currency' => 'USDT']);

    expect(billingSave([...$form, 'stripe_currency' => 'XYZ'])['msg'])->toContain('「XYZ」不存在')
        ->and(billingStored())->toBe($stored);

    $refused = billingSave([...$form, 'cryptomus' => 'true', 'cryptomus_api_key' => 'key', 'cryptomus_currency' => 'U$']);
    expect($refused['ret'])->toBe(0)
        ->and($refused['msg'])->toContain('「U$」不存在')
        ->and(billingStored())->toBe($stored);
});

it('stores the endpoint secret of the Stripe webhook it creates and returns it to the page', function () {
    Config::set('stripe_endpoint_secret', 'whsec_old');
    $account = stripeAccount(['we_old' => StripeGateway::getCallbackUrl(), 'we_shop' => 'https://shop.example.com/hook']);

    $result = billingRequest('setStripeWebhook', ['stripe_api_key' => 'sk_test']);

    expect($account->endpoints)->toBe(['we_shop' => 'https://shop.example.com/hook', 'we_new' => StripeGateway::getCallbackUrl()]);

    expect($result['ret'])->toBe(1)
        ->and($result['data'] ?? null)->toBe(['stripe_endpoint_secret' => 'whsec_new'])
        ->and(billingStored()['stripe_endpoint_secret'])->toBe('whsec_new');
});

it('leaves Stripe as it was when the endpoint secret cannot be stored', function () {
    $endpoints = ['we_old' => StripeGateway::getCallbackUrl()];
    $account = stripeAccount($endpoints);
    (new Config())->where('item', 'stripe_endpoint_secret')->delete();

    expect(billingRequest('setStripeWebhook', ['stripe_api_key' => 'sk_test'])['ret'])->toBe(0)
        ->and($account->endpoints)->toBe($endpoints);
});

it('keeps the stored endpoint secret when Stripe refuses to create the webhook', function () {
    Config::set('stripe_endpoint_secret', 'whsec_old');
    stripeApiReturns(401, ['error' => ['message' => 'Invalid API Key provided']]);

    expect(billingRequest('setStripeWebhook', ['stripe_api_key' => 'sk_wrong'])['ret'])->toBe(0)
        ->and(billingStored()['stripe_endpoint_secret'])->toBe('whsec_old');
});

it('says so when the PayPal webhook was not created', function () {
    expect(billingRequest('setPaypalWebhook', ['paypal_client_id' => 'id', 'paypal_client_secret' => 'secret']))->toBe(['ret' => 0, 'msg' => '设置 PayPal Webhook 失败']);
});

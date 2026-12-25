<?php

declare(strict_types=1);

use App\Controllers\Admin\Setting\BillingController;
use App\Models\Config;
use App\Services\DB;
use GuzzleHttp\Psr7\HttpFactory;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = paymentUser('0');
});

afterEach(function () {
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

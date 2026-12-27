<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Setting;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Exchange;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\PayPal as PayPalGateway;
use App\Services\Gateway\Stripe as StripeGateway;
use App\Services\Payment;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use Srmklive\PayPal\Services\PayPal;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;
use Stripe\WebhookEndpoint;
use Throwable;
use function array_filter;
use function in_array;
use function iterator_to_array;
use function mb_trim;
use function str_contains;
use function usleep;

final class BillingController extends BaseController
{
    // 密钥为空时任何人都能伪造到账
    private const array SIGNING_KEYS = [
        'epay' => ['epay_key', 'EPay 的商户Key'],
        'smogate' => ['smogate_app_secret', 'Smogate（支付宝在线充值）的 App Secret'],
        'stripe' => ['stripe_endpoint_secret', 'Stripe 的 Endpoint Secret'],
        'cryptomus' => ['cryptomus_api_key', 'Cryptomus 的 Api key'],
    ];

    private array $update_field;
    private array $settings;

    public function __construct()
    {
        parent::__construct();
        $this->update_field = Config::getItemListByClass('billing');
        $this->settings = Config::getClass('billing');
    }

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('update_field', $this->update_field)
                ->assign('settings', $this->settings)
                ->assign('payment_gateways', $this->returnGatewaysList())
                ->assign('active_payment_gateway', $this->returnActiveGateways())
                ->fetch('admin/setting/billing.tpl')
        );
    }

    public function save(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $active_gateway = [];

        foreach ($this->returnGatewaysList() as $key => $value) {
            if ($request->getParam($value) === 'true') {
                $active_gateway[] = $value;
            }
        }

        foreach (self::SIGNING_KEYS as $gateway => [$item, $label]) {
            if (in_array($gateway, $active_gateway, true) && mb_trim((string) $request->getParam($item)) === '') {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => $label . '为空，不能启用该网关，本次设置未保存',
                ]);
            }
        }

        $currencies = [
            'stripe_currency' => Exchange::currency((string) $request->getParam('stripe_currency')),
            'cryptomus_currency' => Exchange::currency((string) $request->getParam('cryptomus_currency')),
        ];
        $unknown = match (true) {
            in_array('stripe', $active_gateway, true)
                && ! (new Exchange())->knows($currencies['stripe_currency']) => 'Stripe 的网关货币「' . $currencies['stripe_currency'] . '」',
            in_array('cryptomus', $active_gateway, true)
                && ! Cryptomus::takes($currencies['cryptomus_currency']) => 'Cryptomus 的 Currency「' . $currencies['cryptomus_currency'] . '」',
            default => null,
        };

        if ($unknown !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $unknown . '不存在，请填货币代码，例如 USD。本次设置未保存',
            ]);
        }

        if (! Config::set('payment_gateway', $active_gateway)) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '保存支付网关时出错',
            ]);
        }

        foreach ($this->update_field as $item) {
            if ($item === 'payment_gateway') {
                continue;
            }

            if (! Config::set($item, $currencies[$item] ?? $request->getParam($item))) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '保存 ' . $item . ' 时出错',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '保存成功',
        ]);
    }

    public function setStripeWebhook(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        Stripe::setApiKey($request->getParam('stripe_api_key'));
        $url = StripeGateway::getCallbackUrl();

        try {
            $replaced = array_filter(
                iterator_to_array(WebhookEndpoint::all(['limit' => 100])->autoPagingIterator(), false),
                static fn (WebhookEndpoint $endpoint): bool => $endpoint->url === $url
            );
            $endpoint = WebhookEndpoint::create([
                'url' => $url,
                'enabled_events' => [
                    'payment_intent.succeeded',
                ],
            ]);
        } catch (ApiErrorException) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '设置 Stripe Webhook 失败',
            ]);
        }

        $stored = self::store('stripe_endpoint_secret', $endpoint->secret);

        // Stripe 只在创建时给出 secret，旧的查不回来，所以只留刚建的这一个
        foreach ($stored ? $replaced : [$endpoint] as $unused) {
            try {
                $unused->delete();
            } catch (ApiErrorException) {
                continue;
            }
        }

        if (! $stored) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '数据库存不进 Endpoint Secret，刚建的 Stripe Webhook 已经撤掉，原来的设置没有变',
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '设置 Stripe Webhook 成功',
            'data' => ['stripe_endpoint_secret' => $endpoint->secret],
        ]);
    }

    public function setPaypalWebhook(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $paypal_client_id = $request->getParam('paypal_client_id');
        $paypal_client_secret = $request->getParam('paypal_client_secret');

        $gateway_config = [
            'mode' => 'live',
            'live' => [
                'client_id' => $paypal_client_id,
                'client_secret' => $paypal_client_secret,
            ],
            'payment_action' => 'Sale',
            'currency' => 'USD',
            'notify_url' => '',
            'locale' => 'en_US',
            'validate_ssl' => true,
        ];

        try {
            $pp = new PayPal($gateway_config);
            $pp->withExceptions();
            $pp->getAccessToken();
            $pp->createWebHook(PayPalGateway::getCallbackUrl(), ['PAYMENT.CAPTURE.COMPLETED']);
        } catch (Throwable $e) {
            if (! str_contains($e->getMessage(), 'WEBHOOK_URL_ALREADY_EXISTS')) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '设置 PayPal Webhook 失败',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '设置 PayPal Webhook 成功',
        ]);
    }

    public function returnGatewaysList(): array
    {
        $result = [];

        foreach (Payment::getAllPaymentMap() as $payment) {
            $result[$payment::_readableName()] = $payment::_name();
        }

        return $result;
    }

    public function returnActiveGateways(): ?array
    {
        return Config::obtain('payment_gateway');
    }

    private static function store(string $item, string $value): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (Config::set($item, $value) && Config::obtain($item) === $value) {
                return true;
            }

            usleep(200000);
        }

        return false;
    }
}

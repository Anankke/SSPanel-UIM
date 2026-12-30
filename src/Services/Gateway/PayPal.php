<?php

declare(strict_types=1);

namespace App\Services\Gateway;

use App\Models\Config;
use App\Models\Invoice;
use App\Services\Auth;
use App\Services\Exchange;
use App\Services\Purchase\Purchase;
use App\Services\View;
use DomainException;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use RuntimeException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Throwable;
use voku\helper\AntiXSS;
use function array_column;
use function error_log;
use function in_array;
use function is_array;
use function json_decode;
use function number_format;

final class PayPal extends Base
{
    // https://developer.paypal.com/api/rest/reference/currency-codes/
    private const WITHOUT_DECIMALS = ['HUF', 'JPY', 'TWD'];

    protected array $gateway_config;

    public function __construct(
        private readonly Exchange $exchange = new Exchange(),
        private readonly ?ClientInterface $client = null
    ) {
        $this->antiXss = new AntiXSS();
        $configs = Config::getClass('billing');

        $this->gateway_config = [
            'mode' => $configs['paypal_mode'],
            'sandbox' => [
                'client_id' => $configs['paypal_client_id'],
                'client_secret' => $configs['paypal_client_secret'],
                'app_id' => '',
            ],
            'live' => [
                'client_id' => $configs['paypal_client_id'],
                'client_secret' => $configs['paypal_client_secret'],
                'app_id' => '',
            ],
            'payment_action' => 'Sale',
            'currency' => $configs['paypal_currency'],
            'notify_url' => '',
            'locale' => $configs['paypal_locale'],
            'validate_ssl' => true,
        ];
    }

    public static function _name(): string
    {
        return 'paypal';
    }

    public static function _enable(): bool
    {
        return self::getActiveGateway('paypal');
    }

    public static function _readableName(): string
    {
        return 'PayPal';
    }

    public function purchase(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $invoice_id = $this->antiXss->xss_clean($request->getParam('invoice_id'));
        $invoice = (new Invoice())->find($invoice_id);

        if ($invoice === null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => 'Invoice not found',
            ]);
        }

        $price = $invoice->price;

        if ($price <= 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '非法的金额',
            ]);
        }

        $currency = Config::obtain('paypal_currency');

        try {
            $exchange_amount = $this->exchange->exchange((float) $price, 'CNY', $currency);
        } catch (DomainException $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        } catch (GuzzleException|RedisException) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '汇率获取失败',
            ]);
        }

        $amount = number_format($exchange_amount, in_array($currency, self::WITHOUT_DECIMALS, true) ? 0 : 2, '.', '');
        $pl = Purchase::startPayment($invoice, Auth::getUser()->id, self::_readableName(), $amount, $currency);

        $order_data = [
            'intent' => 'CAPTURE',
            'purchase_units' => [
                [
                    'amount' => [
                        'currency_code' => $currency,
                        'value' => $amount,
                    ],
                    'invoice_id' => $pl->tradeno,
                ],
            ],
        ];

        try {
            $order = $this->connect()->createOrder($order_data);
        } catch (Throwable) {
            return $response->withJson([
                'ret' => 0,
                'msg' => 'PayPal API Error',
            ]);
        }

        return $response->withJson($order);
    }

    public function notify($request, $response, $args): ResponseInterface
    {
        $body = $request->getBody()->getContents();
        $webhook_data = json_decode($body, true);
        $transmission = [
            'auth_algo' => $request->getHeaderLine('PAYPAL-AUTH-ALGO'),
            'cert_url' => $request->getHeaderLine('PAYPAL-CERT-URL'),
            'transmission_id' => $request->getHeaderLine('PAYPAL-TRANSMISSION-ID'),
            'transmission_sig' => $request->getHeaderLine('PAYPAL-TRANSMISSION-SIG'),
            'transmission_time' => $request->getHeaderLine('PAYPAL-TRANSMISSION-TIME'),
        ];

        if (! is_array($webhook_data) || in_array('', $transmission, true)) {
            return $response->withStatus(400);
        }

        try {
            $pp = $this->connect();
            $webhook_id = array_column($pp->listWebHooks()['webhooks'] ?? [], 'id', 'url')[self::getCallbackUrl()] ?? null;

            if ($webhook_id === null) {
                throw new RuntimeException('the PayPal app has no webhook for ' . self::getCallbackUrl());
            }

            // PayPal 按原样的正文算签名，解码再编码会对不上
            $verify_result = $pp->verifyWebHook([
                ...$transmission,
                'webhook_id' => $webhook_id,
                'webhook_event' => $body,
            ]);
        } catch (Throwable $e) {
            error_log('PayPal notification not handled: ' . $e->getMessage());

            return $response->withStatus(503)->withJson([
                'ret' => 0,
                'msg' => 'PayPal API Error',
            ]);
        }

        if (($verify_result['verification_status'] ?? '') === 'SUCCESS' &&
            $webhook_data['event_type'] === 'PAYMENT.CAPTURE.COMPLETED' &&
            $webhook_data['resource']['status'] === 'COMPLETED'
        ) {
            $this->postPayment(
                $webhook_data['resource']['invoice_id'],
                $webhook_data['resource']['amount']['value'] ?? '',
                $webhook_data['resource']['amount']['currency_code']
            );

            return $response->withStatus(204);
        }

        return $response->withStatus(400);
    }

    /**
     * @throws Exception
     */
    public static function getPurchaseHTML(): string
    {
        return View::getSmarty()->fetch('gateway/paypal.tpl');
    }

    /**
     * @throws Throwable
     */
    private function connect(): PayPalClient
    {
        $pp = new PayPalClient($this->gateway_config);

        if ($this->client !== null) {
            $pp->setClient($this->client);
        }

        $pp->withExceptions();
        $pp->getAccessToken();

        return $pp;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Gateway;

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Services\Auth;
use App\Services\Exchange;
use App\Services\Purchase\Purchase;
use App\Services\View;
use DomainException;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use RedisException;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use UnexpectedValueException;
use voku\helper\AntiXSS;
use function bcmul;
use function in_array;
use function mb_trim;
use function round;

final class Stripe extends Base
{
    public function __construct(private readonly Exchange $exchange = new Exchange())
    {
        $this->antiXss = new AntiXSS();
    }

    public static function _name(): string
    {
        return 'stripe';
    }

    public static function _enable(): bool
    {
        return self::getActiveGateway('stripe');
    }

    public static function _readableName(): string
    {
        return 'Stripe';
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

        if ($price < Config::obtain('stripe_min_recharge') ||
            $price > Config::obtain('stripe_max_recharge')
        ) {
            return $response->withJson([
                'ret' => 0,
                'msg' => 'Price out of range',
            ]);
        }

        $stripe_currency = Exchange::currency(Config::obtain('stripe_currency'));

        try {
            $exchange_amount = $this->exchange->exchange((float) $price, 'CNY', $stripe_currency);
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

        // https://docs.stripe.com/currencies?presentment-currency=US#zero-decimal
        // ISK、UGX 不收小数，但金额仍按两位小数表示（5 UGX 传 500），必须是 100 的整数倍
        if (in_array($stripe_currency, ['ISK', 'UGX'])) {
            $exchange_amount = (int) $exchange_amount * 100;
        } elseif (! in_array(
            $stripe_currency,
            ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW',
                'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
            ]
        )) {
            $exchange_amount = round($exchange_amount * 100);
        }

        $user = Auth::getUser();
        $pl = Purchase::startPayment(
            $invoice,
            $user->id,
            self::_readableName(),
            (string) (int) $exchange_amount,
            $stripe_currency
        );

        $stripe = new StripeClient(Config::obtain('stripe_api_key'));
        $session = null;

        try {
            $session = $stripe->checkout->sessions->create([
                'customer_email' => $user->email,
                'line_items' => [
                    [
                        'price_data' => [
                            'currency' => $stripe_currency,
                            'product_data' => [
                                'name' => 'Invoice #' . $invoice_id,
                            ],
                            'unit_amount' => (int) $exchange_amount,
                        ],
                        'quantity' => 1,
                    ],
                ],
                'mode' => 'payment',
                'payment_intent_data' => [
                    'metadata' => [
                        'trade_no' => $pl->tradeno,
                    ],
                ],
                'success_url' => self::getReturnUrl($request, $invoice),
                'cancel_url' => self::getReturnUrl($request, $invoice),
            ]);
        } catch (ApiErrorException) {
            return $response->withJson([
                'ret' => 0,
                'msg' => 'Stripe API error',
            ]);
        }

        return $response->withHeader('HX-Redirect', $session->url);
    }

    public function notify(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $event = Webhook::constructEvent(
                $request->getBody()->getContents(),
                $request->getHeaderLine('Stripe-Signature'),
                mb_trim(Config::obtain('stripe_endpoint_secret'))
            );
        } catch (UnexpectedValueException) {
            return $response->withStatus(400)->withJson([
                'ret' => 0,
                'msg' => 'Unexpected Value error',
            ]);
        } catch (SignatureVerificationException) {
            return $response->withStatus(400)->withJson([
                'ret' => 0,
                'msg' => 'Signature Verification error',
            ]);
        }

        $payment_intent = $event->data->object;

        if ($event->type === 'payment_intent.succeeded' && $payment_intent->status === 'succeeded') {
            $this->postPayment(
                $payment_intent->metadata->trade_no,
                (string) $payment_intent->amount_received,
                $payment_intent->currency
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
        return View::getSmarty()->fetch('gateway/stripe.tpl');
    }

    protected static function totalAsked(Paylist $attempt): string
    {
        return bcmul($attempt->total, '100', 0);
    }
}

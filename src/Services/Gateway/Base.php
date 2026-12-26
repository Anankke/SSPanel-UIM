<?php

declare(strict_types=1);

namespace App\Services\Gateway;

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Services\Mail;
use App\Services\Purchase\Purchase;
use App\Utils\Tools;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use voku\helper\AntiXSS;
use function get_called_class;
use function in_array;
use function is_numeric;
use function strcasecmp;

abstract class Base
{
    protected AntiXSS $antiXss;

    abstract public function purchase(ServerRequest $request, Response $response, array $args): ResponseInterface;

    abstract public function notify(ServerRequest $request, Response $response, array $args): ResponseInterface;

    /**
     * 支付网关的 codeName
     */
    abstract public static function _name(): string;

    /**
     * 是否启用支付网关
     */
    abstract public static function _enable(): bool;

    /**
     * 显示给用户的名称
     */
    abstract public static function _readableName(): string;

    public function getReturnHTML(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write('ok');
    }

    abstract public static function getPurchaseHTML(): string;

    /**
     * Settles a payment the gateway has confirmed. Null for an amount the gateway does not report.
     */
    public function postPayment(string $trade_no, ?string $amount = null, string $currency = 'CNY'): void
    {
        $attempt = (new Paylist())->where('tradeno', $trade_no)->first();

        if ($attempt === null || ! static::ownsPayment($attempt->gateway)) {
            return;
        }

        if ($amount !== null && ! self::isAsked($attempt, $amount, $currency)) {
            Mail::log(
                'payment',
                "支付 {$trade_no} 没有入账：网关报 {$amount} {$currency}，发起时是 {$attempt->asked_amount} {$attempt->asked_currency}。"
            );

            return;
        }

        Purchase::gatewayPaid($attempt);
    }

    public static function getCallbackUrl(): string
    {
        return Tools::callbackUrl('/payment/notify/' . get_called_class()::_name());
    }

    protected static function ownsPayment(string $gateway): bool
    {
        return $gateway === static::_readableName();
    }

    /**
     * Where the browser goes when it is done at the gateway: a theme elsewhere says so in the attribute return_url.
     */
    protected static function getReturnUrl(ServerRequest $request, Invoice $invoice): string
    {
        return $request->getAttribute('return_url')
            ?? $_ENV['baseUrl'] . '/user/invoice/' . $invoice->id . '/view';
    }

    protected static function getActiveGateway(string $key): bool
    {
        return in_array($key, Config::obtain('payment_gateway'));
    }

    private static function isAsked(Paylist $attempt, string $amount, string $currency): bool
    {
        // 升级到 26.4 以前发起的支付，这两列是空的
        return $attempt->asked_currency === ''
            || (strcasecmp($currency, $attempt->asked_currency) === 0
                && is_numeric($amount)
                && (float) $amount === (float) $attempt->asked_amount);
    }
}

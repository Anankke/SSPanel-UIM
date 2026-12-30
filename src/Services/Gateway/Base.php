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

    public function postPayment(string $trade_no, string $amount, string $currency = 'CNY'): void
    {
        $attempt = static::findAttempt($trade_no);

        if ($attempt === null) {
            return;
        }

        // 升级到 26.4 以前发起的支付没有记下向网关报的金额和币种
        $recorded = $attempt->asked_currency !== '';
        $asked_amount = $recorded ? $attempt->asked_amount : static::totalAsked($attempt);
        $asked_currency = $recorded ? $attempt->asked_currency : 'CNY';
        $same_currency = strcasecmp($currency, $asked_currency) === 0;

        if (! is_numeric($amount)
            || ($same_currency && (float) $amount !== (float) $asked_amount)
            || (! $same_currency && $recorded)) {
            Mail::log(
                'payment',
                "支付 {$trade_no} 没有入账：网关报「{$amount}」{$currency}，发起时是 {$asked_amount} {$asked_currency}。"
            );

            return;
        }

        Purchase::gatewayPaid($attempt);
    }

    public static function getCallbackUrl(): string
    {
        return Tools::callbackUrl('/payment/notify/' . get_called_class()::_name());
    }

    protected static function findAttempt(string $trade_no): ?Paylist
    {
        $attempt = Paylist::onWriteConnection()->where('tradeno', $trade_no)->first();

        return $attempt !== null && static::ownsPayment($attempt->gateway) ? $attempt : null;
    }

    protected static function ownsPayment(string $gateway): bool
    {
        return $gateway === static::_readableName();
    }

    // In the unit in which the gateway reports amounts.
    protected static function totalAsked(Paylist $attempt): string
    {
        return $attempt->total;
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
}

<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\Invoice;
use App\Services\Gateway\Base as Gateway;
use App\Services\Payment;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function is_array;
use function is_string;
use function json_decode;

/**
 * A way to pay. PayPal is left out: its payment has to be finished on a page of the panel.
 */
final readonly class PaymentMethod
{
    public const PAID = -1;
    public const QR_CODE = 0;
    public const LINK = 1;

    // Clients keep the number of the method they used last: never give a number to another method.
    private const ALL = [
        2 => ['支付宝当面付', 'f2f', null, null],
        3 => ['Stripe', 'stripe', null, null],
        4 => ['Cryptomus', 'cryptomus', null, null],
        5 => ['支付宝', 'smogate', null, null],
        11 => ['支付宝', 'epay', 'alipay', 'epay_alipay'],
        12 => ['微信支付', 'epay', 'wxpay', 'epay_wechat'],
        13 => ['QQ 钱包', 'epay', 'qqpay', 'epay_qq'],
        14 => ['USDT', 'epay', 'usdt', 'epay_usdt'],
    ];

    private function __construct(
        private int $id,
        private string $name,
        private string $gateway,
        private ?string $type
    ) {
    }

    /**
     * @return array<int, self> by id, those that the site has turned on
     */
    public static function enabled(): array
    {
        $gateways = Payment::getPaymentMap();
        $methods = [];

        foreach (self::ALL as $id => [$name, $gateway, $type, $switch]) {
            if (isset($gateways[$gateway]) && ($switch === null || Config::obtain($switch))) {
                $methods[$id] = new self($id, $name, $gateway, $type);
            }
        }

        return $methods;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'payment' => $this->gateway,
            'icon' => null,
            'handling_fee_fixed' => null,
            'handling_fee_percent' => null,
        ];
    }

    /**
     * @return array{int, string} what comes next, and the link or the content of the QR code for it
     */
    public function pay(ServerRequest $request, Response $response, Invoice $invoice): array
    {
        /** @var Gateway $gateway */
        $gateway = new (Payment::getPaymentMap()[$this->gateway])();

        return self::read($gateway->purchase($request->withParsedBody([
            'invoice_id' => (string) $invoice->id,
            'type' => $this->type,
        ]), $response, []));
    }

    /**
     * Gateways answer the pages of the panel, with a redirect or with JSON.
     *
     * @return array{int, string}
     */
    public static function read(ResponseInterface $answer): array
    {
        $link = $answer->getHeaderLine('HX-Redirect');

        if ($link !== '') {
            return [self::LINK, $link];
        }

        $body = json_decode((string) $answer->getBody(), true);
        $body = is_array($body) ? $body : [];
        $code = $body['qrcode'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new RequestRefused($body['msg'] ?? '请求支付失败，网关错误');
        }

        return [($body['type'] ?? '') === 'url' ? self::LINK : self::QR_CODE, $code];
    }
}

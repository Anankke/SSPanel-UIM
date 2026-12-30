<?php

declare(strict_types=1);

namespace App\Services\Gateway;

use App\Models\Config;
use App\Models\Invoice;
use App\Services\Auth;
use App\Services\Exchange;
use App\Services\Gateway\Cryptomus\Payment as CryptomusPayment;
use App\Services\Purchase\Purchase;
use App\Services\View;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use voku\helper\AntiXSS;
use function json_decode;
use function mb_trim;
use function preg_match;
use function trim;

final class Cryptomus extends Base
{
    /**
     * @var array
     */
    protected array $cryptomus = [];

    public function __construct()
    {
        $this->antiXss = new AntiXSS();

        $this->cryptomus['cryptomus_api_key'] = Config::obtain('cryptomus_api_key');
        $this->cryptomus['cryptomus_uuid'] = Config::obtain('cryptomus_uuid');
        $this->cryptomus['cryptomus_subtract'] = Config::obtain('cryptomus_subtract');
        $this->cryptomus['cryptomus_lifetime'] = Config::obtain('cryptomus_lifetime');
        $this->cryptomus['cryptomus_currency'] = Exchange::currency(Config::obtain('cryptomus_currency'));
    }

    /**
     * 法币和加密货币都行，所以问它自己；问不到时说不准，当作收
     */
    public static function takes(string $currency, ClientInterface $client = new Client(['timeout' => 5])): bool
    {
        if (preg_match('/^[A-Z0-9]+$/', $currency) !== 1) {
            return false;
        }

        try {
            $response = $client->request('GET', 'https://api.cryptomus.com/v1/exchange-rate/' . $currency . '/list');
        } catch (GuzzleException) {
            return true;
        }

        return (json_decode($response->getBody()->getContents(), true)['result'] ?? null) !== [];
    }

    public static function _name(): string
    {
        return 'cryptomus';
    }

    public static function _enable(): bool
    {
        return self::getActiveGateway('cryptomus');
    }

    public static function _readableName(): string
    {
        return 'Cryptomus';
    }

    /**
     * @param ServerRequest $request
     * @param Response $response
     * @param array $args
     *
     * @return ResponseInterface
     *
     * @throws Exception
     */
    public function purchase(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $invoiceId = $this->antiXss->xss_clean($request->getParam('invoice_id'));

        $type = $this->antiXss->xss_clean($request->getParam('type'));
        $invoice = (new Invoice())->find($invoiceId);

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

        $currency = $this->cryptomus['cryptomus_currency'] ?? 'CNY';
        $pl = Purchase::startPayment(
            $invoice,
            Auth::getUser()->id,
            self::_readableName(),
            (string) $price,
            $currency
        );

        $paymentData = [
            'amount' => $price,
            'currency' => $currency,
            'order_id' => 'sspanel_' . $invoiceId,
            'url_return' => self::getReturnUrl($request, $invoice),
            'url_callback' => self::getCallbackUrl(),
            'lifetime' => $this->cryptomus['cryptomus_lifetime'] ?? '3600',
            'subtract' => $this->cryptomus['cryptomus_subtract'] ?? '0',
            'plugin_name' => 'sspanel:2024.1',
            'additional_data' => json_encode(['tradeno' => $pl->tradeno]),
        ];

        $paymentInstance = $this->getPayment();

        try {
            $payment = $paymentInstance->create($paymentData);
        } catch (\Exception $exception) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '请求支付失败: ' . $exception->getMessage(),
            ]);
        }

        return $response->withHeader('HX-Redirect', $payment['url'])->withJson([
            'ret' => 1,
            'msg' => '订单发起成功，正在跳转到支付页面...',
        ]);
    }

    /**
     * @param $request
     * @param $response
     * @param $args
     *
     * @return ResponseInterface
     */
    public function notify($request, $response, $args): ResponseInterface
    {
        $payload = trim(file_get_contents('php://input'));
        $data = json_decode($payload, true);
        $additionalData = json_decode($data['additional_data'], true);

        if (! $this->hashEqual($data)) {
            return $response->withJson(['state' => 'fail', 'msg' => 'Sign is not valid']);
        }

        $success = isset($data['is_final']) && $data['is_final'] && ($data['status'] === 'paid' || $data['status'] === 'paid_over');
        if ($success) {
//            $orderId = preg_replace('/^sspanel(?:_upd)?_/', '', $data['order_id'] ?? '');
            $this->postPayment($additionalData['tradeno'], $data['amount'] ?? '', $data['currency']);

            return $response->withJson([
                'ret' => 1,
                'msg' => '支付成功',
            ]);
        }

        return $response->withJson(['state' => 'fail', 'msg' => 'Payment failed']);
    }

    /**
     * @throws Exception
     */
    public static function getPurchaseHTML(): string
    {
        return View::getSmarty()->fetch('gateway/cryptomus.tpl');
    }

    /**
     * @return CryptomusPayment
     *
     * @throws \Exception
     */
    private function getPayment(): CryptomusPayment
    {
        $merchantUuid = trim($this->cryptomus['cryptomus_uuid']);
        $paymentKey = trim($this->cryptomus['cryptomus_api_key']);

        if (! $merchantUuid || ! $paymentKey) {
            throw new Exception('Please fill UUID and API key');
        }

        return new CryptomusPayment($paymentKey, $merchantUuid);
    }

    /**
     * @param $data
     *
     * @return bool
     */
    private function hashEqual($data): bool
    {
        $paymentKey = mb_trim($this->cryptomus['cryptomus_api_key']);

        if (! $paymentKey) {
            return false;
        }

        $signature = $data['sign'] ?? '';
        if (! $signature) {
            return false;
        }

        unset($data['sign']);

        $hash = md5(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $paymentKey);
        if (! hash_equals($hash, $signature)) {
            return false;
        }

        return true;
    }
}

<?php

declare(strict_types=1);

/**
 * Copyright (c) 2019.
 * Author:Alone88
 * Github:https://github.com/anhao
 */

namespace App\Services\Gateway;

use App\Models\Config;
use App\Models\Invoice;
use App\Services\Auth;
use App\Services\Gateway\Epay\EpayNotify;
use App\Services\Gateway\Epay\EpaySubmit;
use App\Services\Mail;
use App\Services\Purchase\Purchase;
use App\Services\View;
use Closure;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Throwable;
use voku\helper\AntiXSS;
use function array_flip;
use function array_intersect_key;
use function array_slice;
use function curl_strerror;
use function gethostbynamel;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function trim;
use const CURLOPT_FRESH_CONNECT;
use const CURLOPT_RESOLVE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_HOST;
use const PHP_URL_PORT;

final class Epay extends Base
{
    protected array $epay = [];

    public function __construct(
        private readonly ClientInterface $client = new Client(),
        private readonly ?Closure $resolve = null
    ) {
        $this->antiXss = new AntiXSS();
        $this->epay['apiurl'] = rtrim(Config::obtain('epay_url'), '/') . '/';//易支付API地址
        $this->epay['partner'] = Config::obtain('epay_pid');//易支付商户pid
        $this->epay['key'] = Config::obtain('epay_key');//易支付商户Key
        $this->epay['sign_type'] = strtoupper(Config::obtain('epay_sign_type')); //签名方式
        $this->epay['input_charset'] = strtolower('utf-8');//字符编码
        $this->epay['transport'] = 'https';//协议 http 或者https
    }

    public static function _name(): string
    {
        return 'epay';
    }

    public static function _enable(): bool
    {
        return self::getActiveGateway('epay');
    }

    public static function _readableName(): string
    {
        return 'EPay';
    }

    public function purchase(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $invoice_id = $this->antiXss->xss_clean($request->getParam('invoice_id'));
        // EPay 特定参数
        $type = $this->antiXss->xss_clean($request->getParam('type'));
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

        $type_text = match ($type) {
            'qqpay' => 'QQ',
            'wxpay' => 'WeChat',
            'usdt', 'epusdt' => 'USDT',
            'alipay' => 'Alipay',
            default => null,
        };

        if ($type_text === null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '不支持的支付方式',
            ]);
        }

        $pl = Purchase::startPayment(
            $invoice,
            Auth::getUser()->id,
            self::_readableName() . ' ' . $type_text,
            (string) $price,
            'CNY'
        );

        return $response->withHeader('HX-Redirect', (new EpaySubmit($this->epay))->paymentLink([
            'pid' => trim($this->epay['partner']),
            'type' => $type,
            'out_trade_no' => $pl->tradeno,
            'notify_url' => self::getCallbackUrl(),
            'return_url' => self::getReturnUrl($request, $invoice),
            'name' => $pl->tradeno,
            'money' => $price,
            'sitename' => Config::obtain('appName'),
        ]));
    }

    public function notify($request, $response, $args): ResponseInterface
    {
        $epayNotify = new EpayNotify($this->epay);
        $verify_result = $epayNotify->verifyNotify();

        if ($verify_result) {
            if ($_GET['trade_status'] === 'TRADE_SUCCESS') {
                $money = $_GET['money'] ?? '';

                if (! is_numeric($money)) {
                    Mail::log('payment', "支付 {$_GET['out_trade_no']} 没有入账：网关报的金额「{$money}」不是数字。");

                    return $response->write('failed');
                }

                if (Config::obtain('epay_check_order')) {
                    $attempt = self::findAttempt($_GET['out_trade_no']);

                    if ($attempt?->status !== 0) {
                        return $response->write('success');
                    }

                    $money = $this->moneyReceived($attempt->tradeno, $_GET['trade_no'] ?? '');

                    if ($money === null) {
                        return $response->write('failed');
                    }
                }

                $this->postPayment($_GET['out_trade_no'], $money);
                // EPay just fucking copied from Alipay's method of determining whether the payment is successful
                // which is retarded
                // https://pay.v8jisu.cn/doc.html
                return $response->write('success');
            }
        }

        return $response->write('failed');
    }

    /**
     * @throws Exception
     */
    public static function getPurchaseHTML(): string
    {
        return View::getSmarty()->fetch('gateway/epay.tpl');
    }

    protected static function ownsPayment(string $gateway): bool
    {
        return str_starts_with($gateway, self::_readableName() . ' ');
    }

    private function moneyReceived(string $trade_no, string $gateway_trade_no): ?string
    {
        $order = $this->askOrder(['out_trade_no' => $trade_no]);

        if (is_array($order)
            && ! self::isPaid($order, $trade_no)
            && $gateway_trade_no !== ''
            && ($order['trade_no'] ?? null) !== $gateway_trade_no) {
            $other = $this->askOrder(['out_trade_no' => $trade_no, 'trade_no' => $gateway_trade_no]);
            $order = is_array($other) ? $other : $order;
        }

        if (is_string($order)) {
            Mail::log('payment', "支付 {$trade_no} 没有入账：向网关核对订单，没问到（{$order}；网关也可能不支持 api.php?act=order）。网关再次通知时会再问；没再来的，到网关后台对这笔点补单。");

            return null;
        }

        if (self::isPaid($order, $trade_no)) {
            return (string) $order['money'];
        }

        $said = (string) json_encode(
            array_intersect_key($order, array_flip(['code', 'msg', 'out_trade_no', 'status', 'money'])),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        Mail::log(
            'payment',
            "支付 {$trade_no} 没有入账：签名对得上，网关说没有收到这笔钱，商户密钥可能已经泄露。网关的回答："
                . str_replace($this->epay['key'], '***', $said)
        );

        return null;
    }

    private static function isPaid(array $order, string $trade_no): bool
    {
        // 有的网关把数字写成字符串
        return in_array($order['code'] ?? null, [1, '1'], true)
            && ($order['out_trade_no'] ?? null) === $trade_no
            && in_array($order['status'] ?? null, [1, '1'], true)
            && is_numeric($order['money'] ?? null);
    }

    /** @param array<string, string> $numbers */
    private function askOrder(array $numbers): array|string
    {
        $url = $this->epay['apiurl'] . 'api.php';
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: 80;
        $addresses = array_slice(($this->resolve ?? gethostbynamel(...))($host) ?: [], 0, 3);
        $misses = [];

        // 最后一次由 curl 自己解析，没有 IPv4 的主机才问得到
        foreach ([...($addresses ?: [null]), null] as $address) {
            // curl 按域名留着上一次的连接和地址，两样都要换掉
            $curl = [
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_RESOLVE => $address === null
                    ? ["-{$host}:{$port}", "-{$host}:443"]
                    : ["{$host}:{$port}:{$address}", "{$host}:443:{$address}"],
            ];

            try {
                $answer = $this->client->request('GET', $url, [
                    'query' => [
                        'act' => 'order',
                        'pid' => trim($this->epay['partner']),
                        'key' => $this->epay['key'],
                        ...$numbers,
                    ],
                    'connect_timeout' => 2,
                    'timeout' => 5,
                    'http_errors' => false,
                    'curl' => $curl,
                ]);
                $status = $answer->getStatusCode();
                $order = $status === 200 ? json_decode((string) $answer->getBody(), true) : null;
            } catch (Throwable $e) {
                // 异常的文字里有带商户密钥的地址
                $errno = $e instanceof ConnectException || $e instanceof RequestException
                    ? (int) ($e->getHandlerContext()['errno'] ?? 0)
                    : 0;
                $misses[] = $errno === 0 ? '连接出错' : (string) curl_strerror($errno);

                continue;
            }

            if (is_array($order)) {
                return $order;
            }

            $misses[] = $status === 200 ? '不是 JSON' : "HTTP {$status}";
        }

        return implode('、', $misses);
    }
}

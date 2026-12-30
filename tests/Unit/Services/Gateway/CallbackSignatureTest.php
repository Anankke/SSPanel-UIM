<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Invoice;
use App\Models\Paylist;
use App\Models\SysLog;
use App\Services\DB;
use App\Services\Exchange;
use App\Services\Gateway\Base;
use App\Services\Gateway\Cryptomus;
use App\Services\Gateway\Epay;
use App\Services\Gateway\PayPal;
use App\Services\Gateway\Smogate;
use App\Services\Gateway\Stripe;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Http\Factory\DecoratedServerRequestFactory;
use Stripe\WebhookSignature;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    siteSetting('epay_check_order', false);
    $this->query = $_GET;
});

afterEach(function () {
    $_GET = $this->query;
    DB::connection()->rollBack();
});

dataset('empty_keys', ['empty' => [''], 'spaces' => ['  '], 'full-width space' => ['　']]);

function callbackPaylist(string $gateway): Paylist
{
    $user = paymentUser('0');
    $paylist = new Paylist();
    $paylist->userid = $user->id;
    $paylist->total = '100';
    $paylist->invoice_id = paymentInvoice($user, '100')->id;
    $paylist->tradeno = bin2hex(random_bytes(8));
    $paylist->gateway = $gateway;
    $paylist->save();

    return $paylist;
}

function callbackSend(Base $gateway, string $body = '', array $headers = []): ResponseInterface
{
    $factory = new HttpFactory();
    $request = (new DecoratedServerRequestFactory($factory))
        ->createServerRequest('POST', '/payment/notify/' . $gateway::_name())
        ->withBody(Utils::streamFor($body));

    foreach ($headers as $name => $value) {
        $request = $request->withHeader($name, $value);
    }

    return $gateway->notify($request, (new DecoratedResponseFactory($factory, $factory))->createResponse(), []);
}

function callbackEpay(string $tradeNo, string $key, string $money = '100', Epay $epay = new Epay(), string $gatewayNo = '1'): string
{
    $params = ['money' => $money, 'out_trade_no' => $tradeNo, 'pid' => '1000', 'trade_no' => $gatewayNo, 'trade_status' => 'TRADE_SUCCESS'];
    $_GET = [
        ...$params,
        'sign' => hash('sha256', urldecode(http_build_query($params)) . $key),
        'sign_type' => 'SHA256',
    ];

    return (string) callbackSend($epay)->getBody();
}

/**
 * @param list<Response|Throwable> $answers
 * @param list<string>|false $addresses
 */
function callbackEpayGateway(array $answers, ArrayObject $asked, array|false $addresses): Epay
{
    $handler = HandlerStack::create(new MockHandler($answers));
    $handler->push(Middleware::history($asked));

    return new Epay(new Client(['handler' => $handler]), static fn (string $host): array|false => $host === 'pay.example.com' ? $addresses : false);
}

function callbackOrder(Paylist $paylist, array $changes = []): Response
{
    $order = ['code' => 1, 'msg' => 'succ', 'trade_no' => '1', 'out_trade_no' => $paylist->tradeno, 'pid' => '1000', 'money' => '100.00', 'status' => 1];

    return new Response(200, [], (string) json_encode([...$order, ...$changes]));
}

function callbackLogged(Paylist $paylist): string
{
    return SysLog::query()->where('channel', 'payment')->where('message', 'like', '%' . $paylist->tradeno . '%')->pluck('message')->implode("\n");
}

function callbackStripe(string $tradeNo, string $secret, int $amount = 1406, string $currency = 'usd'): int
{
    $payload = json_encode([
        'id' => 'evt_test',
        'object' => 'event',
        'type' => 'payment_intent.succeeded',
        'data' => ['object' => [
            'object' => 'payment_intent',
            'status' => 'succeeded',
            'amount_received' => $amount,
            'currency' => $currency,
            'metadata' => ['trade_no' => $tradeNo],
        ]],
    ]);

    return callbackSend(new Stripe(), $payload, [
        'Stripe-Signature' => WebhookSignature::generateSignatureHeader($payload, $secret),
    ])->getStatusCode();
}

/**
 * A PayPal that knows one webhook and says SUCCESS to a notification that is posted back as its documentation asks:
 * https://developer.paypal.com/api/webhooks/v1/verify-webhook-signature-post
 */
function callbackPaypal(string $tradeNo, array $headers, string $webhook): int
{
    $event = '{"id": "WH-1", "event_type": "PAYMENT.CAPTURE.COMPLETED", "summary": "a\/b \u00e9", "resource": '
        . '{"status": "COMPLETED", "invoice_id": "' . $tradeNo . '", "amount": {"value": "14.06", "currency_code": "USD"}}}';
    $transmission = [
        'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
        'PAYPAL-CERT-URL' => 'https://api.paypal.com/v1/notifications/certs/CERT-1',
        'PAYPAL-TRANSMISSION-ID' => 'b2384410-f8d2-11ef-a0a9-37ea9ae0a5aa',
        'PAYPAL-TRANSMISSION-SIG' => 'c2lnbmF0dXJl',
        'PAYPAL-TRANSMISSION-TIME' => '2026-12-25T06:00:00Z',
    ];
    $posted_back = [
        'auth_algo' => 'SHA256withRSA',
        'cert_url' => 'https://api.paypal.com/v1/notifications/certs/CERT-1',
        'transmission_id' => 'b2384410-f8d2-11ef-a0a9-37ea9ae0a5aa',
        'transmission_sig' => 'c2lnbmF0dXJl',
        'transmission_time' => '2026-12-25T06:00:00Z',
        'webhook_id' => '8PT597110X687430L',
    ];
    $paypal = static function (RequestInterface $request) use ($event, $posted_back, $webhook): PromiseInterface {
        $body = (string) $request->getBody();
        $sent = json_decode($body, true) ?? [];
        unset($sent['webhook_event']);
        ksort($sent);

        return Create::promiseFor(new Response(200, [], match ($request->getUri()->getPath()) {
            '/v1/oauth2/token' => '{"access_token":"token","token_type":"Bearer"}',
            '/v1/notifications/webhooks' => json_encode(['webhooks' => [
                ['id' => '0EH40505U7160970P', 'url' => 'https://other.example.com/payment/notify/paypal'],
                ['id' => '8PT597110X687430L', 'url' => $webhook],
            ]]),
            '/v1/notifications/verify-webhook-signature' => $sent === $posted_back && str_contains($body, $event)
                ? '{"verification_status":"SUCCESS"}'
                : '{"verification_status":"FAILURE"}',
        }));
    };

    return callbackSend(
        new PayPal(new Exchange(), new Client(['handler' => $paypal])),
        $event,
        array_filter($headers + $transmission)
    )->getStatusCode();
}

function callbackPaid(Paylist $paylist): array
{
    return [
        (new Paylist())->find($paylist->id)->status,
        (new Invoice())->find($paylist->invoice_id)->status,
    ];
}

it('accepts an EPay notification signed with the merchant key', function () {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');

    expect(callbackEpay($paylist->tradeno, 'merchant-key'))->toBe('success')
        ->and(callbackPaid($paylist))->toBe([1, 'paid_gateway']);
});

it('refuses EPay notifications while the merchant key is empty', function (string $key) {
    Config::set('epay_key', $key);
    $paylist = callbackPaylist('EPay Alipay');

    expect(callbackEpay($paylist->tradeno, $key))->toBe('failed')
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with('empty_keys');

it('refuses Smogate notifications while the app secret is empty', function (string $key) {
    $data = ['out_trade_no' => 'test', 'total_amount' => '100'];

    Config::set('smogate_app_secret', 'app-secret');
    expect((new Smogate())->verify($data, md5('out_trade_no=test&total_amount=100app-secret')))->toBeTrue();

    Config::set('smogate_app_secret', $key);
    expect((new Smogate())->verify($data, md5('out_trade_no=test&total_amount=100' . $key)))->toBeFalse();
})->with('empty_keys');

it('accepts a Stripe event signed with the endpoint secret', function () {
    Config::set('stripe_endpoint_secret', 'whsec_test');
    $paylist = callbackPaylist('Stripe');

    expect(callbackStripe($paylist->tradeno, 'whsec_test'))->toBe(204)
        ->and(callbackPaid($paylist))->toBe([1, 'paid_gateway']);
});

it('refuses Stripe events while the endpoint secret is empty', function (string $secret) {
    Config::set('stripe_endpoint_secret', $secret);
    $paylist = callbackPaylist('Stripe');

    expect(callbackStripe($paylist->tradeno, $secret))->toBe(400)
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with('empty_keys');

it('refuses Cryptomus notifications while the API key is empty', function (string $key) {
    $data = ['additional_data' => '{"tradeno":"test"}', 'is_final' => true, 'status' => 'paid'];
    $signed = static fn (string $key): array => [
        ...$data,
        'sign' => md5(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)) . $key),
    ];
    // notify() 直接读 php://input，命令行下喂不进数据
    $verify = new ReflectionMethod(Cryptomus::class, 'hashEqual');

    Config::set('cryptomus_api_key', 'api-key');
    expect($verify->invoke(new Cryptomus(), $signed('api-key')))->toBeTrue();

    Config::set('cryptomus_api_key', $key);
    expect($verify->invoke(new Cryptomus(), $signed($key)))->toBeFalse()
        ->and($verify->invoke(new Cryptomus(), $signed('')))->toBeFalse();
})->with('empty_keys');

it('compares the amount of a payment', function (string $money, array $paid) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');
    $paylist->update(['asked_amount' => '100', 'asked_currency' => 'CNY']);

    callbackEpay($paylist->tradeno, 'merchant-key', $money);

    expect(callbackPaid($paylist))->toBe($paid)
        ->and((new SysLog())->where('message', 'like', '%' . $paylist->tradeno . '%')->exists())->toBe($paid[0] === 0);
})->with([
    ['100.00', [1, 'paid_gateway']],
    ['0.01', [0, 'unpaid']],
]);

it('compares the currency of a payment', function (int $amount, string $currency, array $paid) {
    Config::set('stripe_endpoint_secret', 'whsec_test');
    $paylist = callbackPaylist('Stripe');
    $paylist->update(['asked_amount' => '1406', 'asked_currency' => 'USD']);

    callbackStripe($paylist->tradeno, 'whsec_test', $amount, $currency);

    expect(callbackPaid($paylist))->toBe($paid);
})->with([
    [1406, 'usd', [1, 'paid_gateway']],
    [1406, 'jpy', [0, 'unpaid']],
    [1, 'usd', [0, 'unpaid']],
]);

it('checks the parameters of an EPay notification', function (array $params) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');
    $params += ['money' => '100', 'out_trade_no' => $paylist->tradeno, 'trade_status' => 'TRADE_SUCCESS'];
    ksort($params);
    $_GET = [...$params, 'sign' => hash('sha256', stripslashes(urldecode(http_build_query($params))) . 'merchant-key')];

    expect((string) callbackSend(new Epay())->getBody())->toBe('failed')
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid']);
})->with([
    'value' => [['name' => 'a&b']],
    'name' => [['name=a&b' => 'c']],
    'notify_url' => [['notify_url' => 'https://example.com/']],
    'backslash in a value' => [['name' => 'a\\b']],
    'backslash in a name' => [['mo\\ney' => '100']],
]);

it('needs the amount in an EPay notification', function (array $money) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');
    $params = $money + ['out_trade_no' => $paylist->tradeno, 'trade_status' => 'TRADE_SUCCESS'];
    $_GET = [...$params, 'sign' => hash('sha256', urldecode(http_build_query(array_filter($params))) . 'merchant-key')];

    expect((string) callbackSend(new Epay())->getBody())->toBe('failed')
        ->and(callbackPaid($paylist))->toBe([0, 'unpaid'])
        ->and(callbackLogged($paylist))->toContain('不是数字');
})->with(['none' => [[]], 'empty' => [['money' => '']], 'text' => [['money' => 'abc']]]);

it('compares a payment that began before 26.4 with its total', function (string $money, array $paid) {
    Config::set('epay_key', 'merchant-key');
    $paylist = callbackPaylist('EPay Alipay');

    callbackEpay($paylist->tradeno, 'merchant-key', $money);

    expect(callbackPaid($paylist))->toBe($paid)
        ->and(callbackLogged($paylist) === '')->toBe($paid[0] === 1);
})->with([
    ['100.00', [1, 'paid_gateway']],
    ['0.01', [0, 'unpaid']],
]);

it('compares it in the unit of Stripe', function (int $amount, string $currency, array $paid) {
    Config::set('stripe_endpoint_secret', 'whsec_test');
    $paylist = callbackPaylist('Stripe');

    callbackStripe($paylist->tradeno, 'whsec_test', $amount, $currency);

    expect(callbackPaid($paylist))->toBe($paid);
})->with([
    [10000, 'cny', [1, 'paid_gateway']],
    [100, 'cny', [0, 'unpaid']],
    [1406, 'usd', [1, 'paid_gateway']],
]);

describe('EPay order check', function () {
    beforeEach(function () {
        Config::set('epay_url', 'https://pay.example.com');
        Config::set('epay_pid', '1000');
        Config::set('epay_key', 'merchant-key');
        siteSetting('epay_check_order', true);
        $this->paylist = callbackPaylist('EPay Alipay');
        $this->paylist->update(['asked_amount' => '100', 'asked_currency' => 'CNY']);
        $this->asked = new ArrayObject();
        $this->addresses = ['192.0.2.1'];
        $this->notify = fn (array $answers, string $money = '100', string $gatewayNo = '1'): string => callbackEpay(
            $this->paylist->tradeno,
            'merchant-key',
            $money,
            callbackEpayGateway($answers, $this->asked, $this->addresses),
            $gatewayNo
        );
    });

    it('settles a payment that the gateway has received, and asks once', function (array $order) {
        expect(($this->notify)([callbackOrder($this->paylist, $order)]))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([1, 'paid_gateway'])
            ->and(($this->notify)([]))->toBe('success')
            ->and($this->asked)->toHaveCount(1)
            ->and((string) $this->asked[0]['request']->getUri())
            ->toBe('https://pay.example.com/api.php?act=order&pid=1000&key=merchant-key&out_trade_no=' . $this->paylist->tradeno)
            ->and($this->asked[0]['options']['connect_timeout'])->toBe(2)
            ->and($this->asked[0]['options']['timeout'])->toBe(5)
            ->and(callbackLogged($this->paylist))->toBe('');
    })->with(['numbers' => [[]], 'numbers as text' => [['code' => '1', 'status' => '1']], 'money as a number' => [['money' => 100]]]);

    it('settles by the amount the gateway gives for the order', function (string $notified, string $received, array $paid) {
        ($this->notify)([callbackOrder($this->paylist, ['money' => $received])], $notified);

        expect(callbackPaid($this->paylist))->toBe($paid)
            ->and(callbackLogged($this->paylist) === '')->toBe($paid[0] === 1);
    })->with([
        ['100', '0.01', [0, 'unpaid']],
        ['0.01', '100.00', [1, 'paid_gateway']],
    ]);

    it('refuses a payment that the gateway has not received', function (array $order, string $logged) {
        expect(($this->notify)([callbackOrder($this->paylist, $order)]))->toBe('failed')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(1)
            ->and(callbackLogged($this->paylist))
            ->toContain('签名对得上，网关说没有收到这笔钱，商户密钥可能已经泄露')
            ->toContain($logged)
            ->not->toContain('没问到');
    })->with([
        'not paid' => [['status' => 0], '"status":0'],
        'an error' => [['code' => -1], '"code":-1'],
        'another order' => [['out_trade_no' => 'another'], '"out_trade_no":"another"'],
        'no amount' => [['money' => null], '"money":null'],
    ]);

    it('asks for the order that was paid when the gateway has two with this number', function () {
        $answers = [callbackOrder($this->paylist, ['status' => 0]), callbackOrder($this->paylist, ['trade_no' => '2'])];

        expect(($this->notify)($answers, '100', '2'))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([1, 'paid_gateway'])
            ->and($this->asked)->toHaveCount(2)
            ->and((string) $this->asked[1]['request']->getUri())->toEndWith('&out_trade_no=' . $this->paylist->tradeno . '&trade_no=2')
            ->and(callbackLogged($this->paylist))->toBe('');
    });

    it('refuses a payment when that order is not paid either', function (array $order) {
        $answers = [callbackOrder($this->paylist, ['status' => 0]), callbackOrder($this->paylist, ['trade_no' => '2', ...$order])];

        expect(($this->notify)($answers, '100', '2'))->toBe('failed')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(2)
            ->and(callbackLogged($this->paylist))->toContain('网关说没有收到这笔钱');
    })->with(['not paid' => [['status' => 0]], 'another order' => [['out_trade_no' => 'another']], 'no amount' => [['money' => null]]]);

    it('tells of a payment that is not at the gateway', function (string $first, array $then) {
        $answers = [new Response(200, [], $first), ...array_map(static fn (int $status): Response => new Response($status, [], '{"code":-1,"msg":"订单号不存在"}'), $then)];

        expect(($this->notify)($answers, '100', '2'))->toBe('failed')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(count($answers))
            ->and(callbackLogged($this->paylist))
            ->toContain('商户密钥可能已经泄露')->toContain($first)->not->toContain('没问到');
    })->with([
        'no such order' => ['{"code":-1,"msg":"订单号不存在"}', [200]],
        'no answer about the other number' => ['{"code":1,"status":0}', [502, 502]],
    ]);

    it('refuses a payment while the gateway gives no answer', function (Response|Throwable $answer, string $reason, array|false $addresses) {
        $this->addresses = $addresses;

        expect(($this->notify)([$answer, $answer]))->toBe('failed')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(2)
            ->and(callbackLogged($this->paylist))->toContain("没问到（{$reason}、{$reason}；")->not->toContain('没有收到')
            ->and($this->asked[0]['options']['curl'][CURLOPT_RESOLVE])->toContain($addresses ? 'pay.example.com:443:192.0.2.1' : '-pay.example.com:443')
            ->and($this->asked[1]['options']['curl'][CURLOPT_RESOLVE])->toContain('-pay.example.com:443');

        expect(($this->notify)([$answer, callbackOrder($this->paylist)]))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([1, 'paid_gateway']);
    })->with([
        'timeout' => [new ConnectException('timed out', new Request('GET', 'https://pay.example.com/'), null, ['errno' => CURLE_OPERATION_TIMEDOUT]), 'Timeout was reached'],
        'page' => [new Response(200, [], '<html></html>'), '不是 JSON'],
        'error' => [new Response(502, [], '{"code":1}'), 'HTTP 502'],
    ])->with(['one address' => [['192.0.2.1']], 'no address found' => [false]]);

    it('asks the next address of the gateway when one gives no answer', function () {
        $this->addresses = ['192.0.2.1', '192.0.2.2'];

        expect(($this->notify)([new Response(403), callbackOrder($this->paylist)]))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([1, 'paid_gateway'])
            ->and($this->asked)->toHaveCount(2)
            ->and(callbackLogged($this->paylist))->toBe('');

        foreach ($this->addresses as $i => $address) {
            expect($this->asked[$i]['request']->getUri()->getHost())->toBe('pay.example.com')
                ->and($this->asked[$i]['options']['curl'][CURLOPT_RESOLVE])->toContain("pay.example.com:443:{$address}")
                ->and($this->asked[$i]['options']['curl'][CURLOPT_FRESH_CONNECT])->toBeTrue();
        }
    });

    it('asks four times at most and logs why there was no answer', function () {
        $this->addresses = ['192.0.2.1', '192.0.2.2', '192.0.2.3', '192.0.2.4'];
        $error = static fn (int $number): Throwable => new ConnectException(
            'cURL error for https://pay.example.com/api.php?act=order&pid=1000&key=merchant-key',
            new Request('GET', 'https://pay.example.com/'),
            null,
            ['errno' => $number]
        );
        $answers = [
            new Response(403),
            $error(CURLE_SSL_PEER_CERTIFICATE),
            $error(CURLE_COULDNT_CONNECT),
            new Response(200, [], '<html></html>'),
            callbackOrder($this->paylist),
        ];
        $reasons = ['HTTP 403', curl_strerror(CURLE_SSL_PEER_CERTIFICATE), curl_strerror(CURLE_COULDNT_CONNECT), '不是 JSON'];

        expect(($this->notify)($answers))->toBe('failed')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(4)
            ->and($this->asked[2]['options']['curl'][CURLOPT_RESOLVE])->toContain('pay.example.com:443:192.0.2.3')
            ->and($this->asked[3]['options']['curl'][CURLOPT_RESOLVE])->toBe(['-pay.example.com:80', '-pay.example.com:443'])
            ->and(callbackLogged($this->paylist))
            ->toContain('没问到（' . implode('、', $reasons) . '；')
            ->not->toContain('merchant-key');
    });

    it('opens a new connection each time it asks', function (string $host, ?Closure $resolve, string $answer, array $paid, string $asked) {
        $server = proc_open(
            [PHP_BINARY, BASE_PATH . '/tests/Fixtures/gateway-addresses.php', (string) callbackOrder($this->paylist)->getBody()],
            [['pipe', 'r'], ['pipe', 'w']],
            $pipes
        );
        $port = (int) fgets($pipes[1]);
        Config::set('epay_url', "http://{$host}:{$port}");

        $body = callbackEpay($this->paylist->tradeno, 'merchant-key', '100', new Epay(new Client(['proxy' => '']), $resolve));
        fclose($pipes[0]);
        $log = stream_get_contents($pipes[1]);
        proc_close($server);

        expect($body)->toBe($answer)
            ->and(callbackPaid($this->paylist))->toBe($paid)
            ->and($log)->toBe($asked);
    })->with([
        'two addresses' => [
            'pay.example.com',
            static fn (): array => ['127.0.0.1', '127.0.0.2'],
            'success',
            [1, 'paid_gateway'],
            "127.0.0.1 over connection 1\n127.0.0.2 over connection 2\n",
        ],
        'where the name leads after other addresses' => [
            'localhost',
            static fn (): array => ['127.0.0.3', '127.0.0.4'],
            'failed',
            [0, 'unpaid'],
            "127.0.0.1 over connection 1\n",
        ],
        'an address in place of a name' => [
            '127.0.0.1',
            null,
            'failed',
            [0, 'unpaid'],
            "127.0.0.1 over connection 1\n127.0.0.1 over connection 2\n",
        ],
    ]);

    it('keeps the merchant key out of the logs and the answer', function (Closure $answer) {
        $file = tempnam(sys_get_temp_dir(), 'epay');
        $previous = ini_set('error_log', $file);

        try {
            $body = ($this->notify)([$answer(), $answer()]);
            $logged = file_get_contents($file);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }

        expect(callbackLogged($this->paylist))->not->toBe('')
            ->and($body . $logged . SysLog::query()->pluck('message')->implode(''))->not->toContain('merchant-key');
    })->with([
        'exception' => [static fn (): Throwable => new ConnectException(
            'cURL error 28 for https://pay.example.com/api.php?act=order&pid=1000&key=merchant-key',
            new Request('GET', 'https://pay.example.com/api.php?act=order&pid=1000&key=merchant-key')
        )],
        'answer' => [static fn (): Response => new Response(200, [], '{"code":-3,"msg":"merchant-key is wrong"}')],
    ]);

    it('asks nothing about a payment it does not know', function (string $gateway) {
        $this->paylist->update(['gateway' => $gateway]);

        expect(($this->notify)([]))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([0, 'unpaid'])
            ->and($this->asked)->toHaveCount(0);
    })->with(['Stripe', '']);

    it('asks nothing while the setting is off', function () {
        siteSetting('epay_check_order', false);

        expect(($this->notify)([]))->toBe('success')
            ->and(callbackPaid($this->paylist))->toBe([1, 'paid_gateway'])
            ->and($this->asked)->toHaveCount(0);
    });
});

it('settles a PayPal notification that PayPal confirms', function (array $headers, ?string $webhook, int $status, array $paid) {
    Config::set('paypal_client_id', 'test-id');
    Config::set('paypal_client_secret', 'test-secret');
    $paylist = callbackPaylist('PayPal');
    $paylist->update(['asked_amount' => '14.06', 'asked_currency' => 'USD']);

    expect(callbackPaypal($paylist->tradeno, $headers, $webhook ?? PayPal::getCallbackUrl()))->toBe($status)
        ->and(callbackPaid($paylist))->toBe($paid);
})->with([
    'as PayPal sends it' => [[], null, 204, [1, 'paid_gateway']],
    'another signature' => [['PAYPAL-TRANSMISSION-SIG' => 'b3RoZXI='], null, 400, [0, 'unpaid']],
    'no signature' => [['PAYPAL-TRANSMISSION-SIG' => ''], null, 400, [0, 'unpaid']],
    // PayPal sends it again after an answer that is no 2xx.
    'webhook not set up for this site' => [[], 'https://example.org/payment/notify/paypal', 503, [0, 'unpaid']],
]);

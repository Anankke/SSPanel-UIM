<?php

declare(strict_types=1);

namespace App\Services\Gateway {
    // Smogate 直接调用 curl_*，在它的命名空间里顶替，测试不出网
    function curl_setopt(\CurlHandle $handle, int $option, mixed $value): bool
    {
        if ($option === CURLOPT_POSTFIELDS) {
            \SmogateApi::$posted = $value;
        }

        return \curl_setopt($handle, $option, $value);
    }

    function curl_exec(\CurlHandle $handle): string|bool
    {
        return \SmogateApi::$reply;
    }
}

namespace {
    use App\Models\Config;
    use App\Models\Invoice;
    use App\Models\Paylist;
    use App\Models\User;
    use App\Services\DB;
    use App\Services\Gateway\Smogate;
    use Illuminate\Database\MySqlConnection;

    final class SmogateApi
    {
        public static array $posted = [];
        public static string|false $reply = false;
    }

    beforeEach(function () {
        DB::init();
        DB::connection()->beginTransaction();
        importTestSettings();
        Config::set('smogate_app_id', 'test-app');
        Config::set('smogate_app_secret', 'test-secret');
        $this->userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64)';
        SmogateApi::$posted = [];
        SmogateApi::$reply = '{"data":"https://qr.alipay.com/test"}';
    });

    afterEach(function () {
        $_SERVER['HTTP_USER_AGENT'] = $this->userAgent;
        SmogateApi::$reply = false;
        DB::connection()->rollBack();
    });

    it('starts a payment and returns the QR code', function () {
        $user = paymentUser('0');
        $invoice = paymentInvoice($user, '100');

        $result = assertJsonResponse(paymentCheckout(new Smogate(), $user, $invoice));
        $paylist = (new Paylist())->where('invoice_id', $invoice->id)->sole();

        expect($result)->toMatchArray([
            'ret' => 1,
            'type' => 'qrcode',
            'qrcode' => 'https://qr.alipay.com/test',
            'pid' => $paylist->tradeno,
        ])
            ->and($paylist->total)->toBe('100.00')
            ->and($paylist->status)->toBe(0)
            ->and($paylist->gateway)->toBe('支付宝在线充值')
            ->and(SmogateApi::$posted)->toMatchArray([
                'app_id' => 'test-app',
                'out_trade_no' => $paylist->tradeno,
                'total_amount' => 10000,
            ])
            ->and((new Smogate())->verify(SmogateApi::$posted, SmogateApi::$posted['sign']))->toBeTrue();
    });

    it('starts a payment for a browser that sends no user agent', function () {
        unset($_SERVER['HTTP_USER_AGENT']);
        $user = paymentUser('0');
        $invoice = paymentInvoice($user, '100');

        expect(assertJsonResponse(paymentCheckout(new Smogate(), $user, $invoice)))
            ->toMatchArray(['ret' => 1, 'type' => 'qrcode']);
    });

    it('reports an error when the gateway gives no usable answer', function (string|false $reply) {
        SmogateApi::$reply = $reply;
        $user = paymentUser('0');
        $invoice = paymentInvoice($user, '100');

        expect(assertJsonResponse(paymentCheckout(new Smogate(), $user, $invoice)))
            ->toBe(['ret' => 0, 'msg' => '请求支付失败，网关错误']);
    })->with([
        'connection failure' => [false],
        'empty body' => [''],
        'HTML error page' => ['<html>502</html>'],
        'no data' => ['{}'],
    ]);

    it('charges the invoice price whatever amount the request carries', function (string $amount) {
        if (DB::connection() instanceof MySqlConnection) {
            DB::connection()->statement("SET SESSION sql_mode = ''");
        }

        $user = paymentUser('0');
        $invoice = paymentInvoice($user, '19.99');

        paymentCheckout(new Smogate(), $user, $invoice, ['amount' => $amount]);
        $paylist = (new Paylist())->where('invoice_id', $invoice->id)->sole();
        (new Smogate())->postPaymentWithoutAmount($paylist->tradeno);

        expect(SmogateApi::$posted['total_amount'])->toBe(1999)
            ->and($paylist->total)->toBe('19.99')
            ->and((new Invoice())->find($invoice->id)->status)->toBe('paid_gateway')
            ->and((new User())->find($user->id)->money)->toBe(0.0);
    })->with(['0.01', '184467440737095557.12']);

    it('settles only its own payments', function () {
        $user = paymentUser('0');
        $invoice = paymentInvoice($user, '100');
        $paylist = Paylist::query()->create([
            'userid' => $user->id, 'total' => '100', 'invoice_id' => $invoice->id, 'tradeno' => bin2hex(random_bytes(8)), 'gateway' => 'EPay Alipay',
        ]);

        (new Smogate())->postPaymentWithoutAmount($paylist->tradeno);

        expect($paylist->fresh()->status)->toBe(0)
            ->and($invoice->fresh()->status)->toBe('unpaid');
    });

    it('refuses an invoice that does not exist', function () {
        $user = paymentUser('0');
        $invoice = new Invoice();
        $invoice->id = 0;

        expect(assertJsonResponse(paymentCheckout(new Smogate(), $user, $invoice)))
            ->toBe(['ret' => 0, 'msg' => 'Invoice not found'])
            ->and(SmogateApi::$posted)->toBe([]);
    });
}

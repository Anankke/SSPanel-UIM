<?php

declare(strict_types=1);

use App\Models\Config;
use App\Models\Paylist;
use App\Models\User;
use App\Services\DB;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();

    foreach ([
        'enable_v2board_api' => 1, 'enable_rate_limit' => 0, 'payment_gateway' => ['epay'], 'epay_alipay' => 1, 'epay_wechat' => 1,
        'epay_url' => 'https://pay.example.com/', 'epay_pid' => '1000', 'epay_key' => 'merchant-key', 'epay_sign_type' => 'md5', 'appName' => 'A & B 站',
    ] as $item => $value) {
        Config::set($item, $value);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->user = User::find(paymentUser('0')->id);
    $this->invoice = paymentInvoice($this->user, '10.50');
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

/**
 * @return array<string, string> what the gateway is asked to collect
 */
function epayAsked(string $link): array
{
    expect($link)->toStartWith('https://pay.example.com/submit.php?');
    parse_str((string) parse_url($link, PHP_URL_QUERY), $asked);

    return $asked;
}

it('sends the browser to the page of the gateway with what is to be paid', function (string $type, string $gateway) {
    $this->user->isLogin = true;
    $GLOBALS['user'] = $this->user;
    $asked = epayAsked($this->post('/user/payment/purchase/epay', ['invoice_id' => $this->invoice->id, 'type' => $type])->getHeaderLine('HX-Redirect'));
    $attempt = Paylist::where('invoice_id', $this->invoice->id)->sole();
    $signed = array_diff_key($asked, ['sign' => 0, 'sign_type' => 0]);
    ksort($signed);

    expect($attempt->gateway)->toBe($gateway)
        ->and($asked)->toMatchArray(['pid' => '1000', 'type' => $type, 'out_trade_no' => $attempt->tradeno, 'money' => '10.50', 'sitename' => 'A & B 站', 'sign_type' => 'MD5'])
        ->and($asked['notify_url'])->toEndWith('/payment/notify/epay')
        ->and($asked['return_url'])->toEndWith('/user/invoice/' . $this->invoice->id . '/view')
        ->and($asked['sign'])->toBe(md5(urldecode(http_build_query($signed)) . 'merchant-key'));
})->with([['alipay', 'EPay Alipay'], ['wxpay', 'EPay WeChat']]);

it('gives other clients the page as a link', function () {
    $GLOBALS['user'] = null;
    $answer = json_decode((string) $this->post('/api/v1/user/order/checkout', ['trade_no' => (string) $this->invoice->order_id, 'method' => 11], [
        'Authorization' => $this->user->api_token,
    ])->getBody(), true);

    expect($answer['type'])->toBe(1)
        ->and(epayAsked($answer['data'])['out_trade_no'])->toBe(Paylist::where('invoice_id', $this->invoice->id)->sole()->tradeno);
});

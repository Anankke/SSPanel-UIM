<?php

declare(strict_types=1);

use App\Controllers\UserApi\PaymentMethod;
use App\Controllers\UserApi\RequestRefused;
use App\Models\Config;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\DB;
use App\Services\Purchase\Content;
use App\Services\Purchase\Purchase;
use App\Services\Wallet;
use GuzzleHttp\Psr7\Response;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

beforeEach(function () {
    DB::connection()->beginTransaction();
    importTestSettings();

    foreach (['enable_v2board_api' => 1, 'enable_rate_limit' => 0, 'activate_immediately' => 1] as $item => $value) {
        Config::set($item, $value);
    }

    $this->previousUser = $GLOBALS['user'] ?? null;
    $GLOBALS['user'] = null;
    $this->user = User::find(paymentUser('50')->id);
    $this->call = function (string $method, string $path, array $body = [], ?User $user = null): array {
        $headers = ['Authorization' => ($user ?? $this->user)->api_token];
        $response = $method === 'GET'
            ? $this->get('/api/v1/user' . $path, $headers)
            : $this->post('/api/v1/user' . $path, $body, $headers);

        return json_decode((string) $response->getBody(), true) + ['code' => $response->getStatusCode()];
    };
    $this->product = function (int $days, string $price, string $periods = '', array $change = []): Product {
        $product = new Product();
        $product->type = 'tabp';
        $product->name = 'V2Board plan';
        $product->price = $price;
        $product->content = Content::of('tabp', [
            'time' => $days,
            'class_time' => $days,
            'bandwidth' => 100,
            'class' => 1,
            'ip_limit' => 3,
            'description' => "fast\nfor video",
            'periods' => $periods,
        ])->toJson('tabp');
        $product->limit = json_encode(['class_required' => '', 'node_group_required' => '', 'new_user_required' => 0]);
        $product->status = 1;
        $product->stock = -1;
        $product->fill($change);
        $product->save();

        return $product;
    };
    $this->buy = fn (Product $product, string $period = 'month_price', array $more = []): string => ($this->call)(
        'POST',
        '/order/save',
        ['plan_id' => $product->id, 'period' => $period] + $more
    )['data'];
});

afterEach(function () {
    $GLOBALS['user'] = $this->previousUser;
    DB::connection()->rollBack();
});

describe('plans', function () {
    it('names the periods the way clients know them, with null for those not sold', function () {
        $product = ($this->product)(30, '10.50', "90 28.00\n365 99.99\n45 15.00", ['stock' => 7]);
        $plan = ($this->call)('GET', '/plan/fetch?id=' . $product->id)['data'];

        expect($plan)->toMatchArray([
            'id' => $product->id,
            'content' => 'fast，for video，流量 100 GB，等级 1，最多 3 台设备同时在线',
            'transfer_enable' => 100,
            'device_limit' => 3,
            'capacity_limit' => 7,
            'month_price' => 1050,
            'quarter_price' => 2800,
            'half_year_price' => null,
            'year_price' => 9999,
            'two_year_price' => null,
            'three_year_price' => null,
            'onetime_price' => null,
            'reset_price' => null,
        ])->and(($this->call)('GET', '/plan/fetch')['data'])->toContain($plan);
    });

    it('leaves out what cannot be bought through the API', function (int $days, array $change) {
        $product = ($this->product)($days, '10', '', $change);

        expect(array_column(($this->call)('GET', '/plan/fetch')['data'], 'id'))->not->toContain($product->id)
            ->and(($this->call)('GET', '/plan/fetch?id=' . $product->id)['code'])->toBe(400)
            ->and(($this->call)('POST', '/order/save', ['plan_id' => $product->id, 'period' => 'month_price'])['code'])->toBe(400);
    })->with([
        'a week has no name' => [7, []],
        'taken off sale' => [30, ['status' => 0]],
        'traffic only' => [30, ['type' => 'bandwidth']],
    ]);

    it('shows the prices to renew at with the plan of the user', function () {
        $order = ($this->buy)(($this->product)(30, '10', '90 28'));
        ($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => 1]);
        runOrderJobs();

        expect(($this->call)('GET', '/getSubscribe')['data']['plan'])
            ->toMatchArray(['month_price' => 1000, 'quarter_price' => 2800, 'reset_price' => null]);
    });
});

describe('orders', function () {
    it('places an order for the period chosen', function () {
        $product = ($this->product)(30, '10', '90 28.00');
        $trade_no = ($this->call)('POST', '/order/save', ['plan_id' => (string) $product->id, 'period' => 'quarter_price'])['data'];

        expect($trade_no)->toBeString()
            ->and(Order::find((int) $trade_no)->content()->time)->toBe(90)
            ->and(($this->call)('GET', '/order/detail?trade_no=' . $trade_no)['data'])->toMatchArray([
                'trade_no' => $trade_no,
                'plan_id' => $product->id,
                'period' => 'quarter_price',
                'status' => 0,
                'total_amount' => 0,
                'discount_amount' => null,
                'balance_amount' => 2800,
            ])
            ->and(($this->call)('GET', '/order/check?trade_no=' . $trade_no)['data'])->toBe(0)
            ->and(($this->call)('GET', '/order/fetch?status=0')['data'])->toHaveCount(1)
            ->and(($this->call)('GET', '/order/fetch?status=3')['data'])->toBe([]);
    });

    it('refuses a period that is not sold', function (string $period) {
        $product = ($this->product)(30, '10');

        expect(($this->call)('POST', '/order/save', ['plan_id' => $product->id, 'period' => $period]))
            ->toMatchArray(['code' => 400, 'message' => '这个周期不能购买，请换一个'])
            ->and(Order::where('user_id', $this->user->id)->exists())->toBeFalse();
    })->with(['year_price', 'onetime_price', 'unknown', '']);

    it('takes a coupon off the price', function (string $type, string $value, array $told, int $total) {
        $coupon = new UserCoupon();
        $coupon->code = 'v2b' . bin2hex(random_bytes(4));
        $coupon->content = json_encode(['type' => $type, 'value' => $value]);
        $coupon->limit = json_encode(['product_id' => '', 'use_time' => -1, 'total_use_time' => -1, 'new_user' => 0, 'disabled' => 0]);
        $coupon->expire_time = 0;
        $coupon->save();
        $product = ($this->product)(30, '10');
        $code = strtoupper($coupon->code);

        expect(($this->call)('POST', '/coupon/check', ['code' => $code, 'plan_id' => $product->id])['data'])->toMatchArray($told)
            ->and(($this->call)('POST', '/coupon/check', ['code' => $code])['data'])->toMatchArray($told)
            ->and(($this->call)('POST', '/coupon/check', ['code' => 'unknown', 'plan_id' => $product->id])['code'])->toBe(400);

        $trade_no = ($this->buy)($product, 'month_price', ['coupon_code' => $code]);

        expect(($this->call)('GET', '/order/detail?trade_no=' . $trade_no)['data'])
            ->toMatchArray(['total_amount' => 0, 'balance_amount' => $total, 'discount_amount' => 1000 - $total]);

        $coupon->limit = json_encode(['disabled' => 1] + json_decode($coupon->limit, true));
        $coupon->save();

        expect(($this->call)('POST', '/coupon/check', ['code' => $code])['code'])->toBe(400);
    })->with([
        ['percentage', '20', ['type' => 2, 'value' => 20], 800],
        ['fixed', '1.50', ['type' => 1, 'value' => 150], 850],
    ]);

    it('looks at the period of a coupon only when a theme names one', function () {
        $coupon = new UserCoupon();
        $coupon->code = 'v2b' . bin2hex(random_bytes(4));
        $coupon->content = '{"type":"percentage","value":"20"}';
        $coupon->limit = '{"product_id":"","periods":"365,730","start_time":1700000000,"use_time":-1,"total_use_time":-1,"new_user":0,"disabled":0}';
        $coupon->expire_time = 0;
        $coupon->save();
        $product = ($this->product)(30, '10', "365 100");
        $check = fn (array $body): array => ($this->call)('POST', '/coupon/check', ['code' => $coupon->code] + $body);

        expect($check(['plan_id' => $product->id])['data'])->toMatchArray(['limit_period' => ['year_price', 'two_year_price'], 'started_at' => 1700000000])
            ->and($check(['plan_id' => $product->id, 'period' => 'year_price'])['data']['code'])->toBe($coupon->code)
            ->and($check(['plan_id' => $product->id, 'period' => 'month_price'])['message'])->toBe('优惠码不适用于这个周期')
            ->and($check(['plan_id' => $product->id, 'period' => 'reset_price'])['code'])->toBe(400);

        $coupon->limit = json_encode(['start_time' => time() + 100] + json_decode($coupon->limit, true));
        $coupon->save();

        expect($check([])['message'])->toBe('优惠码还没到开始时间');
    });

    it('cancels only an order of the user that is not paid', function () {
        $product = ($this->product)(30, '10', '', ['stock' => 5]);
        $order = ($this->buy)($product);
        $stranger = User::find(paymentUser('0')->id);

        foreach (['detail?trade_no=', 'check?trade_no='] as $path) {
            expect(($this->call)('GET', '/order/' . $path . $order, [], $stranger)['message'])->toBe('订单不存在');
        }

        expect(($this->call)('POST', '/order/cancel', ['trade_no' => $order], $stranger)['message'])->toBe('订单不存在')
            ->and(($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => 1], $stranger)['message'])->toBe('订单不存在')
            ->and(($this->call)('POST', '/order/cancel', ['trade_no' => $order])['data'])->toBeTrue()
            ->and(($this->call)('GET', '/order/check?trade_no=' . $order)['data'])->toBe(2);

        $paid = ($this->buy)($product);
        ($this->call)('POST', '/order/checkout', ['trade_no' => $paid, 'method' => 1]);

        expect(($this->call)('POST', '/order/cancel', ['trade_no' => $paid])['message'])->toBe('只能取消还没付款的订单')
            ->and((float) $this->user->fresh()->money)->toBe(40.0);
    });
});

describe('payment', function () {
    it('pays from a balance that covers the order, whatever method is sent', function (mixed $method) {
        Config::set('payment_gateway', ['stripe']);
        $order = ($this->buy)(($this->product)(30, '10'));

        expect(($this->call)('GET', '/order/detail?trade_no=' . $order)['data'])
            ->toMatchArray(['total_amount' => 0, 'balance_amount' => 1000])
            ->and((float) $this->user->fresh()->money)->toBe(50.0)
            ->and(($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => $method]))
            ->toMatchArray(['code' => 200, 'type' => -1, 'data' => true]);

        runOrderJobs();
        $user = $this->user->fresh();

        expect(($this->call)('GET', '/order/detail?trade_no=' . $order)['data'])
            ->toMatchArray(['status' => 3, 'total_amount' => 0, 'balance_amount' => 1000])
            ->and((float) $user->money)->toBe(40.0)
            ->and($user->class)->toBe(1);
    })->with([0, '3', null]);

    it('leaves a balance alone that does not cover the order until there is a way to pay the rest', function () {
        $order = ($this->buy)(($this->product)(30, '60'));

        expect(($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => 3]))
            ->toMatchArray(['code' => 400, 'message' => '余额不足，请选择支付方式'])
            ->and((float) $this->user->fresh()->money)->toBe(50.0)
            ->and(Invoice::where('order_id', (int) $order)->first()->status)->toBe('unpaid');
    });

    it('shows what the balance covers now, on top of what was paid from it before', function () {
        $order = ($this->buy)(($this->product)(30, '60'));
        $amounts = fn (): array => array_intersect_key(
            ($this->call)('GET', '/order/detail?trade_no=' . $order)['data'],
            ['total_amount' => 0, 'balance_amount' => 0]
        );

        expect($amounts())->toEqual(['total_amount' => 1000, 'balance_amount' => 5000]);

        Purchase::payWithBalance(Invoice::where('order_id', (int) $order)->first());

        expect($amounts())->toEqual(['total_amount' => 1000, 'balance_amount' => 5000]);

        Wallet::credit($this->user->id, '4', 'top-up');

        expect($amounts())->toEqual(['total_amount' => 600, 'balance_amount' => 5400]);
    });

    it('has the traffic of the plan start over for the price of it', function () {
        $product = ($this->product)(30, '10');
        $product->update(['content' => json_encode(['reset_price' => '2.5'] + json_decode($product->content, true))]);
        $reset = fn (): array => ($this->call)('POST', '/order/save', ['plan_id' => $product->id, 'period' => 'reset_price']);

        expect($reset()['code'])->toBe(400);

        ($this->call)('POST', '/order/checkout', ['trade_no' => ($this->buy)($product)]);
        $this->user->update(['u' => 5, 'd' => 6]);
        $order = $reset()['data'];

        expect(($this->call)('GET', '/plan/fetch?id=' . $product->id)['data']['reset_price'])->toBe(250)
            ->and(($this->call)('GET', '/getSubscribe')['data']['plan']['reset_price'])->toBe(250)
            ->and(($this->call)('GET', '/order/detail?trade_no=' . $order)['data'])->toMatchArray(['period' => 'reset_price', 'type' => 4, 'total_amount' => 0, 'balance_amount' => 250])
            ->and(($this->call)('POST', '/order/checkout', ['trade_no' => $order])['data'])->toBeTrue()
            ->and($this->user->fresh()->only(['u', 'd', 'money']))->toBe(['u' => 0, 'd' => 0, 'money' => 37.5]);
    });

    it('tells what the plan that ends is worth, before and after, and pays with it', function () {
        Config::set('plan_change', 'credit');
        $first = ($this->buy)(($this->product)(30, '40'));
        ($this->call)('POST', '/order/checkout', ['trade_no' => $first]);
        $next = ($this->buy)(($this->product)(30, '45'));
        $told = fn (string $order): ?int => ($this->call)('GET', '/order/detail?trade_no=' . $order)['data']['refund_amount'];

        expect([$told($first), $told($next)])->toBe([null, 4000])
            ->and(($this->call)('GET', '/order/detail?trade_no=' . $next)['data']['total_amount'])->toBe(0)
            ->and(($this->call)('POST', '/order/checkout', ['trade_no' => $next])['data'])->toBeTrue()
            ->and([$told($next), (float) $this->user->fresh()->money])->toBe([4000, 5.0]);
    });

    it('takes a free order as paid whatever method is sent', function () {
        $order = ($this->buy)(($this->product)(30, '0'));

        expect(($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => 0]))
            ->toMatchArray(['type' => -1, 'data' => true]);
    });

    it('tops up, which cannot be paid from the balance', function (mixed $cents, ?string $price) {
        $answer = ($this->call)('POST', '/order/save', ['plan_id' => 0, 'period' => 'deposit', 'deposit_amount' => $cents]);

        if ($price === null) {
            expect($answer['message'])->toBe('充值金额无效');

            return;
        }

        expect(Order::find((int) $answer['data'])->price)->toBe($price)
            ->and(($this->call)('GET', '/order/detail?trade_no=' . $answer['data'])['data'])
            ->toMatchArray([
                'period' => 'deposit',
                'plan_id' => 0,
                'total_amount' => (int) round((float) $cents),
                'balance_amount' => null,
            ])
            ->and(($this->call)('POST', '/order/checkout', ['trade_no' => $answer['data'], 'method' => 0])['message'])
            ->toBe('请选择支付方式');
    })->with([[1999, '19.99'], [19.99 * 100, '19.99'], ['500', '5.00'], [0, null], [-5, null], ['x', null]]);

    it('offers the methods that are on, each under its own number', function () {
        $ids = fn (): array => array_column(($this->call)('GET', '/order/getPaymentMethod')['data'], 'payment', 'id');

        expect($ids())->toBe([]);

        Config::set('payment_gateway', ['epay', 'paypal', 'stripe']);
        Config::set('epay_alipay', 0);
        Config::set('epay_wechat', 1);

        expect($ids())->toBe([3 => 'stripe', 12 => 'epay']);

        $order = ($this->buy)(($this->product)(30, '60'));

        expect(($this->call)('POST', '/order/checkout', ['trade_no' => $order, 'method' => 11])['message'])
            ->toBe('余额不足，请选择支付方式');
    });

    it('starts a payment for the user of the token, who comes back to where it was started', function (string $origin, string $back) {
        $stripe = new class() implements ClientInterface {
            public array $sent = [];

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->sent = $params;

                return ['{"id":"cs_test","object":"checkout.session","url":"https://checkout.stripe.com/c/pay/cs_test"}', 200, []];
            }
        };
        ApiRequestor::setHttpClient($stripe);
        exchangeRates(['USD' => 0.140625]);
        Config::set('payment_gateway', ['stripe']);
        Config::set('stripe_api_key', 'sk_test');
        Config::set('stripe_currency', 'USD');
        $order = ($this->buy)(($this->product)(30, '100'));

        try {
            $answer = json_decode((string) $this->post('/api/v1/user/order/checkout', ['trade_no' => $order, 'method' => 3], [
                'Authorization' => $this->user->api_token,
                'Origin' => $origin,
            ])->getBody(), true);
        } finally {
            ApiRequestor::setHttpClient(null);
            exchangeRates(null);
        }

        $attempt = DB::connection()->table('paylist')->orderBy('id', 'desc')->first();

        $invoice = Invoice::where('order_id', (int) $order)->first();

        expect($answer)->toMatchArray(['type' => 1, 'data' => 'https://checkout.stripe.com/c/pay/cs_test'])
            ->and((int) $attempt->userid)->toBe($this->user->id)
            ->and((float) $attempt->total)->toBe(50.0)
            ->and($invoice->status)->toBe('partially_paid')
            ->and((float) $this->user->fresh()->money)->toBe(0.0)
            ->and($stripe->sent['success_url'])->toBe(strtr($back, ['{order}' => $order, '{invoice}' => $invoice->id]));
    })->with([
        'a theme' => ['https://theme.example.com', 'https://theme.example.com/#/order/{order}'],
        'a theme on a port' => ['http://127.0.0.1:18081', 'http://127.0.0.1:18081/#/order/{order}'],
        'a client' => ['', 'https://test.example.com/user/invoice/{invoice}/view'],
        'a page of no origin' => ['null', 'https://test.example.com/user/invoice/{invoice}/view'],
        'more than an origin' => ['https://theme.example.com?a=b&c=d', 'https://test.example.com/user/invoice/{invoice}/view'],
        'another scheme' => ['chrome-extension://abc', 'https://test.example.com/user/invoice/{invoice}/view'],
    ]);

    it('reads what gateways answer the pages of the panel', function (Response $answer, array $read) {
        expect(PaymentMethod::read($answer))->toBe($read);
    })->with([
        [new Response(200, ['HX-Redirect' => 'https://pay.example.com']), [1, 'https://pay.example.com']],
        [new Response(200, [], '{"ret":1,"qrcode":"https://qr.alipay.com/a"}'), [0, 'https://qr.alipay.com/a']],
        [new Response(200, [], '{"ret":1,"type":"qrcode","qrcode":"https://qr.alipay.com/a"}'), [0, 'https://qr.alipay.com/a']],
        [new Response(200, [], '{"ret":1,"type":"url","qrcode":"https://qr.alipay.com/a"}'), [1, 'https://qr.alipay.com/a']],
    ]);

    it('passes on why a gateway refused', function (string $body, string $message) {
        expect(fn () => PaymentMethod::read(new Response(200, [], $body)))->toThrow(RequestRefused::class, $message);
    })->with([['{"ret":0,"msg":"非法的金额"}', '非法的金额'], ['<html>', '请求支付失败，网关错误']]);
});

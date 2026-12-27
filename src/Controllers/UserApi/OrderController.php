<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Quote;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_map;
use function array_unique;
use function array_values;
use function bccomp;
use function bcsub;
use function is_numeric;
use function json_decode;
use function max;
use function preg_match;
use function round;
use function sprintf;
use function time;

final class OrderController extends Base
{
    private const TOPUP = 'deposit';
    private const LARGEST_TOPUP = 999999999;

    public function plans(ServerRequest $request, Response $response): ResponseInterface
    {
        $id = self::input($request, 'id');

        if ($id !== '') {
            return self::answer($response, self::plan(self::product($id)));
        }

        $products = Product::query()->where('type', 'tabp')->where('status', 1);
        $products->orderBy('display_order')->orderBy('id');

        return self::answer(
            $response,
            array_values($products->get()->filter(Plan::forSale(...))->map(self::plan(...))->all())
        );
    }

    /**
     * The coupon is checked once more, for the period chosen, when the order is placed.
     */
    public function checkCoupon(ServerRequest $request, Response $response): ResponseInterface
    {
        $code = UserCoupon::canonical(self::input($request, 'code'));
        $coupon = $code === '' ? null : UserCoupon::query()->where('code', $code)->first();

        if ($coupon === null ||
            ($coupon->expire_time !== 0 && $coupon->expire_time < time()) ||
            (json_decode($coupon->limit)->disabled ?? false)
        ) {
            throw new RequestRefused('优惠码不存在或已过期');
        }

        if ($coupon->startsAt() > time()) {
            throw new RequestRefused('优惠码还没到开始时间');
        }

        $plan_id = self::input($request, 'plan_id');
        $name = self::input($request, 'period');

        if ($plan_id !== '') {
            $product = self::product($plan_id);
            $period = $name === '' ? null : Periods::find($product, $name) ?? throw new RequestRefused('优惠码不适用于这个周期');
            Quote::checkCoupon(self::user($request), $product, $period, $coupon);
        }

        $content = json_decode($coupon->content);
        $percentage = $content->type === 'percentage';

        return self::answer($response, [
            'id' => (int) $coupon->id,
            'code' => $coupon->code,
            'name' => $coupon->code,
            'type' => $percentage ? 2 : 1,
            'value' => $percentage ? $content->value + 0 : self::cents($content->value),
            'show' => 1,
            'limit_use' => null,
            'limit_use_with_user' => null,
            'limit_plan_ids' => null,
            'limit_period' => array_values(array_unique(array_map(
                static fn (int $days): string => Periods::name($days) ?? 'onetime_price',
                $coupon->periods()
            ))) ?: null,
            'started_at' => $coupon->startsAt() ?: (int) $coupon->create_time,
            'ended_at' => $coupon->expire_time ?: null,
        ]);
    }

    public function save(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        $name = self::input($request, 'period');

        if ($name === self::TOPUP) {
            $invoice = Purchase::createTopup($user->id, self::topupAmount($request));
        } elseif ($name === Periods::RESET) {
            if (PlanValue::resettable($user)?->id !== (int) self::input($request, 'plan_id')) {
                throw new RequestRefused('只能重置正在用的套餐，而且它要有重置的价格');
            }

            $invoice = Purchase::createReset($user->id);
        } else {
            $product = self::product(self::input($request, 'plan_id'));
            $period = Periods::find($product, $name) ?? throw new RequestRefused('这个周期不能购买，请换一个');
            $invoice = Purchase::create(
                $user->id,
                $product->id,
                UserCoupon::canonical(self::input($request, 'coupon_code')),
                false,
                $period->days
            );
        }

        return self::answer($response, (string) $invoice->order_id);
    }

    public function fetch(ServerRequest $request, Response $response): ResponseInterface
    {
        $status = self::input($request, 'status');
        $query = Order::query()->where('user_id', self::user($request)->id);
        $query->orderBy('id', 'desc');
        $orders = $query->get();
        $ofOrders = Invoice::query();
        $ofOrders->whereIn('order_id', $orders->pluck('id')->all());
        $invoices = $ofOrders->get()->keyBy('order_id');
        $list = [];

        foreach ($orders as $order) {
            if ($status === '' || (int) $status === self::status($order)) {
                $list[] = self::order($order, $invoices->get($order->id), self::user($request));
            }
        }

        return self::answer($response, $list);
    }

    public function detail(ServerRequest $request, Response $response): ResponseInterface
    {
        $order = self::ownOrder($request);

        return self::answer($response, self::order($order, self::invoiceOf($order), self::user($request)));
    }

    public function check(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::answer($response, self::status(self::ownOrder($request)));
    }

    public function cancel(ServerRequest $request, Response $response): ResponseInterface
    {
        $order = self::ownOrder($request);

        if ($order->status !== 'pending_payment') {
            throw new RequestRefused('只能取消还没付款的订单');
        }

        Purchase::cancel($order->id);

        return self::answer($response);
    }

    public function paymentMethods(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::answer($response, array_values(array_map(
            static fn (PaymentMethod $method): array => $method->toArray(),
            PaymentMethod::enabled()
        )));
    }

    public function checkout(ServerRequest $request, Response $response): ResponseInterface
    {
        $order = self::ownOrder($request);
        $invoice = self::invoiceOf($order) ?? throw new RequestRefused('账单不存在');
        $method = PaymentMethod::enabled()[(int) self::input($request, 'method')] ?? null;

        if ($invoice->acceptsPayment()) {
            $left = self::leftToPay(self::user($request), $order, $invoice);

            if ($method === null && bccomp($left, '0', 2) > 0) {
                throw new RequestRefused($invoice->type === 'topup' ? '请选择支付方式' : '余额不足，请选择支付方式');
            }

            if (bccomp($left, $invoice->price, 2) < 0) {
                $invoice = Purchase::payWithBalance($invoice, $method !== null);
            }
        }

        // Clients ask for the payment of a free order too, which was settled when it was placed.
        if ($invoice->isPaid()) {
            return self::answer($response, true, ['type' => PaymentMethod::PAID]);
        }

        $origin = $request->getHeaderLine('Origin');

        if (preg_match('#^https?://[\w.:\[\]-]+$#Di', $origin) === 1) {
            $request = $request->withAttribute('return_url', $origin . '/#/order/' . $order->id);
        }

        [$type, $data] = $method?->pay($request, $response, $invoice) ?? throw new RequestRefused('请选择支付方式');

        return self::answer($response, $data, ['type' => $type]);
    }

    private static function product(string $id): Product
    {
        $product = Product::query()->find((int) $id);

        return $product !== null && Plan::forSale($product) ? $product : throw new RequestRefused('套餐不存在或已下架');
    }

    /**
     * @return array<string, mixed>
     */
    private static function plan(Product $product): array
    {
        return [
            'capacity_limit' => $product->stock < 0 ? null : (int) $product->stock,
            'created_at' => (int) $product->create_time,
            'updated_at' => (int) $product->update_time,
        ] + Plan::describe($product->id, $product->name, $product->content(), Periods::prices($product));
    }

    private static function topupAmount(ServerRequest $request): string
    {
        $amount = self::input($request, 'deposit_amount');
        $cents = is_numeric($amount) ? round((float) $amount) : 0;

        if ($cents <= 0 || $cents > self::LARGEST_TOPUP) {
            throw new RequestRefused('充值金额无效');
        }

        return sprintf('%.2F', $cents / 100);
    }

    private static function ownOrder(ServerRequest $request): Order
    {
        return Order::query()->where('user_id', self::user($request)->id)
            ->find((int) self::input($request, 'trade_no')) ?? throw new RequestRefused('订单不存在');
    }

    private static function invoiceOf(Order $order): ?Invoice
    {
        return Invoice::query()->where('order_id', $order->id)->first();
    }

    /**
     * What the balance does not cover. It is taken when the user pays, not when he orders. What is left of a plan that
     * ends comes to the balance too late to be taken off what a gateway has to collect.
     *
     * @return numeric-string
     */
    private static function leftToPay(User $user, Order $order, Invoice $invoice): string
    {
        if ($invoice->type === 'topup') {
            return $invoice->price;
        }

        return PlanValue::lacking($user, $invoice->price, PlanValue::returnedFor($user, $order)) === null
            ? '0.00'
            : bcsub($invoice->price, sprintf('%.2F', max($user->money, 0)), 2);
    }

    private static function status(Order $order): int
    {
        return match ($order->status) {
            'pending_payment' => 0,
            'pending_activation' => 1,
            'cancelled', 'refunded' => 2,
            default => 3,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function order(Order $order, ?Invoice $invoice, User $user): array
    {
        $content = $order->content();
        $price = self::cents($order->price);
        $left = match (true) {
            $invoice === null => $price,
            $invoice->acceptsPayment() => self::cents(self::leftToPay($user, $order, $invoice)),
            $invoice->status === 'paid_balance' => 0,
            default => self::cents($invoice->price),
        };
        $listed = isset($content->periods[0]) ? self::cents($content->periods[0]->price) : $price;
        [$period, $type] = match ($order->product_type) {
            'topup' => [self::TOPUP, 9],
            'reset' => [Periods::RESET, 4],
            default => [Periods::name($content->time) ?? 'onetime_price', 1],
        };
        $returned = $order->status === 'pending_payment' ? PlanValue::returnedFor($user, $order) : $order->plan_credit;

        return [
            'trade_no' => (string) $order->id,
            'plan_id' => (int) $order->product_id,
            'period' => $period,
            'type' => $type,
            'status' => self::status($order),
            'total_amount' => $left,
            'balance_amount' => $price - $left ?: null,
            'discount_amount' => $listed - $price ?: null,
            'handling_amount' => null,
            'surplus_amount' => null,
            'refund_amount' => self::cents($returned) ?: null,
            'payment_id' => null,
            'created_at' => (int) $order->create_time,
            'updated_at' => (int) $order->update_time,
            'plan' => Plan::describe(
                (int) $order->product_id,
                $order->product_name,
                $content,
                ($type === 9 ? [] : [$period => $listed]) + Periods::prices(null)
            ),
        ];
    }
}

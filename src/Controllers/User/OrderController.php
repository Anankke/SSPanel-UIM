<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\UserCoupon;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\PlanValue;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Quote;
use App\Services\Purchase\Refused;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function bcsub;
use function in_array;
use function is_numeric;
use function json_decode;
use function round;
use function sprintf;

final class OrderController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '订单ID',
            'product_id' => '商品ID',
            'product_type' => '商品类型',
            'product_name' => '商品名称',
            'coupon' => '优惠码',
            'price' => '金额',
            'status' => '状态',
            'create_time' => '创建时间',
            'update_time' => '更新时间',
        ],
    ];

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('user/order/index.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function create(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $product_id = $this->antiXss->xss_clean($request->getQueryParams()['product_id'] ?? null);

        if ($product_id === null || $product_id === '') {
            return $response->withRedirect('/user/product');
        }

        $product = (new Product())->where('id', $product_id)->first();

        if ($product === null) {
            return $response->withRedirect('/user/product');
        }

        $product->type_text = $product->type();
        $periods = $product->periods();
        $period = $product->period((int) ($request->getQueryParams()['days'] ?? 0)) ?? $periods[0];
        $draft = Purchase::draft($this->user, $product, $period);
        $can_renew = $product->canAutoRenew();
        $product->content = $draft->content();

        return $response->write(
            $this->view()
                ->assign('product', $product)
                ->assign('periods', $periods)
                ->assign('period', $period)
                ->assign('quote', Quote::withoutCoupon($this->user->discount, $period->price))
                ->assign('can_renew', $can_renew)
                ->assign('days_lost', PlanValue::isEndedBy($this->user, $draft) ? PlanValue::daysLeft($this->user) : 0)
                ->assign('returned', PlanValue::returnedFor($this->user, $draft))
                ->assign('only_extends', PlanValue::onlyExtends($this->user, $draft))
                ->assign('stops_renewal', $product->type === 'tabp' && (new Order())->where('user_id', $this->user->id)
                    ->where('auto_renew', 1)
                    ->exists())
                ->fetch('user/order/create.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function detail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $this->antiXss->xss_clean($args['id']);

        $order = (new Order())->where('user_id', $this->user->id)->where('id', $id)->first();

        if ($order === null) {
            return $response->withRedirect('/user/order');
        }

        $running = $order->status === 'activated' && $order->product_type === 'tabp';
        $ends_at = $running ? Tools::toDateTime(PlanTime::endOf($order)) : '';
        $next_reset = $running && PlanTime::periodOf($this->user)?->id === $order->id ? PlanTime::nextReset($this->user) : null;
        $resets_at = $next_reset === null ? '' : Tools::toDateTime($next_reset);
        $can_renew = ! in_array($order->status, ['expired', 'cancelled', 'refunded'], true)
            && (new Product())->find($order->product_id)?->canAutoRenew() === true;
        $shows_renewal = $order->product_type === 'tabp' && ! in_array($order->status, ['cancelled', 'refunded'], true);
        $waits_for_payment = $order->status === 'pending_payment';

        $order->product_type_text = $order->productType();
        $order->status = $order->status();
        $order->create_time = Tools::toDateTime($order->create_time);
        $order->update_time = Tools::toDateTime($order->update_time);
        $order->content = $order->content();

        $invoice = (new Invoice())->where('order_id', $id)->first();
        $paid_part = $invoice->status === 'partially_paid' ? bcsub($order->price, $invoice->price, 2) : null;
        $invoice->status = $invoice->status();
        $invoice->create_time = Tools::toDateTime($invoice->create_time);
        $invoice->update_time = Tools::toDateTime($invoice->update_time);
        $invoice->pay_time = Tools::toDateTime($invoice->pay_time);
        $invoice->content = json_decode($invoice->content);

        return $response->write(
            $this->view()
                ->assign('order', $order)
                ->assign('invoice', $invoice)
                ->assign('ends_at', $ends_at)
                ->assign('resets_at', $resets_at)
                ->assign('can_renew', $can_renew)
                ->assign('shows_renewal', $shows_renewal)
                ->assign('waits_for_payment', $waits_for_payment)
                ->assign('paid_part', $paid_part)
                ->fetch('user/order/view.tpl')
        );
    }

    public function autoRenew(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Purchase::setAutoRenew((int) $args['id'], $this->user->id, (bool) $request->getParam('on'));
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function cancel(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Purchase::cancel((int) $args['id'], $this->user->id);
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function process(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return match ($request->getParam('type')) {
            'product' => $this->product($request, $response, $args),
            'reset' => $this->reset($response),
            'topup' => $this->topup($request, $response, $args),
            default => $response->withJson([
                'ret' => 0,
                'msg' => '未知订单类型',
            ]),
        };
    }

    public function product(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $days = $request->getParam('days');

        try {
            $invoice = Purchase::create(
                $this->user->id,
                (int) $this->antiXss->xss_clean($request->getParam('product_id')),
                UserCoupon::canonical($this->antiXss->xss_clean($request->getParam('coupon'))),
                (bool) $request->getParam('auto_renew'),
                $days === null ? null : (int) $days
            );
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withHeader('HX-Redirect', '/user/invoice/' . $invoice->id . '/view');
    }

    public function topup(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $amount = $this->antiXss->xss_clean($request->getParam('amount'));
        $amount = is_numeric($amount) ? round((float) $amount, 2) : null;

        if ($amount === null || $amount <= 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '充值金额无效',
            ]);
        }

        $invoice = Purchase::createTopup($this->user->id, sprintf('%.2F', $amount));

        return $response->withHeader('HX-Redirect', '/user/invoice/' . $invoice->id . '/view');
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $orders = (new Order())->orderBy('id', 'desc')->where('user_id', $this->user->id)->get();

        foreach ($orders as $order) {
            $order->op = '<a class="btn btn-primary" href="/user/order/' . $order->id . '/view">查看</a>';

            if ($order->status === 'pending_payment') {
                $invoice_id = (new Invoice())->where('order_id', $order->id)->first()->id;
                $order->op .= '
                <a class="btn btn-red" href="/user/invoice/' . $invoice_id . '/view">支付</a>';
            }

            $order->product_type = $order->productType();
            $order->status = $order->status();
            $order->create_time = Tools::toDateTime($order->create_time);
            $order->update_time = Tools::toDateTime($order->update_time);
        }

        return $response->withJson([
            'orders' => $orders,
        ]);
    }

    private function reset(Response $response): ResponseInterface
    {
        try {
            $invoice = Purchase::createReset($this->user->id);
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withHeader('HX-Redirect', '/user/invoice/' . $invoice->id . '/view');
    }
}

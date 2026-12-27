<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payback;
use App\Models\Paylist;
use App\Models\User;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refund;
use App\Services\Purchase\Refused;
use App\Utils\DataTable;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;
use function in_array;
use function json_decode;

final class OrderController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '订单ID',
            'user_id' => '提交用户',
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
                ->fetch('admin/order/index.tpl')
        );
    }

    public function search(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $out_order_id = $request->getParam('gateway_order_id');
        $paylist = (new Paylist())->where('tradeno', $out_order_id)->first();
        $invoice = (new Invoice())->where('id', $paylist?->invoice_id)->first();
        $order = (new Order())->where('id', $invoice?->order_id)->first();

        if ($order === null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '未找到订单',
            ]);
        }

        return $response->withHeader('HX-Redirect', '/admin/order/' . $order->id . '/view')->withJson([
            'ret' => 1,
            'msg' => '找到了订单',
        ]);
    }

    /**
     * @throws Exception
     */
    public function detail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $args['id'];
        $order = (new Order())->find($id);

        if ($order === null) {
            return $response->withStatus(301)->withHeader('Location', '/admin/order');
        }

        $refund = $after = null;
        $starts = [];
        $no_refund = '';

        if ($order->status === 'activated' || $order->status === 'expired') {
            try {
                [$refund, $after, $starts] = Refund::preview($order);
            } catch (Refused $e) {
                $no_refund = $e->getMessage();
            }
        }

        $order->product_type_text = $order->productType();
        $order->status_text = $order->status();
        $order->create_time = Tools::toDateTime($order->create_time);
        $order->update_time = Tools::toDateTime($order->update_time);
        $order->content = $order->content();

        $invoice = (new Invoice())->where('order_id', $id)->first();
        $invoice->status = $invoice->status();
        $invoice->create_time = Tools::toDateTime($invoice->create_time);
        $invoice->update_time = Tools::toDateTime($invoice->update_time);
        $invoice->pay_time = Tools::toDateTime($invoice->pay_time);
        $invoice->content = json_decode($invoice->content);

        return $response->write(
            $this->view()
                ->assign('order', $order)
                ->assign('invoice', $invoice)
                ->assign('refund', $refund)
                ->assign('after', $after)
                ->assign('starts', $starts)
                ->assign('no_refund', $no_refund)
                ->assign('buyer', $refund === null ? null : (new User())->find($order->user_id))
                ->assign('rewards', $refund !== null || $order->status === 'refunded'
                    ? (new Payback())->where('invoice_id', $invoice->id)->get()
                    : [])
                ->fetch('admin/order/view.tpl')
        );
    }

    public function cancel(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $invoice = Purchase::cancel((int) $args['id']);
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $invoice->status === 'refunded_balance' ? '订单取消成功，关联账单已退款至余额' : '订单取消成功',
        ]);
    }

    public function refund(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $part = $request->getParam('part');

        if ($part !== 'full' && $part !== 'unused') {
            return $response->withJson([
                'ret' => 0,
                'msg' => '请选择全退，还是只退没用完的',
            ]);
        }

        try {
            $amount = Refund::give((int) $args['id'], $part === 'unused');
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        $topup = (new Order())->where('id', $args['id'])->value('product_type') === 'topup';

        return $response->withHeader('HX-Refresh', 'true')->withJson([
            'ret' => 1,
            'msg' => $topup ? "已从余额扣回 {$amount} 元，请在支付渠道把钱退给用户" : "已退 {$amount} 元到用户余额",
        ]);
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Purchase::delete((int) $args['id']);
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '删除成功',
        ]);
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = Order::query();

        DataTable::applySearch($query, $request, ['id', 'user_id', 'product_id'], ['product_name', 'coupon'], [
            'product_type' => Order::PRODUCT_TYPES,
            'status' => Order::STATUSES,
        ]);

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            [
                'id',
                'user_id',
                'product_id',
                'product_type',
                'product_name',
                'coupon',
                'price',
                'status',
                'create_time',
                'update_time',
            ],
            'id'
        );

        $total = (new Order())->count();
        $orders = $query->paginate($length, '*', '', $page);

        foreach ($orders as $order) {
            $order->op = '<button class="btn btn-red" id="delete-order-' . $order->id . '"
             onclick="deleteOrder(' . $order->id . ')">删除</button>';

            if (in_array($order->status, ['pending_payment', 'pending_activation'])) {
                $order->op .= '
                <button class="btn btn-orange" id="cancel-order-' . $order->id . '"
                 onclick="cancelOrder(' . $order->id . ')">取消</button>';
            }

            $order->op .= '
            <a class="btn btn-primary" href="/admin/order/' . $order->id . '/view">查看</a>';
            $order->product_type = $order->productType();
            $order->status = $order->status();
            $order->create_time = Tools::toDateTime($order->create_time);
            $order->update_time = Tools::toDateTime($order->update_time);
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $orders->total(),
            'orders' => $orders,
        ]);
    }
}

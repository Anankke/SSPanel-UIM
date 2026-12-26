<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Product;
use App\Services\Purchase\Content;
use App\Services\Purchase\Refused;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function is_numeric;
use function json_decode;
use function json_encode;
use function time;

final class ProductController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '商品ID',
            'type' => '类型',
            'name' => '名称',
            'price' => '售价',
            'status' => '销售状态',
            'create_time' => '创建时间',
            'update_time' => '更新时间',
            'sale_count' => '累计销售',
            'stock' => '库存',
        ],
    ];

    private static array $update_field = [
        'type',
        'name',
        'price',
        'status',
        'stock',
        'display_order',
        'description',
        'time',
        'bandwidth',
        'reset_days',
        'reset_price',
        'periods',
        'auto_renew',
        'class',
        'class_time',
        'node_group',
        'speed_limit',
        'ip_limit',
        'class_required',
        'node_group_required',
    ];

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/product/index.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function create(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('update_field', self::$update_field)
                ->fetch('admin/product/create.tpl')
        );
    }

    /**
     * @throws Exception
     */
    public function edit(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $args['id'];
        $product = (new Product())->find($id);

        if ($product === null) {
            return $response->withRedirect('/admin/product');
        }

        return $response->write(
            $this->view()
                ->assign('product', $product)
                ->assign('content', $product->content())
                ->assign('limit', json_decode($product->limit))
                ->assign('update_field', self::$update_field)
                ->fetch('admin/product/edit.tpl')
        );
    }

    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $product = new Product();
        $product->create_time = time();
        $product->sale_count = 0;
        $product->stock = -1;

        return $this->save($product, $request, $response, '添加成功');
    }

    public function update(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $this->save((new Product())->findOrFail($args['id']), $request, $response, '更新成功');
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $product_id = $args['id'];
        (new Product())->findOrFail($product_id)->delete();

        return $response->withJson([
            'ret' => 1,
            'msg' => '删除成功',
        ]);
    }

    public function copy(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $old_product_id = $args['id'];
        $old_product = (new Product())->findOrFail($old_product_id);

        $new_product = $old_product->replicate([
            'create_time',
            'update_time',
        ]);
        $new_product->name .= ' (副本)';
        $new_product->create_time = time();
        $new_product->update_time = time();
        $new_product->sale_count = 0;
        $new_product->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => '复制成功',
        ]);
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $products = (new Product())->orderBy('id', 'desc')->get();

        foreach ($products as $product) {
            $product->op = '<button class="btn btn-red" id="delete-product-' . $product->id . '"
             onclick="deleteProduct(' . $product->id . ')">删除</button>
            <button class="btn btn-orange" id="copy-product-' . $product->id . '"
             onclick="copyProduct(' . $product->id . ')">复制</button>
            <a class="btn btn-primary" href="/admin/product/' . $product->id . '/edit">编辑</a>';
            $product->type = $product->type();
            $product->status = $product->status();
            $product->create_time = Tools::toDateTime($product->create_time);
            $product->update_time = Tools::toDateTime($product->update_time);
            $product->stock = $product->stock();
        }

        return $response->withJson([
            'products' => $products,
        ]);
    }

    private function save(
        Product $product,
        ServerRequest $request,
        Response $response,
        string $message
    ): ResponseInterface {
        $type = (string) $request->getParam('type');
        $price = $request->getParam('price') ?? 0;
        // 库存没改时页面不提交它，页面打开以后卖掉的才不会被写回去
        $stock = $request->getParam('stock') ?? '';
        $display_order = $request->getParam('display_order') ?: 0;

        try {
            $content = Content::of($type, (array) $request->getParams());

            if (! is_numeric($price) || $price < 0 || ($stock !== '' && ! is_numeric($stock)) || ! is_numeric($display_order)) {
                throw new Refused('无效商品数据');
            }
        } catch (Refused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        $product->type = $type;
        $product->name = $request->getParam('name') ?? '';
        $product->price = $price;
        $product->content = $content->toJson($type);
        $product->limit = json_encode([
            'class_required' => $request->getParam('class_required') ?? '',
            'node_group_required' => $request->getParam('node_group_required') ?? '',
            'new_user_required' => $request->getParam('new_user_required') === 'true' ? 1 : 0,
        ]);
        $product->status = $request->getParam('status') ?? 1;
        $product->display_order = (int) $display_order;
        $product->update_time = time();

        if ($stock !== '') {
            $product->stock = $stock;
        }

        $product->save();

        return $response->withJson([
            'ret' => 1,
            'msg' => $message,
        ]);
    }
}

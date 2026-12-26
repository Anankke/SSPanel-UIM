<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Paylist;
use App\Utils\DataTable;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;

final class PaylistController extends BaseController
{
    private static array $details =
        [
            'field' => [
                'id' => '事件ID',
                'userid' => '用户ID',
                'total' => '金额',
                'status' => '状态',
                'gateway' => '支付网关',
                'tradeno' => '网关单号',
                'datetime' => '支付时间',
                'invoice_id' => '关联账单ID',
            ],
        ];

    /**
     * 后台网关记录页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/log/gateway.tpl')
        );
    }

    /**
     * 后台网关记录页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = Paylist::query();

        DataTable::applySearch($query, $request, ['id', 'userid', 'invoice_id'], ['gateway', 'tradeno'], [
            'status' => Paylist::STATUSES,
        ]);

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'userid', 'total', 'status', 'gateway', 'tradeno', 'datetime', 'invoice_id'],
            'id'
        );

        $total = (new Paylist())->count();
        $paylists = $query->paginate($length, '*', '', $page);

        foreach ($paylists as $paylist) {
            $paylist->status = $paylist->status();
            $paylist->datetime = (int) $paylist->datetime === 0 ? '' : Tools::toDateTime((int) $paylist->datetime);
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $paylists->total(),
            'paylists' => $paylists,
        ]);
    }
}

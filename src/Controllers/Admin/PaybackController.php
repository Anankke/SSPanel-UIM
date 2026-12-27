<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Payback;
use App\Utils\DataTable;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;

final class PaybackController extends BaseController
{
    private static array $details =
        [
            'field' => [
                'id' => '事件ID',
                'total' => '原始金额',
                'userid' => '发起用户ID',
                'user_name' => '发起用户名',
                'ref_by' => '获利用户ID',
                'ref_user_name' => '获利用户名',
                'ref_get' => '获利金额',
                'invoice_id' => '账单ID',
                'datetime' => '时间',
            ],
        ];

    /**
     * 后台邀请记录页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->assign('ref_by', (int) $request->getParam('ref_by'))
                ->fetch('admin/log/payback.tpl')
        );
    }

    /**
     * 后台登录记录页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = Payback::query()->fromSub(
            Payback::query()
                ->leftJoin('user as payer', 'payer.id', '=', 'payback.userid')
                ->leftJoin('user as referrer', 'referrer.id', '=', 'payback.ref_by')
                ->select(['payback.*', 'payer.user_name', 'referrer.user_name as ref_user_name']),
            'payback'
        );
        $ref_by = (int) $request->getParam('ref_by');

        if ($ref_by > 0) {
            $query->where('ref_by', $ref_by);
        }

        DataTable::applySearch(
            $query,
            $request,
            ['id', 'userid', 'ref_by', 'invoice_id'],
            ['user_name', 'ref_user_name']
        );

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'total', 'userid', 'user_name', 'ref_by', 'ref_user_name', 'ref_get', 'invoice_id', 'datetime'],
            'id'
        );

        $total = (new Payback())->count();
        $paybacks = $query->paginate($length, '*', '', $page);

        foreach ($paybacks as $payback) {
            $payback->datetime = Tools::toDateTime((int) $payback->datetime);
            $payback->user_name = $payback->getRawOriginal('user_name') ?? '已注销';
            $payback->ref_user_name = $payback->getRawOriginal('ref_user_name') ?? '已注销';
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $paybacks->total(),
            'paybacks' => $paybacks,
        ]);
    }
}

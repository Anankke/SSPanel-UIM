<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\UserMoneyLog;
use App\Services\Purse;
use App\Utils\DataTable;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;

final class MoneyLogController extends BaseController
{
    private static array $details =
        [
            'field' => [
                'id' => '事件ID',
                'user_id' => '用户ID',
                'purse' => '余额或佣金',
                'before' => '变动前',
                'after' => '变动后',
                'amount' => '变动金额',
                'remark' => '备注',
                'create_time' => '变动时间',
            ],
        ];

    /**
     * 后台用户余额记录页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/log/money.tpl')
        );
    }

    /**
     * 后台用户余额记录页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = UserMoneyLog::query();

        DataTable::applySearch($query, $request, ['id', 'user_id'], ['remark'], ['purse' => Purse::LABELS]);

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'user_id', 'purse', 'before', 'after', 'amount', 'remark', 'create_time'],
            'id'
        );

        $total = (new UserMoneyLog())->count();
        $money_logs = $query->paginate($length, '*', '', $page);

        foreach ($money_logs as $money_log) {
            $money_log->purse = Purse::LABELS[$money_log->purse];
            $money_log->create_time = Tools::toDateTime((int) $money_log->create_time);
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $money_logs->total(),
            'money_logs' => $money_logs,
        ]);
    }
}

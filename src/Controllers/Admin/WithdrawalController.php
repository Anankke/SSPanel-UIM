<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Withdrawal;
use App\Services\CommissionRefused;
use App\Services\Withdrawals;
use App\Utils\DataTable;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;

final class WithdrawalController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '申请ID',
            'user_id' => '用户ID',
            'amount' => '金额',
            'method' => '提现方式',
            'account' => '收款账号',
            'status' => '状态',
            'note' => '退回的原因',
            'create_time' => '申请时间',
            'update_time' => '处理时间',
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
                ->fetch('admin/withdrawal.tpl')
        );
    }

    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $query = Withdrawal::query();

        DataTable::applySearch(
            $query,
            $request,
            ['id', 'user_id'],
            ['method', 'account', 'note'],
            ['status' => Withdrawal::STATUSES]
        );

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'user_id', 'amount', 'method', 'account', 'status', 'create_time', 'update_time'],
            'id'
        );

        $withdrawals = $query->paginate($length, '*', '', $page);

        foreach ($withdrawals as $withdrawal) {
            $withdrawal->op = ($withdrawal->status === 'pending'
                ? '<button class="btn btn-primary" onclick="payWithdrawal(' . $withdrawal->id . ')">已打款</button>
                <button class="btn btn-red" onclick="rejectWithdrawal(' . $withdrawal->id . ')">退回</button> '
                : '') . '<a class="btn" href="/admin/payback?ref_by=' . $withdrawal->user_id . '">返利来源</a>';
            $withdrawal->status = $withdrawal->status();
            $withdrawal->create_time = Tools::toDateTime($withdrawal->create_time);
            $withdrawal->update_time = $withdrawal->update_time > 0 ? Tools::toDateTime($withdrawal->update_time) : '';
        }

        return $response->withJson([
            'draw' => $request->getParam('draw'),
            'recordsTotal' => Withdrawal::query()->count(),
            'recordsFiltered' => $withdrawals->total(),
            'withdrawals' => $withdrawals,
        ]);
    }

    public function pay(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Withdrawals::markPaid((int) $args['id']);
        } catch (CommissionRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withJson(['ret' => 1, 'msg' => '已记为打款']);
    }

    public function reject(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Withdrawals::reject((int) $args['id'], (string) $request->getParam('reason'));
        } catch (CommissionRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withJson(['ret' => 1, 'msg' => '已退回']);
    }
}

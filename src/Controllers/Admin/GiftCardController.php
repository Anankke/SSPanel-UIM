<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\GiftCard;
use App\Services\GiftCards;
use App\Utils\DataTable;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_keys;
use function implode;
use function round;
use const PHP_EOL;

final class GiftCardController extends BaseController
{
    private static array $details = [
        'field' => [
            'op' => '操作',
            'id' => '礼品卡ID',
            'card' => '卡号',
            'balance' => '面值',
            'create_time' => '创建时间',
            'status' => '使用状态',
            'use_time' => '使用时间',
            'use_user' => '使用用户',
        ],
        'create_dialog' => [
            [
                'id' => 'card_number',
                'info' => '创建数量',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'card_value',
                'info' => '礼品卡面值',
                'type' => 'input',
                'placeholder' => '',
            ],
            [
                'id' => 'card_length',
                'info' => '礼品卡长度',
                'type' => 'select',
                'select' => [
                    '12' => '12位',
                    '18' => '18位',
                    '24' => '24位',
                    '30' => '30位',
                    '36' => '36位',
                ],
            ],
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
                ->fetch('admin/giftcard.tpl')
        );
    }

    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $count = (int) $request->getParam('card_number');
        $balance = (int) round((float) $request->getParam('card_value'));
        $length = (int) $request->getParam('card_length');

        if ($count <= 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '生成数量不能为空或小于0',
            ]);
        }

        if ($balance <= 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '礼品卡面值不能为空或小于0',
            ]);
        }

        if ($length <= 0) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '礼品卡长度不能为空或小于0',
            ]);
        }

        $codes = GiftCards::issue($count, $balance, $length);

        return $response->withJson([
            'ret' => 1,
            'msg' => '添加成功' . PHP_EOL . implode(PHP_EOL, $codes) . PHP_EOL,
        ]);
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        GiftCards::delete((int) $args['id']);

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

        $query = GiftCard::query();

        DataTable::applySearch($query, $request, ['id', 'use_user'], ['card'], ['status' => GiftCard::STATUSES]);

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'card', 'balance', 'create_time', 'status', 'use_time', 'use_user'],
            'id'
        );

        $total = (new GiftCard())->count();
        $giftcards = $query->paginate($length, '*', '', $page);

        foreach ($giftcards as $giftcard) {
            $giftcard->op = '<button class="btn btn-red" id="delete-gift-card-' . $giftcard->id . '" 
        onclick="deleteGiftCard(' . $giftcard->id . ')">删除</button>';
            $giftcard->status = $giftcard->status();
            $giftcard->create_time = Tools::toDateTime((int) $giftcard->create_time);
            $giftcard->use_time = Tools::toDateTime((int) $giftcard->use_time);
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $giftcards->total(),
            'giftcards' => $giftcards,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\Invoice;
use App\Models\UserMoneyLog;
use App\Services\GiftCardRefused;
use App\Services\GiftCards;
use App\Services\Purse;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;

final class MoneyController extends BaseController
{
    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $user = $this->user;
        $moneylogs = (new UserMoneyLog())->where('user_id', $user->id)
            ->where('purse', Purse::Money->value)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($moneylogs as $moneylog) {
            $moneylog->create_time = Tools::toDateTime($moneylog->create_time);
        }

        $moneylog_count = $moneylogs->count();
        $topup = (new Invoice())->where('user_id', $user->id)->where('type', 'topup')->orderBy('id', 'desc')->first();

        return $response->write(
            $this->view()
                ->assign('moneylogs', $moneylogs)
                ->assign('moneylog_count', $moneylog_count)
                ->assign('awaited_topup', $topup?->isSettled() === false ? $topup->id : null)
                ->fetch('user/money.tpl')
        );
    }

    public function applyGiftCard(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            GiftCards::redeem((string) $this->antiXss->xss_clean($request->getParam('giftcard')), $this->user->id);
        } catch (GiftCardRefused $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '充值成功',
            'data' => [
                'user-balance' => $this->user->refresh()->money,
            ],
        ]);
    }
}

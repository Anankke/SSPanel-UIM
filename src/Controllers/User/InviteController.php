<?php

declare(strict_types=1);

namespace App\Controllers\User;

use App\Controllers\BaseController;
use App\Models\InviteCode;
use App\Models\Payback;
use App\Models\Withdrawal;
use App\Services\CommissionRefused;
use App\Services\InviteRefused;
use App\Services\Reward;
use App\Services\Wallet;
use App\Services\Withdrawals;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use Exception;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function preg_match;
use function round;
use function trim;

final class InviteController extends BaseController
{
    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $refusal = InviteCode::refusal($this->user);
        $codes = $refusal === '' ? InviteCode::allOf($this->user->id) : [];
        $link_start = InviteCode::linkPrefix();

        $paybacks = (new Payback())->where('ref_by', $this->user->id)
            ->orderBy('id', 'desc')
            ->get();

        foreach ($paybacks as $payback) {
            $payback->datetime = Tools::toDateTime($payback->datetime);
        }

        $paybacks_sum = (new Payback())->where('ref_by', $this->user->id)->sum('ref_get');

        if (! $paybacks_sum) {
            $paybacks_sum = 0;
        }

        $withdrawals = Withdrawal::query()->where('user_id', $this->user->id)->orderBy('id', 'desc')->get();

        foreach ($withdrawals as $withdrawal) {
            $withdrawal->create_time = Tools::toDateTime($withdrawal->create_time);
        }

        $invite_reward_rate = round(Reward::rateOf($this->user) * 100, 2);

        return $response->write(
            $this->view()
                ->assign('paybacks', $paybacks)
                ->assign('invite_refusal', $refusal)
                ->assign('invite_codes', $codes)
                ->assign('invite_link_start', $link_start)
                ->assign('invite_url', isset($codes[0]) ? $link_start . $codes[0]->code : '')
                ->assign('invite_limit', InviteCode::limit())
                ->assign('longest_note', InviteCode::LONGEST_NOTE)
                ->assign('paybacks_sum', $paybacks_sum)
                ->assign('invite_reward_rate', $invite_reward_rate)
                ->assign('withdrawals', $withdrawals)
                ->assign('withdraw_min', Withdrawals::minimum())
                ->assign('withdraw_methods', Withdrawals::methods())
                ->fetch('user/invite.tpl')
        );
    }

    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            InviteCode::make($this->user, (string) $request->getParam('note'));
        } catch (InviteRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function rename(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $this->own($args['id'])->rename((string) $request->getParam('note'));
        } catch (InviteRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $this->own($args['id'])->delete();
        } catch (InviteRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function transfer(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Wallet::toBalance($this->user->id, self::amount($request));
        } catch (CommissionRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    public function withdraw(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Withdrawals::apply(
                $this->user->id,
                self::amount($request),
                (string) $request->getParam('method'),
                (string) $request->getParam('account')
            );
        } catch (CommissionRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Refresh', 'true');
    }

    private function own(string $id): InviteCode
    {
        return InviteCode::query()->where('user_id', $this->user->id)->find((int) $id)
            ?? throw new InviteRefused('没有这条链接');
    }

    /**
     * @return numeric-string '0' when it is not an amount
     */
    private static function amount(ServerRequest $request): string
    {
        $amount = trim((string) $request->getParam('amount'));

        return preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $amount) === 1 ? $amount : '0';
    }
}

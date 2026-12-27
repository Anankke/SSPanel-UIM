<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\Payback;
use App\Models\User;
use App\Services\Wallet;
use App\Services\Withdrawals;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function bcdiv;
use function ctype_digit;
use function is_numeric;
use function max;
use function round;
use function strtotime;

final class InviteController extends Base
{
    private const PAGE_SIZE = 10;

    public function fetch(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        $since = (int) strtotime($user->reg_date);
        $codes = [];
        $own = InviteCode::refusal($user) === '' ? InviteCode::query()->where('user_id', $user->id)->get() : [];

        foreach ($own as $code) {
            $codes[] = [
                'id' => (int) $code->id,
                'user_id' => (int) $user->id,
                'code' => $code->code,
                'status' => 0,
                'pv' => 0,
                'created_at' => $since,
                'updated_at' => $since,
            ];
        }

        $rate = Config::obtain('invite_reward_rate');

        return self::answer($response, [
            'codes' => $codes,
            // Users invited, rewards received, rewards on their way, percentage, rewards to withdraw.
            'stat' => [
                User::query()->where('ref_by', $user->id)->count(),
                self::cents(Payback::query()->where('ref_by', $user->id)->sum('ref_get')),
                0,
                is_numeric($rate) ? (int) round((float) $rate * 100) : 0,
                self::cents($user->commission),
            ],
        ]);
    }

    public function save(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        $refusal = InviteCode::refusal($user);

        if ($refusal !== '') {
            throw new RequestRefused($refusal);
        }

        if (InviteCode::query()->where('user_id', $user->id)->exists()) {
            throw new RequestRefused('每个账号只有一个邀请码');
        }

        (new InviteCode())->add($user->id);

        return self::answer($response);
    }

    public function details(ServerRequest $request, Response $response): ResponseInterface
    {
        $paybacks = Payback::query()->where('ref_by', self::user($request)->id);
        $total = $paybacks->count();
        $page = $paybacks->orderBy('id', 'desc')->forPage(
            max((int) self::input($request, 'current'), 1),
            max((int) self::input($request, 'page_size'), self::PAGE_SIZE)
        );
        $details = [];

        foreach ($page->get() as $payback) {
            $details[] = [
                'id' => (int) $payback->id,
                'trade_no' => (string) $payback->invoice_id,
                'order_amount' => self::cents($payback->total),
                'get_amount' => self::cents($payback->ref_get),
                'created_at' => (int) $payback->datetime,
            ];
        }

        return self::answer($response, $details, ['total' => $total]);
    }

    public function transfer(ServerRequest $request, Response $response): ResponseInterface
    {
        $cents = self::input($request, 'transfer_amount');
        Wallet::toBalance(self::user($request)->id, ctype_digit($cents) ? bcdiv($cents, '100', 2) : '0');

        return self::answer($response);
    }

    public function withdraw(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        Withdrawals::apply(
            $user->id,
            $user->commission,
            self::input($request, 'withdraw_method'),
            self::input($request, 'withdraw_account')
        );

        return self::answer($response);
    }
}

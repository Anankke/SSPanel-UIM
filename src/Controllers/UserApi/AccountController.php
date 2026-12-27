<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\HourlyUsage;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\GiftCards;
use App\Services\Node\NodeService;
use App\Services\Password;
use App\Services\Subscribe;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_sum;
use function count;
use function in_array;
use function json_decode;
use function round;
use function strtotime;

final class AccountController extends Base
{
    // V2Board has other kinds of gift cards, ours add to the balance.
    private const GIFT_CARD_BALANCE = 1;

    public function checkLogin(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::answer($response, [
            'is_login' => true,
            'is_admin' => (bool) self::user($request)->is_admin,
        ]);
    }

    public function info(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);

        return self::answer($response, [
            'email' => $user->email,
            'transfer_enable' => (int) $user->transfer_enable,
            'u' => (int) $user->u,
            'd' => (int) $user->d,
            'device_limit' => $user->node_iplimit ?: null,
            'last_login_at' => (int) $user->last_login_time,
            'created_at' => (int) strtotime($user->reg_date),
            'banned' => 0,
            'is_admin' => (int) $user->is_admin,
            'auto_renewal' => 0,
            'remind_expire' => $user->remind_expire,
            'remind_traffic' => $user->remind_traffic,
            'expired_at' => Plan::endOf($user),
            'balance' => self::cents($user->money),
            'commission_balance' => self::cents($user->commission),
            'plan_id' => Plan::of($user)?->id(),
            'discount' => $user->discount ?: null,
            'commission_rate' => (int) round((float) $user->commission_rate) ?: null,
            'telegram_id' => null,
            'uuid' => $user->uuid,
            'avatar_url' => $user->getDiceBearAttribute(),
        ]);
    }

    public function update(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);

        foreach (['remind_expire', 'remind_traffic'] as $reminder) {
            $on = $request->getParam($reminder);

            if ($on === null) {
                continue;
            }

            // Themes send a number, its digits or a boolean.
            if (! in_array($on, [0, 1, '0', '1', true, false], true)) {
                throw new RequestRefused('提醒只能是开或者关');
            }

            $user->setAttribute($reminder, (int) $on);
        }

        $user->save();

        return self::answer($response);
    }

    public function subscription(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        $plan = Plan::of($user);

        return self::answer($response, [
            'plan_id' => $plan?->id(),
            'plan' => $plan?->toArray(),
            'token' => Subscribe::token($user),
            'subscribe_url' => Subscribe::getClientLink($user),
            'expired_at' => Plan::endOf($user),
            'u' => (int) $user->u,
            'd' => (int) $user->d,
            'transfer_enable' => (int) $user->transfer_enable,
            'speed_limit' => $user->node_speedlimit ?: null,
            'device_limit' => $user->node_iplimit ?: null,
            'alive_ip' => $user->node_iplimit === 0 ? 0 : count(NodeService::aliveIps($user->id)),
            'email' => $user->email,
            'uuid' => $user->uuid,
            'reset_day' => $plan?->daysToReset(),
            'next_reset_at' => $plan?->nextReset(),
            'allow_new_period' => 0,
        ]);
    }

    public function resetSecurity(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);
        $user->revokeSubscription();

        return self::answer($response, Subscribe::getClientLink($user));
    }

    public function changePassword(ServerRequest $request, Response $response): ResponseInterface
    {
        Password::replace(
            self::user($request),
            self::input($request, 'old_password'),
            self::input($request, 'new_password')
        );

        return self::answer($response);
    }

    public function stat(ServerRequest $request, Response $response): ResponseInterface
    {
        $user = self::user($request);

        return self::answer($response, [
            Order::query()->where('user_id', $user->id)->where('status', 'pending_payment')->count(),
            Ticket::query()->where('userid', $user->id)->where('status', '!=', 'closed')->count(),
            User::query()->where('ref_by', $user->id)->count(),
        ]);
    }

    public function trafficLog(ServerRequest $request, Response $response): ResponseInterface
    {
        $days = Config::obtain('traffic_log')
            ? HourlyUsage::query()->where('user_id', self::user($request)->id)->orderBy('date', 'desc')->get()
            : [];
        $log = [];

        foreach ($days as $day) {
            $log[] = [
                // Upload and download are not kept apart, and the rate is already in.
                'u' => 0,
                'd' => (int) array_sum((array) json_decode($day->usage, true)),
                'record_at' => (int) strtotime($day->date),
                'server_rate' => 1,
            ];
        }

        return self::answer($response, $log);
    }

    public function redeemGiftCard(ServerRequest $request, Response $response): ResponseInterface
    {
        $card = GiftCards::redeem(self::input($request, 'giftcard'), self::user($request)->id);

        return self::answer($response, true, ['type' => self::GIFT_CARD_BALANCE, 'value' => self::cents($card->balance)]);
    }
}

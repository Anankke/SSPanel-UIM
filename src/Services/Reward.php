<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Payback;
use App\Models\User;
use App\Utils\Tools;
use Exception;
use function random_int;
use function round;
use const PHP_INT_MAX;

final class Reward
{
    // What user.commission_type says, besides 0 for what the site does.
    private const EVERY_ORDER = 1;
    private const FIRST_ORDER = 2;

    /**
     * The part of a payment that this user gets for having invited the one who pays.
     */
    public static function rateOf(User $inviter): float
    {
        $own = (float) $inviter->commission_rate / 100;

        return $own > 0 ? $own : (float) Config::obtain('invite_reward_rate');
    }

    public static function issuePaybackReward($user_id, $ref_user_id, $total, $invoice_id): void
    {
        $ref_get = 0;

        $ref_user = (new User())->where('id', $ref_user_id)
            ->where('account_standing', 'active')
            ->where('is_shadow_banned', 0)
            ->first();

        $exsit_payback = (new Payback())->where('userid', $user_id)
            ->where('invoice_id', $invoice_id)
            ->first();

        if ($ref_user !== null && $exsit_payback === null) {
            $invite_reward_rate = self::rateOf($ref_user);
            $invite_reward_mode = match ($ref_user->commission_type) {
                self::EVERY_ORDER, self::FIRST_ORDER => 'reward_count',
                default => Config::obtain('invite_reward_mode'),
            };

            if ($invite_reward_mode === 'reward_count') {
                $invite_reward_count_limit = match ($ref_user->commission_type) {
                    self::EVERY_ORDER => PHP_INT_MAX,
                    self::FIRST_ORDER => 1,
                    default => Config::obtain('invite_reward_count_limit'),
                };

                $invite_reward_count = (new Payback())->where('userid', $user_id)
                    ->where('ref_by', $ref_user_id)
                    ->count();

                if ($invite_reward_count < $invite_reward_count_limit) {
                    $ref_get = $total * $invite_reward_rate;
                }
            }

            if ($invite_reward_mode === 'reward_total') {
                $invite_reward_total_limit = Config::obtain('invite_reward_total_limit');

                $invite_reward_total = (new Payback())->where('userid', $user_id)
                    ->where('ref_by', $ref_user_id)
                    ->sum('ref_get');

                if ($invite_reward_total < $invite_reward_total_limit) {
                    $ref_get = $total * $invite_reward_rate;

                    if ($invite_reward_total + $ref_get > $invite_reward_total_limit) {
                        $ref_get = $invite_reward_total_limit - $invite_reward_total;
                    }
                }
            }
        }

        if (round((float) $ref_get, 2) > 0) {
            Wallet::credit(
                $ref_user->id,
                $ref_get,
                '邀请用户 #' . $user_id . ' 返利',
                Withdrawals::minimum() > 0 ? Purse::Commission : Purse::Money
            );
            // 添加返利记录
            (new Payback())->add(
                (float) $total,
                $user_id,
                $ref_user_id,
                (float) $ref_get,
                $invoice_id,
            );
        }
    }

    /**
     * What the inviter gets when the invited user pays through a gateway for the first time
     */
    public static function issueFirstPaymentReward(int $ref_user_id): void
    {
        $traffic = (int) Config::obtain('invite_pay_traffic_reward');

        if ($traffic > 0) {
            $inviter = (new User())->where('id', $ref_user_id)
                ->where('account_standing', 'active')
                ->where('is_shadow_banned', 0)
                ->value('id');

            if ($inviter !== null) {
                Entitlement::addTraffic($inviter, Tools::gbToB($traffic));
            }
        }
    }

    public static function issueRegReward($user_id, $ref_user_id): void
    {
        $invite_reg_money_reward = Config::obtain('invite_reg_money_reward');
        $invite_reg_traffic_reward = Config::obtain('invite_reg_traffic_reward');

        $user = (new User())->where('id', $user_id)->first();

        $ref_user = (new User())->where('id', $ref_user_id)
            ->where('account_standing', 'active')
            ->where('is_shadow_banned', 0)
            ->first();

        if ($user !== null && $ref_user !== null) {
            if ($invite_reg_money_reward !== 0) {
                Wallet::credit($user->id, $invite_reg_money_reward, '被用户 #' . $ref_user_id . ' 邀请注册奖励');
            }

            if ($invite_reg_traffic_reward !== 0) {
                Entitlement::addTraffic($ref_user->id, Tools::gbToB($invite_reg_traffic_reward));
            }
        }
    }

    public static function issueCheckinReward(User $user): int|false
    {
        if (! Config::obtain('enable_checkin') || ! $user->isAbleToCheckin()) {
            return false;
        }

        $checkin_min = Config::obtain('checkin_min');
        $checkin_max = Config::obtain('checkin_max');

        if ($checkin_min === $checkin_max) {
            $traffic = $checkin_min;
        } else {
            try {
                $traffic = random_int($checkin_min, $checkin_max);
            } catch (Exception) {
                $traffic = 0;
            }
        }

        $traffic = Extension::get()->checkinReward($user, $traffic);

        return Entitlement::checkIn($user->id, Tools::mbToB($traffic)) ? $traffic : false;
    }
}

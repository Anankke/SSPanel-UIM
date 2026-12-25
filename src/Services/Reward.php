<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Payback;
use App\Models\User;
use App\Utils\Tools;
use Exception;
use function random_int;
use function strtotime;
use function time;

final class Reward
{
    public static function issuePaybackReward($user_id, $ref_user_id, $total, $invoice_id): void
    {
        $ref_get = 0;

        $ref_user = (new User())->where('id', $ref_user_id)
            ->where('is_banned', 0)
            ->where('is_shadow_banned', 0)
            ->first();

        $exsit_payback = (new Payback())->where('userid', $user_id)
            ->where('invoice_id', $invoice_id)
            ->first();

        if ($ref_user !== null && $exsit_payback === null) {
            $invite_reward_mode = Config::obtain('invite_reward_mode');
            $invite_reward_rate = Config::obtain('invite_reward_rate');

            if ($invite_reward_mode === 'reward_count') {
                $invite_reward_count_limit = Config::obtain('invite_reward_count_limit');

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

        if ($ref_get !== 0) {
            Wallet::credit($ref_user->id, $ref_get, '邀请用户 #' . $user_id . ' 返利');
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

    public static function issueRegReward($user_id, $ref_user_id): void
    {
        $invite_reg_money_reward = Config::obtain('invite_reg_money_reward');
        $invite_reg_traffic_reward = Config::obtain('invite_reg_traffic_reward');

        $user = (new User())->where('id', $user_id)->first();

        $ref_user = (new User())->where('id', $ref_user_id)
            ->where('is_banned', 0)
            ->where('is_shadow_banned', 0)
            ->first();

        if ($user !== null && $ref_user !== null) {
            if ($invite_reg_money_reward !== 0) {
                Wallet::credit($user->id, $invite_reg_money_reward, '被用户 #' . $ref_user_id . ' 邀请注册奖励');
            }

            if ($invite_reg_traffic_reward !== 0) {
                $ref_user->increment('transfer_enable', Tools::gbToB($invite_reg_traffic_reward));
            }
        }
    }

    public static function issueCheckinReward($user_id): int|false
    {
        if (! Config::obtain('enable_checkin')) {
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

        $today_start = strtotime('today');
        $tomorrow_start = strtotime('tomorrow');

        $updated = (new User())->where('id', $user_id)
            ->where('is_shadow_banned', 0)
            ->where(static function ($query) use ($today_start, $tomorrow_start): void {
                $query->where('last_check_in_time', '<', $today_start)
                    ->orWhere('last_check_in_time', '>=', $tomorrow_start);
            })
            ->update([
                'transfer_enable' => DB::connection()->raw('transfer_enable + ' . Tools::mbToB($traffic)),
                'last_check_in_time' => time(),
            ]);

        if ($updated === 0) {
            return false;
        }

        return $traffic;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Config;
use App\Models\Order;
use App\Models\User;
use App\Services\Mail;
use App\Services\Notification;
use DateTimeImmutable;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use const PHP_EOL;

/**
 * Tells users that their class ends within expire_remind_days, once for each end. Those whose next plan is paid for, or
 * renews by itself, hear nothing, nor do those who do not want to.
 */
final class ExpiryReminder
{
    public static function send(DateTimeImmutable $now): void
    {
        $days = (int) Config::obtain('expire_remind_days');
        $users = User::query();
        $users->where('class', '>', 0)
            ->where('remind_expire', 1)
            ->where('class_expire', '>', $now->format('Y-m-d H:i:s'))
            ->where('class_expire', '<=', $now->modify('+' . $days . ' days')->format('Y-m-d H:i:s'))
            // An end that was moved forward is no news: the user did that.
            ->where(static function (Builder $query): void {
                $query->whereNull('expire_reminded_for')->orWhereColumn('class_expire', '>', 'expire_reminded_for');
            })
            ->whereNotIn('id', Order::query()->where('auto_renew', 1)->whereIn('status', ['activated', 'expired'])->select('user_id'))
            ->whereNotIn(
                'id',
                Order::query()->where('product_type', 'tabp')->where('status', 'pending_activation')->select('user_id')
            );
        $count = 0;

        foreach ($users->lazyById(500) as $user) {
            $user->expire_reminded_for = $user->class_expire;
            $user->save();
            self::tell($user);
            $count++;
        }

        echo '提醒了 ' . $count . ' 个快到期的用户' . PHP_EOL;
    }

    private static function tell(User $user): void
    {
        /** @var string $site */
        $site = Config::obtain('appName');

        try {
            Notification::notifyUser(
                $user,
                $site . '-你的账号等级快到期了',
                '你好，你的账号等级将在 ' . $user->class_expire . ' 到期。要继续使用，请在这之前到<a href="'
                    . Mail::siteUrl() . '/user/product">商店</a>续费。'
            );
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            echo $e->getMessage() . PHP_EOL;
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\User;
use App\Services\IM\ImType;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Throwable;
use const PHP_EOL;

final class Notification
{
    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     * @throws ClientExceptionInterface
     */
    public static function notifyAdmin($title = '', $msg = '', $template = 'warn.tpl'): void
    {
        $admins = (new User())->where('is_admin', 1)->get();

        foreach ($admins as $admin) {
            if ($admin->contact_method === 1 || $admin->im_type === ImType::None->value) {
                (new EmailQueue())->add(
                    $admin->email,
                    $title,
                    $template,
                    [
                        'user' => $admin,
                        'title' => $title,
                        'text' => $msg,
                    ]
                );
            } else {
                IM::send($admin->im_value, $msg, $admin->im_type);
            }
        }
    }

    /**
     * For news that mail cannot carry. The admins' choice of contact method does not matter here.
     *
     * @return bool whether it reached anyone
     */
    public static function notifyAdminIm(string $msg): bool
    {
        $admins = (new User())->where('is_admin', 1)->where('im_type', '!=', ImType::None->value)->get();
        $reached = false;

        foreach ($admins as $admin) {
            try {
                IM::send($admin->im_value, Config::obtain('appName') . '：' . $msg, $admin->im_type);
                $reached = true;
            } catch (Throwable $e) {
                echo $e->getMessage() . PHP_EOL;
            }
        }

        return $reached;
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     * @throws ClientExceptionInterface
     */
    public static function notifyUser($user, $title = '', $msg = '', $template = 'warn.tpl'): void
    {
        if ($user->contact_method === 1 || $user->im_type === ImType::None->value) {
            (new EmailQueue())->add(
                $user->email,
                $title,
                $template,
                [
                    'user' => $user,
                    'title' => $title,
                    'text' => $msg,
                ]
            );
        } else {
            IM::send($user->im_value, $msg, $user->im_type);
        }
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     */
    public static function notifyAllUser($title = '', $msg = '', $template = 'warn.tpl'): void
    {
        $users = User::all();

        foreach ($users as $user) {
            if ($user->contact_method === 1 || $user->im_type === ImType::None->value) {
                (new EmailQueue())->add(
                    $user->email,
                    $title,
                    $template,
                    [
                        'user' => $user,
                        'title' => $title,
                        'text' => $msg,
                    ]
                );
            } else {
                IM::send($user->im_value, $msg, $user->im_type);
            }
        }
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     */
    public static function notifyUserGroup(string $msg = ''): void
    {
        if (Config::obtain('enable_telegram_group_notify')) {
            IM::send((string) Config::obtain('telegram_chatid'), $msg, ImType::Telegram->value);
        }

        if (Config::obtain('enable_discord_channel_notify')) {
            IM::send((string) Config::obtain('discord_channel_id'), $msg, ImType::Discord->value);
        }

        if (Config::obtain('enable_slack_channel_notify')) {
            IM::send((string) Config::obtain('slack_channel_id'), $msg, ImType::Slack->value);
        }
    }
}

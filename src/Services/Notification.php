<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\User;
use App\Services\IM\Base;
use App\Services\IM\ImType;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Throwable;
use function array_filter;
use function array_values;
use function htmlspecialchars;
use function nl2br;
use const PHP_EOL;

final class Notification
{
    public static function isByMail(User $user): bool
    {
        return $user->contact_method === 1 || $user->im_type === ImType::None->value;
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     * @throws ClientExceptionInterface
     */
    public static function notifyAdmin($title = '', $msg = '', $template = 'warn.tpl', ?NoticeLink $link = null, string $cut = Base::CUT): void
    {
        $admins = (new User())->where('is_admin', 1)->get();
        self::tryEach($admins, static fn (User $admin) => self::notifyUser($admin, $title, $msg, $template, $link, $cut));
    }

    /**
     * For news that mail cannot carry. The admins' choice of contact method does not matter here.
     *
     * @return bool whether it reached anyone
     */
    public static function notifyAdminIm(string $msg, ?NoticeLink $link = null): bool
    {
        $admins = (new User())->where('is_admin', 1)->where('im_type', '!=', ImType::None->value)->get();
        $html = nl2br(htmlspecialchars(Config::obtain('appName') . '：' . $msg));
        $reached = false;

        foreach ($admins as $admin) {
            try {
                IM::sendHtml($admin->im_value, $html, $admin->im_type, $link?->forChat() ?? '');
                $reached = true;
            } catch (Throwable $e) {
                echo $e->getMessage() . PHP_EOL;
            }
        }

        return $reached;
    }

    /**
     * @param string $msg HTML
     *
     * @throws GuzzleException
     * @throws TelegramSDKException
     * @throws ClientExceptionInterface
     */
    public static function notifyUser($user, $title = '', $msg = '', $template = 'warn.tpl', ?NoticeLink $link = null, string $cut = Base::CUT): void
    {
        if (self::isByMail($user)) {
            (new EmailQueue())->add(
                $user->email,
                $title,
                $template,
                [
                    'user' => $user,
                    'title' => $title,
                    'text' => $msg,
                    ...($link?->forMail() ?? []),
                ]
            );
        } else {
            IM::sendHtml($user->im_value, $msg, $user->im_type, $link?->forChat() ?? '', $cut);
        }
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     */
    public static function notifyAllUser($title = '', $msg = '', $template = 'warn.tpl', ?NoticeLink $link = null): void
    {
        foreach (User::all() as $user) {
            self::notifyUser($user, $title, $msg, $template, $link);
        }
    }

    /**
     * @throws GuzzleException
     * @throws TelegramSDKException
     */
    public static function notifyUserGroup(string $msg = ''): void
    {
        self::tryEach(self::groups(), static fn (array $group) => IM::send($group[1], $msg, $group[0]->value));
    }

    public static function notifyUserGroupHtml(string $html, string $cut = Base::CUT): void
    {
        self::tryEach(self::groups(), static fn (array $group) => IM::sendHtml($group[1], $html, $group[0]->value, cut: $cut));
    }

    private static function tryEach(iterable $receivers, callable $send): void
    {
        $failure = null;

        foreach ($receivers as $receiver) {
            try {
                $send($receiver);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return list<array{ImType, string}>
     */
    private static function groups(): array
    {
        return array_values(array_filter([
            Config::obtain('enable_telegram_group_notify') ? [ImType::Telegram, (string) Config::obtain('telegram_chatid')] : null,
            Config::obtain('enable_discord_channel_notify') ? [ImType::Discord, (string) Config::obtain('discord_channel_id')] : null,
            Config::obtain('enable_slack_channel_notify') ? [ImType::Slack, (string) Config::obtain('slack_channel_id')] : null,
        ]));
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use voku\helper\AntiXSS;
use function array_keys;
use function error_log;
use function implode;
use function is_string;

/**
 * What users do with their tickets, on the pages and through the API
 */
final class TicketDesk
{
    /**
     * @throws TicketRefused
     */
    public static function open(User $user, string $title, string $type, string $comment): Ticket
    {
        if (! Config::obtain('enable_ticket') || $user->is_shadow_banned) {
            throw new TicketRefused('工单创建失败');
        }

        $missing = array_keys(['主题' => $title, '类型' => $type, '内容' => $comment], '', true);

        if ($missing !== []) {
            throw new TicketRefused('请填写工单' . implode('、', $missing));
        }

        if (! (new RateLimit())->checkRateLimit('ticket', (string) $user->id)) {
            throw new TicketRefused('最近 30 天开的工单已到上限，请在已有的工单里回复');
        }

        $ticket = Tickets::open($user, self::clean($title), self::clean($type), self::clean($comment));
        self::tellAdmins('新工单被开启', '管理员，有人开启了新的工单，请你及时处理。');

        return $ticket;
    }

    /**
     * @throws TicketRefused
     */
    public static function reply(User $user, int $id, string $comment): void
    {
        if (! Config::obtain('enable_ticket') || $user->is_shadow_banned) {
            throw new TicketRefused('工单回复失败');
        }

        if ($comment === '') {
            throw new TicketRefused('请填写回复内容');
        }

        $ticket = Tickets::replyAsUser($id, $user, self::clean($comment));
        self::tellAdmins(
            '工单被回复',
            '管理员，有人回复了 <a href="' .
            $_ENV['baseUrl'] . '/admin/ticket/' . $ticket->id . '/view">#' . $ticket->id .
            '</a> 工单，请你及时处理。'
        );
    }

    /**
     * @throws TicketRefused
     */
    public static function close(User $user, int $id): void
    {
        if (! Config::obtain('enable_ticket')) {
            throw new TicketRefused('工单关闭失败');
        }

        Tickets::close($id, $user->id);
    }

    private static function clean(string $text): string
    {
        return (string) (new AntiXSS())->xss_clean($text);
    }

    /**
     * By now the ticket is saved, so a notice that cannot be sent is no failure for the user.
     */
    private static function tellAdmins(string $title, string $text): void
    {
        if (! Config::obtain('mail_ticket')) {
            return;
        }

        $site = Config::obtain('appName');

        try {
            Notification::notifyAdmin((is_string($site) ? $site : '') . '-' . $title, $text);
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            error_log($e->getMessage());
        }
    }
}

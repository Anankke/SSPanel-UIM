<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function array_keys;
use function error_log;
use function htmlspecialchars;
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

        $ticket = Tickets::open($user, $title, $type, $comment);
        self::tellAdmins('新工单被开启', $user, '开启了新的', $ticket);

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

        $ticket = Tickets::replyAsUser($id, $user, $comment);
        self::tellAdmins('工单被回复', $user, '回复了', $ticket);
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

    /**
     * By now the ticket is saved, so a notice that cannot be sent is no failure for the user.
     */
    private static function tellAdmins(string $title, User $user, string $did, Ticket $ticket): void
    {
        if (! Config::obtain('mail_ticket')) {
            return;
        }

        $site = Config::obtain('appName');
        $who = '用户 #' . $user->id . ($user->user_name === '' ? '' : '（' . $user->user_name . '）');

        try {
            Notification::notifyAdmin(
                (is_string($site) ? $site : '') . '-' . $title,
                '管理员，' . htmlspecialchars($who) . $did . '工单 #' . $ticket->id . '「' . htmlspecialchars($ticket->title) . '」，请你及时处理。',
                link: NoticeLink::to('/admin/ticket/' . $ticket->id . '/view', '查看工单')
            );
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            error_log($e->getMessage());
        }
    }
}

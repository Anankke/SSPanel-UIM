<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function array_key_exists;
use function array_keys;
use function error_log;
use function htmlspecialchars;
use function implode;
use function is_string;
use function mb_strlen;
use function mb_substr;
use function nl2br;
use function preg_match;
use function strtolower;
use function trim;

final class TicketSupport
{
    // Discord refuses more than 2000 characters, the link and the marks included.
    private const int CHAT_LENGTH = 1500;
    private const int SUBJECT_LENGTH = 255;

    public static function user(string $who): User
    {
        $who = trim($who);
        $user = preg_match('/^\d{1,18}$/D', $who) === 1
            ? User::query()->find((int) $who)
            : User::query()->where('email', strtolower($who))->first();

        return $user ?? throw new TicketRefused('没有这个用户');
    }

    /**
     * @throws TicketRefused
     */
    public static function assertEnabled(): void
    {
        if (! Config::obtain('enable_ticket')) {
            throw new TicketRefused('工单系统没有启用，用户看不到工单');
        }
    }

    public static function open(
        User $user,
        string $title,
        string $type,
        string $comment,
        TicketNotice $notice = TicketNotice::Link
    ): Ticket {
        self::assertEnabled();
        $missing = array_keys(['主题' => trim($title), '内容' => trim($comment)], '', true);

        if ($missing !== []) {
            throw new TicketRefused('请填写工单' . implode('、', $missing));
        }

        if (! array_key_exists($type, Ticket::TYPES)) {
            throw new TicketRefused('没有这种工单类型');
        }

        $ticket = Tickets::openAsAdmin($user, $title, $type, $comment);

        if (self::takesContent($user, $comment, $notice)) {
            self::tell($user, $title, self::content($ticket, '', $comment));
        } else {
            self::tell($user, '你有新的工单', '你好，你有一张新的' . self::link($ticket, '工单') . '，请登录网站查看。');
        }

        return $ticket;
    }

    public static function reply(int $id, string $comment, TicketNotice $notice = TicketNotice::Link): Ticket
    {
        if ($comment === '') {
            throw new TicketRefused('请输入评论内容');
        }

        $ticket = Tickets::replyAsAdmin($id, $comment);
        self::tellOfReply($ticket, '有人', $comment, $notice);

        return $ticket;
    }

    public static function replyAsAssistant(int $id, string $comment): Ticket
    {
        $ticket = Tickets::replyAsAssistant($id, $comment);
        self::tellOfReply($ticket, 'AI助理', $comment, TicketNotice::Link);

        return $ticket;
    }

    private static function tellOfReply(Ticket $ticket, string $who, string $comment, TicketNotice $notice): void
    {
        $user = User::query()->find($ticket->userid);

        if ($user === null) {
            return;
        }

        self::tell($user, '工单被回复', self::takesContent($user, $comment, $notice)
            ? self::content($ticket, '你好，' . $who . '回复了工单，请你查看。<br><br>', $comment)
            : '你好，' . $who . '回复了' . self::link($ticket, '工单') . '，请你查看。');
    }

    private static function takesContent(User $user, string $comment, TicketNotice $notice): bool
    {
        return $notice === TicketNotice::Content &&
            (Notification::isByMail($user) || mb_strlen($comment) <= self::CHAT_LENGTH);
    }

    private static function content(Ticket $ticket, string $opening, string $comment): string
    {
        return '<span style="display:block;text-align:left;overflow-wrap:break-word">' . $opening
            . '<b>' . htmlspecialchars($ticket->title) . '</b><br><br>' . nl2br(htmlspecialchars($comment)) . '<br><br>' . self::link($ticket, '查看或回复') . '</span>';
    }

    private static function link(Ticket $ticket, string $text): string
    {
        return '<a href="' . Mail::siteUrl() . '/user/ticket/' . $ticket->id . '/view">' . $text . '</a>';
    }

    /**
     * By now the ticket is saved, so a notice that cannot be sent is no failure for the admin.
     */
    private static function tell(User $user, string $title, string $text): void
    {
        $site = Config::obtain('appName');

        try {
            Notification::notifyUser(
                $user,
                mb_substr((is_string($site) ? $site : '') . '-' . $title, 0, self::SUBJECT_LENGTH),
                $text
            );
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            error_log($e->getMessage());
        }
    }
}

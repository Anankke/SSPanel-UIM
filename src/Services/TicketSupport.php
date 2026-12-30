<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use Throwable;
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
use function preg_match_all;
use function strtolower;
use function trim;

final class TicketSupport
{
    public const string UNTOLD = '工单已保存，但通知没有发出去，不用再写一遍';

    // Discord refuses more than 2000 characters, the link and the marks included.
    private const int CHAT_LENGTH = 1500;
    private const int SUBJECT_LENGTH = 255;

    public static function user(string $who): User
    {
        $who = trim($who);
        $user = preg_match('/^\d{1,18}$/D', $who) === 1
            ? User::query()->find((int) $who)
            // MariaDB and MySQL take a wide space for an empty email.
            : User::query()->where('email', strtolower($who))->where('email', '!=', '')->first();

        return $user ?? throw new TicketRefused('没有这个用户');
    }

    public static function assertReadableBy(User $user): void
    {
        if (! Config::obtain('enable_ticket')) {
            throw new TicketRefused('工单系统没有启用，用户看不到工单');
        }

        if ($user->isBanned()) {
            throw new TicketRefused('这个用户被封禁了，登录后只看得到封禁页，看不到工单');
        }
    }

    public static function open(
        User $user,
        string $title,
        string $type,
        string $comment,
        TicketNotice $notice = TicketNotice::Link
    ): Ticket {
        self::assertReadableBy($user);
        $missing = array_keys(['主题' => trim($title), '内容' => trim($comment)], '', true);

        if ($missing !== []) {
            throw new TicketRefused('请填写工单' . implode('、', $missing));
        }

        if (! array_key_exists($type, Ticket::TYPES)) {
            throw new TicketRefused('没有这种工单类型');
        }

        $ticket = Tickets::openAsAdmin($user, $title, $type, $comment);
        $ticket->isUserTold = self::succeeds(static fn () => self::takesContent($user, $ticket, $comment, $notice)
            ? self::tell($user, $title, self::content($ticket, '', $comment), $ticket, '查看或回复')
            : self::tell($user, '你有新的工单', '你好，你有一张新的工单 #' . $ticket->id . '，请登录网站查看。', $ticket, '查看工单'));

        return $ticket;
    }

    public static function reply(int $id, string $comment, TicketNotice $notice = TicketNotice::Link): Ticket
    {
        if ($comment === '') {
            throw new TicketRefused('请输入评论内容');
        }

        $ticket = Tickets::replyAsAdmin($id, $comment);
        $ticket->isUserTold = self::succeeds(static fn () => self::tellOfReply($ticket, '有人', $comment, $notice));

        return $ticket;
    }

    public static function replyAsAssistant(int $id, string $comment): Ticket
    {
        $ticket = Tickets::replyAsAssistant($id, $comment);
        $ticket->isUserTold = self::succeeds(static fn () => self::tellOfReply($ticket, 'AI助理', $comment, TicketNotice::Link));

        return $ticket;
    }

    private static function tellOfReply(Ticket $ticket, string $who, string $comment, TicketNotice $notice): void
    {
        $user = User::query()->findOrFail($ticket->userid);
        $text = '你好，' . $who . '回复了工单 #' . $ticket->id . '，请你查看。';

        if (self::takesContent($user, $ticket, $comment, $notice)) {
            self::tell($user, '工单被回复', self::content($ticket, $text . '<br><br>', $comment), $ticket, '查看或回复');
        } else {
            self::tell($user, '工单被回复', $text, $ticket, '查看工单');
        }
    }

    private static function takesContent(User $user, Ticket $ticket, string $comment, TicketNotice $notice): bool
    {
        return $notice === TicketNotice::Content &&
            (Notification::isByMail($user) || self::chatLength($ticket->title) + self::chatLength($comment) <= self::CHAT_LENGTH);
    }

    // The signs that Discord::escape() puts a backslash before.
    private static function chatLength(string $text): int
    {
        return mb_strlen($text) + (int) preg_match_all('/[\\\\*_~`|<>\[\]#]|^-/m', $text);
    }

    private static function content(Ticket $ticket, string $opening, string $comment): string
    {
        return '<span style="display:block;text-align:left;overflow-wrap:break-word">' . $opening
            . '<b>' . htmlspecialchars($ticket->title) . '</b><br><br>' . nl2br(htmlspecialchars($comment)) . '</span>';
    }

    private static function tell(User $user, string $title, string $text, Ticket $ticket, string $button): void
    {
        $site = Config::obtain('appName');
        Notification::notifyUser(
            $user,
            mb_substr((is_string($site) ? $site : '') . '-' . $title, 0, self::SUBJECT_LENGTH),
            $text,
            link: NoticeLink::to('/user/ticket/' . $ticket->id . '/view', $button)
        );
    }

    private static function succeeds(callable $tell): bool
    {
        try {
            $tell();

            return true;
        } catch (Throwable $e) {
            error_log($e->getMessage());

            return false;
        }
    }
}

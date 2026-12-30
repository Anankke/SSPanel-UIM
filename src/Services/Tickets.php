<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\Ticket;
use App\Models\User;
use DateTimeImmutable;
use function end;
use function json_decode;
use function json_encode;
use function time;
use const JSON_THROW_ON_ERROR;
use const PHP_EOL;

/**
 * The only writer of the status and the comments of tickets.
 *
 * All comments of a ticket are one value: whoever adds one locks the ticket first and adds to what is there then.
 */
final class Tickets
{
    private const WAITS_FOR_ADMIN = 'open_wait_admin';
    private const WAITS_FOR_USER = 'open_wait_user';
    private const CLOSED = 'closed';

    public static function open(User $user, string $title, string $type, string $comment): Ticket
    {
        return self::create($user, $title, $type, self::WAITS_FOR_ADMIN, 'user', $user->user_name, $comment);
    }

    public static function openAsAdmin(User $user, string $title, string $type, string $comment): Ticket
    {
        return self::create($user, $title, $type, self::WAITS_FOR_USER, 'admin', 'Admin', $comment);
    }

    /**
     * @throws TicketRefused
     */
    public static function replyAsUser(int $id, User $user, string $comment): Ticket
    {
        return self::reply($id, $user->id, self::WAITS_FOR_ADMIN, 'user', $user->user_name, $comment);
    }

    /**
     * @throws TicketRefused
     */
    public static function replyAsAdmin(int $id, string $comment): Ticket
    {
        return self::reply($id, null, self::WAITS_FOR_USER, 'admin', 'Admin', $comment);
    }

    /**
     * @throws TicketRefused
     */
    public static function replyAsAssistant(int $id, string $comment): Ticket
    {
        return self::reply($id, null, self::WAITS_FOR_USER, 'llm', 'AI Assistant', $comment);
    }

    /**
     * @param int|null $owner_id the user whose ticket it has to be, null for any
     *
     * @throws TicketRefused
     */
    public static function close(int $id, ?int $owner_id = null): void
    {
        DB::connection()->transaction(static function () use ($id, $owner_id): void {
            $ticket = Ticket::findLocked($id);

            if ($ticket === null || ($owner_id !== null && $ticket->userid !== $owner_id)) {
                throw new TicketRefused('工单不存在');
            }

            if ($ticket->status === self::CLOSED) {
                throw new TicketRefused('工单已关闭，无需重复操作');
            }

            $ticket->status = self::CLOSED;
            $ticket->save();
        }, 3);
    }

    /**
     * Closes those that were answered at least ticket_auto_close_days ago and that the user has not come back to.
     */
    public static function closeUnanswered(DateTimeImmutable $now): void
    {
        $days = (int) Config::obtain('ticket_auto_close_days');

        if ($days <= 0) {
            return;
        }

        $since = $now->getTimestamp() - $days * 86400;
        $waiting = Ticket::query();
        $waiting->where('status', self::WAITS_FOR_USER)->where('datetime', '<=', $since);
        $closed = 0;

        foreach ($waiting->lazyById(200) as $ticket) {
            $closed += (int) (self::isUnanswered($ticket, $since) && self::closeOneUnanswered($ticket->id, $since));
        }

        echo '关闭了 ' . $closed . ' 张没有下文的工单' . PHP_EOL;
    }

    public static function delete(int $id): void
    {
        Ticket::query()->where('id', $id)->delete();
    }

    private static function create(
        User $owner,
        string $title,
        string $type,
        string $status,
        string $commenter_type,
        string $commenter_name,
        string $comment
    ): Ticket {
        return Ticket::query()->create([
            'title' => $title,
            'content' => self::withComment('[]', $commenter_type, $commenter_name, $comment),
            'userid' => $owner->id,
            'datetime' => time(),
            'status' => $status,
            'type' => $type,
        ]);
    }

    private static function closeOneUnanswered(int $id, int $since): bool
    {
        return DB::connection()->transaction(static function () use ($id, $since): bool {
            $ticket = Ticket::findLocked($id);

            // Again under the lock: the user may have written since.
            if ($ticket === null || ! self::isUnanswered($ticket, $since)) {
                return false;
            }

            $ticket->status = self::CLOSED;
            $ticket->save();

            return true;
        }, 3);
    }

    private static function isUnanswered(Ticket $ticket, int $since): bool
    {
        $comments = json_decode($ticket->content, true);
        $last = end($comments);

        return $ticket->status === self::WAITS_FOR_USER && ($last['datetime'] ?? $ticket->datetime) <= $since;
    }

    /**
     * @param int|null $owner_id the user whose ticket it has to be, null for any
     *
     * @throws TicketRefused
     */
    private static function reply(
        int $id,
        ?int $owner_id,
        string $status,
        string $commenter_type,
        string $commenter_name,
        string $comment
    ): Ticket {
        return DB::connection()->transaction(static function () use (
            $id,
            $owner_id,
            $status,
            $commenter_type,
            $commenter_name,
            $comment
        ): Ticket {
            $ticket = Ticket::findLocked($id);

            if ($ticket === null || ($owner_id !== null && $ticket->userid !== $owner_id)) {
                throw new TicketRefused('工单不存在');
            }

            $ticket->content = self::withComment($ticket->content, $commenter_type, $commenter_name, $comment);
            $ticket->status = $status;
            $ticket->save();

            return $ticket;
        }, 3);
    }

    private static function withComment(
        string $content,
        string $commenter_type,
        string $commenter_name,
        string $comment
    ): string {
        $comments = json_decode($content, true);
        $last = end($comments);
        $comments[] = [
            'comment_id' => $last === false ? 0 : $last['comment_id'] + 1,
            'commenter_type' => $commenter_type,
            'commenter_name' => $commenter_name,
            'comment' => $comment,
            'datetime' => time(),
        ];

        return json_encode($comments, JSON_THROW_ON_ERROR);
    }
}

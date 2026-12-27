<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Ann;
use App\Models\Docs;
use App\Models\GiftCard;
use App\Models\Ticket;
use function array_reverse;
use function date;
use function htmlspecialchars;
use function json_encode;
use function min;
use const JSON_THROW_ON_ERROR;

final class Contents
{
    private const LAST_SORT = 255;

    /**
     * @param list<OldText> $notices newest first
     */
    public static function addNotices(array $notices): void
    {
        foreach (array_reverse($notices) as $notice) {
            Ann::query()->create([
                'status' => (int) $notice->is_shown,
                'sort' => 0,
                'date' => date('Y-m-d H:i:s', $notice->at),
                'content' => '<h3>' . htmlspecialchars($notice->title) . '</h3>' . $notice->html,
            ]);
        }
    }

    /**
     * They link to each other by their numbers.
     *
     * @param list<OldText> $articles in their order
     */
    public static function addArticles(array $articles): void
    {
        $rows = [];

        foreach ($articles as $index => $article) {
            $rows[] = [
                'id' => $article->id,
                'status' => (int) $article->is_shown,
                'sort' => min($index, self::LAST_SORT),
                'date' => date('Y-m-d H:i:s', $article->at),
                'title' => $article->title,
                'content' => $article->html,
            ];
        }

        Rows::add(Docs::class, $rows);
    }

    /**
     * @param iterable<OldTicket> $tickets
     * @param array<int, string> $names user id => name
     */
    public static function addTickets(iterable $tickets, array $names): int
    {
        $count = 0;

        foreach ($tickets as $ticket) {
            $comments = [];

            foreach ($ticket->messages as $index => $message) {
                $comments[] = [
                    'comment_id' => $index,
                    'commenter_type' => $message['by_user'] ? 'user' : 'admin',
                    'commenter_name' => $message['by_user'] ? $names[$ticket->user_id] ?? '' : 'Admin',
                    'comment' => $message['text'],
                    'datetime' => $message['at'],
                ];
            }

            Ticket::query()->create([
                'title' => $ticket->title,
                'content' => json_encode($comments, JSON_THROW_ON_ERROR),
                'userid' => $ticket->user_id,
                'datetime' => $ticket->created_at,
                'status' => match (true) {
                    $ticket->is_closed => 'closed',
                    $ticket->waits_for_admin => 'open_wait_admin',
                    default => 'open_wait_user',
                },
                'type' => 'other',
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * @param list<OldGiftCard> $cards
     */
    public static function addGiftCards(array $cards): void
    {
        foreach ($cards as $card) {
            GiftCard::query()->create([
                'card' => $card->code,
                'balance' => $card->balance,
                'create_time' => $card->created_at,
                'status' => 0,
                'use_time' => 0,
                'use_user' => 0,
            ]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\Ticket;
use App\Services\TicketDesk;
use App\Services\TicketRefused;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function array_column;
use function json_decode;
use function max;

final class TicketController extends Base
{
    public function fetch(ServerRequest $request, Response $response): ResponseInterface
    {
        $id = self::input($request, 'id');
        $tickets = Ticket::query()->where('userid', self::user($request)->id);

        if (! Config::obtain('enable_ticket')) {
            throw new TicketRefused('工单系统未启用');
        }

        if ($id === '') {
            $tickets->orderBy('datetime', 'desc');

            return self::answer($response, $tickets->get()->map(self::ticket(...))->all());
        }

        $ticket = $tickets->find((int) $id) ?? throw new TicketRefused('工单不存在');
        $messages = self::messages($ticket);

        // Themes read message, the Xboard SDK reads messages.
        return self::answer($response, self::ticket($ticket) + ['message' => $messages, 'messages' => $messages]);
    }

    public function save(ServerRequest $request, Response $response): ResponseInterface
    {
        TicketDesk::open(
            self::user($request),
            self::input($request, 'subject'),
            'other',
            self::input($request, 'message')
        );

        return self::answer($response);
    }

    public function reply(ServerRequest $request, Response $response): ResponseInterface
    {
        TicketDesk::reply(
            self::user($request),
            (int) self::input($request, 'id'),
            self::input($request, 'message')
        );

        return self::answer($response);
    }

    public function close(ServerRequest $request, Response $response): ResponseInterface
    {
        TicketDesk::close(self::user($request), (int) self::input($request, 'id'));

        return self::answer($response);
    }

    /**
     * @return array<string, mixed>
     */
    private static function ticket(Ticket $ticket): array
    {
        return [
            'id' => (int) $ticket->id,
            'user_id' => (int) $ticket->userid,
            'subject' => $ticket->title,
            'level' => 0,
            'status' => (int) ($ticket->status === 'closed'),
            'reply_status' => (int) ($ticket->status === 'open_wait_user'),
            'created_at' => (int) $ticket->datetime,
            'updated_at' => max((int) $ticket->datetime, ...array_column(self::messages($ticket), 'created_at')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function messages(Ticket $ticket): array
    {
        $messages = [];

        foreach ((array) json_decode($ticket->content, true) as $index => $comment) {
            $time = (int) ($comment['datetime'] ?? $ticket->datetime);
            $messages[] = [
                'id' => $index + 1,
                'ticket_id' => (int) $ticket->id,
                'is_me' => ($comment['commenter_type'] ?? 'user') === 'user',
                'message' => $comment['comment'],
                'created_at' => $time,
                'updated_at' => $time,
            ];
        }

        return $messages;
    }
}

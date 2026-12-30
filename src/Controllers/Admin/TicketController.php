<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Paylist;
use App\Models\Ticket;
use App\Models\User;
use App\Services\LLM;
use App\Services\LLMFailed;
use App\Services\TicketNotice;
use App\Services\TicketRefused;
use App\Services\Tickets;
use App\Services\TicketSupport;
use App\Utils\DataTable;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use function array_keys;
use function json_decode;
use function sprintf;

final class TicketController extends BaseController
{
    private static array $details =
        [
            'field' => [
                'op' => '操作',
                'id' => '工单ID',
                'title' => '主题',
                'status' => '工单状态',
                'type' => '工单类型',
                'userid' => '用户',
                'datetime' => '创建时间',
            ],
        ];

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->assign('types', Ticket::TYPES)
                ->assign('ticket_user', self::input($request, 'user'))
                ->fetch('admin/ticket/index.tpl')
        );
    }

    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $ticket = TicketSupport::open(
                TicketSupport::user(self::input($request, 'user')),
                self::input($request, 'title'),
                $request->getParam('type') === null ? 'other' : self::input($request, 'type'),
                self::input($request, 'comment'),
                self::notice($request)
            );
        } catch (TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return $response->withHeader('HX-Redirect', self::page($ticket));
    }

    public function reply(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            $ticket = TicketSupport::reply((int) $args['id'], self::input($request, 'comment'), self::notice($request));
        } catch (TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return self::showReply($response, $ticket);
    }

    public function llmReply(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $args['id'];
        $ticket = (new Ticket())->where('id', $id)->first();

        if ($ticket === null) {
            return ResponseHelper::error($response, '工单不存在');
        }

        $context = [
            [
                'role' => 'user',
                'content' => $ticket->title,
            ],
        ];

        foreach (json_decode($ticket->content, true) as $comment) {
            $by = $comment['commenter_type'] ?? ($comment['commenter_name'] === 'Admin' ? 'admin' : 'user');
            $context[] = [
                'role' => $by === 'user' ? 'user' : 'assistant',
                'content' => $comment['comment'],
            ];
        }

        try {
            $ticket = TicketSupport::replyAsAssistant($ticket->id, LLM::genTextResponseWithContext($context));
        } catch (LLMFailed|TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return self::showReply($response, $ticket);
    }

    /**
     * 后台查看指定工单
     *
     * @throws Exception
     */
    public function detail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $id = $args['id'];
        $ticket = (new Ticket())->where('id', '=', $id)->first();

        if ($ticket === null) {
            return $response->withRedirect('/admin/ticket');
        }

        $comments = json_decode($ticket->content);

        foreach ($comments as $comment) {
            $comment->datetime = Tools::toDateTime((int) $comment->datetime);
        }

        $ticket_user = (new User())->find($ticket->userid);
        $paid = $ticket_user === null ? 0 : (new Paylist())->where('userid', $ticket_user->id)->where('status', 1)->sum('total');

        return $response->write(
            $this->view()
                ->assign('ticket', $ticket)
                ->assign('comments', $comments)
                ->assign('ticket_user', $ticket_user)
                ->assign('paid', sprintf('%.2F', $paid))
                ->assign('untold', self::input($request, 'untold') === '' ? '' : TicketSupport::UNTOLD)
                ->fetch('admin/ticket/view.tpl')
        );
    }

    /**
     * 后台关闭工单
     */
    public function close(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            Tickets::close((int) $args['id']);
        } catch (TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        return ResponseHelper::success($response, '工单关闭成功');
    }

    /**
     * 后台删除工单
     */
    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        Tickets::delete((int) $args['id']);

        return ResponseHelper::success($response, '工单删除成功');
    }

    /**
     * 后台工单页面 Ajax
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $length = $request->getParam('length');
        $page = $request->getParam('start') / $length + 1;
        $draw = $request->getParam('draw');

        $query = Ticket::query();

        DataTable::applySearch($query, $request, ['id', 'userid'], ['title'], [
            'status' => Ticket::STATUSES,
            'type' => Ticket::TYPES,
        ]);

        DataTable::applyOrder(
            $query,
            $request,
            array_keys(self::$details['field']),
            ['id', 'title', 'status', 'type', 'userid', 'datetime'],
            'id'
        );

        $total = (new Ticket())->count();
        $tickets = $query->paginate($length, '*', '', $page);

        foreach ($tickets as $ticket) {
            $ticket->op = '<button class="btn btn-red" id="delete-ticket" 
            onclick="deleteTicket(' . $ticket->id . ')">删除</button>';

            if ($ticket->status !== 'closed') {
                $ticket->op .= '
                <button class="btn btn-orange" id="close-ticket" 
                onclick="closeTicket(' . $ticket->id . ')">关闭</button>';
            }

            $ticket->op .= '
            <a class="btn btn-primary" href="/admin/ticket/' . $ticket->id . '/view">查看</a>';
            $ticket->status = $ticket->status();
            $ticket->type = $ticket->type();
            $ticket->datetime = Tools::toDateTime((int) $ticket->datetime);
        }

        return $response->withJson([
            'draw' => $draw,
            'recordsTotal' => $total,
            'recordsFiltered' => $tickets->total(),
            'tickets' => $tickets,
        ]);
    }

    private static function page(Ticket $ticket): string
    {
        return '/admin/ticket/' . $ticket->id . '/view' . ($ticket->isUserTold ? '' : '?untold=1');
    }

    private static function showReply(Response $response, Ticket $ticket): ResponseInterface
    {
        return $ticket->isUserTold
            ? $response->withHeader('HX-Refresh', 'true')
            : $response->withHeader('HX-Redirect', self::page($ticket));
    }

    private static function notice(ServerRequest $request): TicketNotice
    {
        return TicketNotice::tryFrom(self::input($request, 'notice')) ?? TicketNotice::Link;
    }
}

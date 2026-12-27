<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Models\Paylist;
use App\Models\Ticket;
use App\Models\User;
use App\Services\LLM;
use App\Services\LLMFailed;
use App\Services\Mail;
use App\Services\Notification;
use App\Services\TicketRefused;
use App\Services\Tickets;
use App\Utils\DataTable;
use App\Utils\ResponseHelper;
use App\Utils\Tools;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function array_keys;
use function error_log;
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
                'userid' => '提交用户',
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
                ->fetch('admin/ticket/index.tpl')
        );
    }

    public function reply(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $comment = $request->getParam('comment') ?? '';

        if ($comment === '') {
            return ResponseHelper::error($response, '请输入评论内容');
        }

        try {
            $ticket = Tickets::replyAsAdmin((int) $args['id'], $this->antiXss->xss_clean($comment));
        } catch (TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        self::tellUser($ticket, '有人');

        return $response->withHeader('HX-Refresh', 'true');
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
            $answer = LLM::genTextResponseWithContext($context);
            $ticket = Tickets::replyAsAssistant($ticket->id, $this->antiXss->xss_clean($answer));
        } catch (LLMFailed|TicketRefused $e) {
            return ResponseHelper::error($response, $e->getMessage());
        }

        self::tellUser($ticket, 'AI助理');

        return $response->withHeader('HX-Refresh', 'true');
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

    private static function tellUser(Ticket $ticket, string $who): void
    {
        $user = (new User())->find($ticket->userid);

        // The tickets of a deleted user stay.
        if ($user === null) {
            return;
        }

        try {
            Notification::notifyUser(
                $user,
                Config::obtain('appName') . '-工单被回复',
                '你好，' . $who . '回复了<a href="' . Mail::siteUrl() . '/user/ticket/' . $ticket->id . '/view">工单</a>，请你查看。'
            );
        } catch (TelegramSDKException|GuzzleException|ClientExceptionInterface $e) {
            error_log($e->getMessage());
        }
    }
}

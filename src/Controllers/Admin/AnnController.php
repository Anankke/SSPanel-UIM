<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\Ann;
use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\User;
use App\Services\AnnContent;
use App\Services\DB;
use App\Services\IM\Base;
use App\Services\NoticeLink;
use App\Services\Notification;
use App\Utils\Tools;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function in_array;
use function ini_set;
use function strip_tags;
use function time;

final class AnnController extends BaseController
{
    private const array SORT = ['sort' => ['排序', 0, 255]];

    private static array $details =
        [
            'field' => [
                'op' => '操作',
                'id' => 'ID',
                'status' => '状态',
                'sort' => '排序',
                'date' => '日期',
                'content' => '内容（节选）',
            ],
        ];

    private static array $update_field = [
        'status',
        'sort',
    ];

    /**
     * 后台公告页面
     *
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('details', self::$details)
                ->fetch('admin/announcement/index.tpl')
        );
    }

    /**
     * 后台公告创建页面
     *
     * @throws Exception
     */
    public function create(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('update_field', self::$update_field)
                ->fetch('admin/announcement/create.tpl')
        );
    }

    /**
     * 后台添加公告
     */
    public function add(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $status = (int) $request->getParam('status');
        $sort = (int) $request->getParam('sort');
        $email_notify_class = (int) $request->getParam('email_notify_class');
        $email_notify = $status !== 0 && $request->getParam('email_notify') === 'true' ? 1 : 0;
        $content = $request->getParam('content');
        $problem = Tools::numberProblem([
            'sort' => $request->getParam('sort') ?: 0,
            'email_notify_class' => $request->getParam('email_notify_class') ?: 0,
        ], self::SORT + ['email_notify_class' => ['邮件通知的用户等级', -32768, 32767]]);

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        $text = AnnContent::forMail((string) $content);
        $problem = self::contentProblem($text);

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        $ann = new Ann();
        $ann->status = in_array($status, [0, 1, 2]) ? $status : 1;
        $ann->sort = $sort;
        $ann->date = Tools::toDateTime(time());
        $ann->content = $content;

        // The query log would keep the text of every mail.
        DB::connection()->disableQueryLog();

        if ($email_notify) {
            ini_set('max_execution_time', '0');
        }

        $is_saved = DB::connection()->transaction(static function () use ($ann, $email_notify, $email_notify_class, $text): bool {
            if (! $ann->save()) {
                return false;
            }

            if ($email_notify) {
                $subject = Config::obtain('appName') . ' - 新公告发布';
                $mail = ['text' => $text, ...NoticeLink::to('/user/announcement', '查看公告')->forMail()];
                User::query()->where('class', '>=', $email_notify_class)
                    ->where('account_standing', 'active')
                    ->chunkById(400, static function (Collection $users) use ($subject, $mail): void {
                        EmailQueue::addForAll($users, $subject, 'warn.tpl', $mail);
                    });
            }

            return true;
        });

        if (! $is_saved) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '公告保存失败',
            ]);
        }

        if ($ann->status !== 0 && Config::obtain('im_bot_group_notify_ann_create')) {
            try {
                self::tellGroup('<p>新公告：</p>' . $content);
            } catch (TelegramSDKException | GuzzleException) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => $email_notify === 1 ? '公告添加成功，邮件发送成功，IM Bot 发送失败' : '公告添加成功，IM Bot 发送失败',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $email_notify === 1 ? '公告添加成功，邮件发送成功' : '公告添加成功',
        ]);
    }

    /**
     * 后台编辑公告页面
     *
     * @throws Exception
     */
    public function edit(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $ann = (new Ann())->find($args['id']);

        if ($ann === null) {
            return $response->withRedirect('/admin/announcement');
        }

        return $response->write(
            $this->view()
                ->assign('ann', $ann)
                ->assign('update_field', self::$update_field)
                ->fetch('admin/announcement/edit.tpl')
        );
    }

    /**
     * 后台编辑公告提交
     */
    public function update(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $status = (int) $request->getParam('status');
        $sort = (int) $request->getParam('sort');
        $content = $request->getParam('content');
        $problem = Tools::numberProblem(['sort' => $request->getParam('sort') ?: 0], self::SORT);

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        $problem = self::contentProblem(AnnContent::forMail((string) $content));

        if ($problem !== null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $problem,
            ]);
        }

        $ann = (new Ann())->find($args['id']);

        if ($ann === null) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '公告不存在',
            ]);
        }

        $ann->status = in_array($status, [0, 1, 2]) ? $status : 1;
        $ann->sort = $sort;
        $ann->content = $content;
        $ann->date = Tools::toDateTime(time());

        if (! $ann->save()) {
            return $response->withJson([
                'ret' => 0,
                'msg' => '公告更新失败',
            ]);
        }

        if ($ann->status !== 0 && Config::obtain('im_bot_group_notify_ann_update')) {
            try {
                self::tellGroup('<p>公告更新：</p>' . $content);
            } catch (TelegramSDKException | GuzzleException) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '公告更新成功，IM Bot 发送失败',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '公告更新成功',
        ]);
    }

    /**
     * 后台删除公告
     */
    public function delete(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        if ((new Ann())->findOrFail($args['id'])->delete()) {
            return $response->withJson([
                'ret' => 1,
                'msg' => '删除成功',
            ]);
        }

        return $response->withJson([
            'ret' => 0,
            'msg' => '删除失败',
        ]);
    }

    /**
     * 后台公告页面 AJAX
     */
    public function ajax(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $anns = (new Ann())->orderBy('id')->get();

        foreach ($anns as $ann) {
            $ann->op = '<button class="btn btn-red" id="delete-announcement-' . $ann->id . '" 
            onclick="deleteAnn(' . $ann->id . ')">删除</button>
            <a class="btn btn-primary" href="/admin/announcement/' . $ann->id . '/edit">编辑</a>';
            $ann->status = $ann->status();
            $ann_content = strip_tags($ann->content);
            $ann->content = mb_strlen($ann_content, 'UTF-8') > 40 ? mb_substr($ann_content, 0, 40, 'UTF-8') . '...' : $ann_content;
        }

        return $response->withJson([
            'anns' => $anns,
        ]);
    }

    private static function contentProblem(string $text): ?string
    {
        if ($text === '') {
            return '内容不能为空';
        }

        // The daily mail has the announcement in it too.
        return EmailQueue::statementBytes(['text' => $text]) <= DB::statementLimit()
            ? null
            : '内容太大，没有保存。请缩小图片，或换成图片链接';
    }

    private static function tellGroup(string $html): void
    {
        Notification::notifyUserGroupHtml($html, NoticeLink::to('/user/announcement', '查看全文')->forChat(Base::CUT));
    }
}

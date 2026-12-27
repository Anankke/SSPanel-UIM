<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Setting;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Mail;
use App\Services\Mail\MailException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use function array_filter;
use function array_intersect_key;
use function is_string;
use function time;

final class EmailController extends BaseController
{
    private array $update_field;
    private array $settings;

    public function __construct()
    {
        parent::__construct();
        $this->update_field = Config::getItemListByClass('email');
        $this->settings = Config::getClass('email');
    }

    /**
     * @throws Exception
     */
    public function index(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        return $response->write(
            $this->view()
                ->assign('update_field', $this->update_field)
                ->assign('settings', $this->settings)
                ->fetch('admin/setting/email.tpl')
        );
    }

    public function save(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        foreach ($this->update_field as $item) {
            if (! Config::set($item, $request->getParam($item))) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '保存 ' . $item . ' 时出错',
                ]);
            }
        }

        // The mails that failed before are tried again in the next round, not when their time comes.
        Config::set('mail_settings_changed_at', time());

        return $response->withJson([
            'ret' => 1,
            'msg' => '保存成功',
        ]);
    }

    public function testEmail(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $filled = array_filter(
            array_intersect_key($request->getParams(), $this->settings),
            is_string(...)
        );

        return $response->withJson(Config::using($filled, fn (): array => $this->sendTest($request->getParam('recipient'))));
    }

    private function sendTest(mixed $to): array
    {
        if (Mail::isOff()) {
            return [
                'ret' => 0,
                'msg' => '没有选择邮件服务，请选好再测试',
            ];
        }

        try {
            Mail::send(
                $to,
                '测试邮件',
                'test.tpl',
                channel: 'admin',
                counted: Config::getClass('email') === $this->settings
            );
        } catch (MailException $e) {
            return [
                'ret' => 0,
                'msg' => '测试邮件发送失败 ' . $e->getMessage(),
            ];
        }

        return [
            'ret' => 1,
            'msg' => '测试邮件发送成功',
        ];
    }
}

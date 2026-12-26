<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Setting;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Bot\Telegram\HttpClient;
use App\Services\I18n;
use App\Services\IM\Discord;
use App\Services\IM\Slack;
use App\Services\IM\Telegram;
use App\Utils\Tools;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Smarty\Exception;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function explode;
use function filter_var;
use function trim;
use const FILTER_VALIDATE_INT;

final class ImController extends BaseController
{
    private static string $success_msg = '测试信息发送成功';
    private static string $err_msg = '测试信息发送失败';
    private array $update_field;
    private array $settings;

    public function __construct()
    {
        parent::__construct();
        $this->update_field = Config::getItemListByClass('im');
        $this->settings = Config::getClass('im');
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
                ->fetch('admin/setting/im.tpl')
        );
    }

    public function save(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $group_ids = [];

        foreach (explode(',', (string) $request->getParam('group_id_allowed_to_join')) as $group_id) {
            $group_id = trim($group_id);

            if ($group_id === '') {
                continue;
            }

            if (filter_var($group_id, FILTER_VALIDATE_INT) === false) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '允许加入的群组 ID 必须是整数：' . $group_id,
                ]);
            }

            $group_ids[] = (int) $group_id;
        }

        foreach ($this->update_field as $item) {
            $value = $item === 'group_id_allowed_to_join' ? $group_ids : $request->getParam($item);

            if (! Config::set($item, $value)) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '保存 ' . $item . ' 时出错',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => '保存成功',
        ]);
    }

    public function resetWebhookToken(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $type = $args['type'];

        if ($type === 'telegram') {
            Config::set('telegram_webhook_token', Tools::genRandomChar(32));

            return $response->withJson([
                'ret' => 1,
                'msg' => 'Successfully reset webhook token',
                'data' => [
                    'telegram_webhook_token' => Config::obtain('telegram_webhook_token'),
                ],
            ]);
        }

        return $response->withJson([
            'ret' => 0,
            'msg' => 'Unknown webhook type',
        ]);
    }

    public function setWebhook(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $type = $args['type'];

        if ($type === 'telegram') {
            $webhook_token = Config::obtain('telegram_webhook_token');

            if (! is_string($webhook_token) || $webhook_token === '') {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => 'Please reset the Telegram webhook token first',
                ]);
            }

            try {
                $telegram = new Api($request->getParam('bot_token'), false, new HttpClient());
                $telegram->removeWebhook();
                $telegram->setWebhook([
                    'url' => Tools::callbackUrl('/callback/telegram'),
                    'secret_token' => $webhook_token,
                ]);

                return $response->withJson([
                    'ret' => 1,
                    'msg' => 'Successfully set telegram bot @' . $telegram->getMe()->getUsername(),
                ]);
            } catch (TelegramSDKException) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => 'Failed to set telegram bot',
                ]);
            }
        }

        return $response->withJson([
            'ret' => 0,
            'msg' => 'Unknown webhook type',
        ]);
    }

    public function testTelegram(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            (new Telegram())->send(
                (int) $request->getParam('telegram_chat_id'),
                I18n::trans('bot.test_message', Config::obtain('locale')),
            );
        } catch (TelegramSDKException|\Exception $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $this::$err_msg . ' ' . $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $this::$success_msg,
        ]);
    }

    public function testDiscord(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            (new Discord())->send(
                (string) $request->getParam('discord_channel_id'),
                I18n::trans('bot.test_message', Config::obtain('locale')),
            );
        } catch (GuzzleException|\Exception $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $this::$err_msg . ' ' . $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $this::$success_msg,
        ]);
    }

    public function testSlack(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        try {
            (new Slack())->send(
                (string) $request->getParam('slack_channel_id'),
                I18n::trans('bot.test_message', Config::obtain('locale')),
            );
        } catch (GuzzleException|\Exception $e) {
            return $response->withJson([
                'ret' => 0,
                'msg' => $this::$err_msg . ' ' . $e->getMessage(),
            ]);
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $this::$success_msg,
        ]);
    }
}

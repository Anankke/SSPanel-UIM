<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Setting;

use App\Controllers\BaseController;
use App\Models\Config;
use App\Services\Bot\Telegram\Webhook;
use App\Services\Cache;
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
use Telegram\Bot\Exceptions\TelegramSDKException;
use function explode;
use function filter_var;
use function in_array;
use function json_decode;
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
                ->assign('telegram_group', json_decode((string) (new Cache())->initRedis()->get('telegram_group'), true))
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

        $telegram_token = trim((string) $request->getParam('telegram_token'));
        $is_new_bot = $telegram_token !== Config::obtain('telegram_token');

        foreach ($this->update_field as $item) {
            // Set by the panel, perhaps after the page was opened
            if (in_array($item, ['telegram_bot', 'telegram_webhook_token'], true)) {
                continue;
            }

            $value = match ($item) {
                'group_id_allowed_to_join' => $group_ids,
                'telegram_token' => $telegram_token,
                default => $request->getParam($item),
            };

            if (! Config::set($item, $value)) {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '保存 ' . $item . ' 时出错',
                ]);
            }
        }

        $msg = '保存成功';

        if ($is_new_bot && $telegram_token !== '') {
            $error = Webhook::connect();
            $msg .= $error === ''
                ? '，Telegram 机器人已接到本站；别的程序再用 getUpdates 收它的消息会收不到'
                : '，但 Telegram 机器人没有接好：' . $error;
        }

        return $response->withJson([
            'ret' => 1,
            'msg' => $msg,
            'data' => self::telegramFields(),
        ]);
    }

    public function resetWebhookToken(ServerRequest $request, Response $response, array $args): ResponseInterface
    {
        $type = $args['type'];

        if ($type === 'telegram') {
            $error = '';

            if (Config::obtain('telegram_token') === '') {
                Config::set('telegram_webhook_token', Tools::genRandomChar(32));
            } else {
                $error = Webhook::connect(new_secret: true);
            }

            return $response->withJson([
                'ret' => $error === '' ? 1 : 0,
                'msg' => $error === '' ? 'Webhook Token 已重置' : 'Webhook Token 没有重置：' . $error,
                'data' => self::telegramFields(),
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
            $telegram_token = trim((string) $request->getParam('bot_token'));

            if ($telegram_token === '') {
                return $response->withJson([
                    'ret' => 0,
                    'msg' => '请先填写 Bot Token',
                ]);
            }

            Config::set('telegram_token', $telegram_token);
            $error = Webhook::connect(true);

            return $response->withJson([
                'ret' => $error === '' ? 1 : 0,
                'msg' => $error === '' ? '已接到本站：@' . Config::obtain('telegram_bot') : $error,
                'data' => self::telegramFields(),
            ]);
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
                (string) $request->getParam('telegram_chat_id'),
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

    /**
     * @return array<string, mixed>
     */
    private static function telegramFields(): array
    {
        return [
            'telegram_token' => Config::obtain('telegram_token'),
            'telegram_webhook_token' => Config::obtain('telegram_webhook_token'),
            'telegram_bot' => Config::obtain('telegram_bot'),
        ];
    }
}

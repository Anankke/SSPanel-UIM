<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Services\Node\NodeService;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function file_get_contents;
use function htmlspecialchars;
use function json_decode;
use function str_replace;
use const PHP_EOL;

final class Detect
{
    /**
     * @throws TelegramSDKException
     */
    public static function gfw(): void
    {
        $nodes = NodeService::shownNodes()
            ->where('ipv4', '!=', '127.0.0.1')->where('online', 1)->get();

        foreach ($nodes as $node) {
            $api_url = str_replace(
                ['{ip}', '{port}'],
                [$node->ipv4, Config::obtain('detect_gfw_port')],
                Config::obtain('detect_gfw_url')
            );

            $json_tcping = json_decode(file_get_contents($api_url), true);
            $result_tcping = $json_tcping['status'] === 'true';

            if ($result_tcping && ! $node->gfw_block) {
                continue;
            }

            if (! $result_tcping && ! $node->gfw_block) {
                //被墙了
                echo '检测到节点 #' . $node->id . ' 被 GFW 封锁' . PHP_EOL;
                echo 'Send gfw mail to admin' . PHP_EOL;

                try {
                    Notification::notifyAdmin(
                        Config::obtain('appName') . '-系统警告',
                        '管理员你好，系统发现节点 ' . htmlspecialchars($node->name) . ' 被墙了。',
                        link: NoticeLink::to('/admin/node/' . $node->id . '/edit', '查看节点')
                    );
                } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                    echo $e->getMessage() . PHP_EOL;
                }

                if (Config::obtain('im_bot_group_notify_node_gfwed')) {
                    try {
                        Notification::notifyUserGroup(
                            str_replace(
                                '%node_name%',
                                $node->name,
                                I18n::trans('bot.node_gfwed', Config::obtain('locale'))
                            ),
                        );
                    } catch (TelegramSDKException | GuzzleException $e) {
                        echo $e->getMessage() . PHP_EOL;
                    }
                }

                $node->gfw_block = true;
                $node->save();

                continue;
            }

            if ($result_tcping && $node->gfw_block) {
                echo '检测到节点 #' . $node->id . ' 被 GFW 解除封锁' . PHP_EOL;
                echo 'Send gfw mail to admin' . PHP_EOL;

                try {
                    Notification::notifyAdmin(
                        Config::obtain('appName') . '-系统提示',
                        '管理员你好，系统发现节点 ' . htmlspecialchars($node->name) . ' 溜出墙了。',
                        link: NoticeLink::to('/admin/node/' . $node->id . '/edit', '查看节点')
                    );
                } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                    echo $e->getMessage() . PHP_EOL;
                }

                if (Config::obtain('im_bot_group_notify_node_ungfwed')) {
                    try {
                        Notification::notifyUserGroup(
                            str_replace(
                                '%node_name%',
                                $node->name,
                                I18n::trans('bot.node_ungfwed', Config::obtain('locale'))
                            ),
                        );
                    } catch (TelegramSDKException | GuzzleException $e) {
                        echo $e->getMessage() . PHP_EOL;
                    }
                }

                $node->gfw_block = false;
                $node->save();
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Bot\Telegram;

use App\Models\Config;
use App\Utils\Tools;
use JsonException;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramResponseException;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function explode;
use function filter_var;
use function in_array;
use function is_string;
use function parse_url;
use function str_starts_with;
use const FILTER_VALIDATE_URL;
use const PHP_URL_HOST;

/**
 * Makes Telegram send what the bot receives to this panel. What is wrong comes back as a sentence for the admin, '' if nothing is.
 */
final class Webhook
{
    private const PATH = '/callback/telegram';
    private const STATE = 'telegram_webhook';

    /**
     * For a new token, or because the admin asks for it
     *
     * @param bool $take_over even if the bot sends to another program
     */
    public static function connect(bool $take_over = false, bool $new_secret = false): string
    {
        return self::attempt(static function (Api $bot, string $address) use ($take_over, $new_secret): string {
            if (! $take_over && ! in_array($address, ['', self::url()], true)) {
                return $address;
            }

            return self::set($bot, $new_secret ? '' : self::setting('telegram_webhook_token'));
        });
    }

    /**
     * Whether adopt() has yet to look at the bot of a site that comes from an earlier version
     */
    public static function isUnknown(): bool
    {
        return self::setting('telegram_token') !== '' && Config::obtain(self::STATE) === [];
    }

    /**
     * Once after the upgrade: connects a bot that sends to nobody and leaves any other as it is, also one that an earlier
     * release has connected, which that release needs after a rollback.
     */
    public static function adopt(): void
    {
        self::remember('', '还没有查清机器人接在哪里，请到「设置 → IM」点「Set Webhook」');

        // Not in the table until importSetting has run, and each try interrupts a program that polls
        if (self::isUnknown()) {
            return;
        }

        self::attempt(static function (Api $bot, string $address): string {
            if ($address !== '') {
                return $address;
            }

            // Telegram answers 409 if another program waits for the messages. Without an offset none of them is lost to it.
            $bot->getUpdates(['timeout' => 10, 'limit' => 1], false);

            return self::set($bot, self::setting('telegram_webhook_token'));
        });
    }

    public static function problem(): string
    {
        if (self::isUnknown()) {
            return '还没有接好，下一轮定时任务会检查';
        }

        $state = (array) Config::obtain(self::STATE);

        return self::describe((string) ($state['address'] ?? ''), (string) ($state['error'] ?? ''));
    }

    private static function describe(string $address, string $error): string
    {
        if ($error !== '' || $address === self::url()) {
            return $error;
        }

        $host = parse_url($address, PHP_URL_HOST) ?: $address;

        return "机器人现在接在 {$host} 上，不是本站的回调地址 " . self::url() . '；要接过来，请到「设置 → IM」点「Set Webhook」';
    }

    /**
     * @param callable(Api, string): string $connect gets the address the bot sends to and returns the one it sends to from now on
     */
    private static function attempt(callable $connect): string
    {
        $address = '';
        $error = '';

        try {
            $bot = new Api(self::setting('telegram_token'), false, new HttpClient());
            $bot->setConnectTimeOut(5)->setTimeOut(20);
            Config::set('telegram_bot', (string) $bot->getMe()->username);
            // An earlier release may have put a query behind it.
            $address = explode('?', (string) $bot->getWebhookInfo()->url)[0];
            $address = $connect($bot, $address);
        } catch (TelegramResponseException $e) {
            $error = match ($e->getCode()) {
                401, 404 => 'Telegram 不认这个 Bot Token，请到 @BotFather 复制完整的口令，填好再保存',
                409 => '有别的程序在用 getUpdates 收这个机器人的消息，没有改动；要改由本站收，请到「设置 → IM」点「Set Webhook」，那个程序就收不到了',
                400 => 'Telegram 不收回调地址 ' . self::url() . "（{$e->getMessage()}），请确认域名已经解析，端口是 443、80、88 或 8443，再点「Set Webhook」",
                default => "Telegram 出错（{$e->getMessage()}），请过一会儿到「设置 → IM」点「Set Webhook」",
            };
        } catch (TelegramSDKException|JsonException) {
            $error = '服务器连不上 api.telegram.org，请检查服务器的网络，再到「设置 → IM」点「Set Webhook」';
        }

        if ($error === '' && ! self::isValid(self::url())) {
            $error = '回调地址 ' . self::url() . ' 不是 https:// 开头的有效网址，Telegram 不收；请改 .config.php 里的 baseUrl，单独填了 callbackUrl 的改 callbackUrl，再点「Set Webhook」';
        }

        self::remember($address, $error);

        return self::describe($address, $error);
    }

    /**
     * @throws TelegramSDKException
     */
    private static function set(Api $bot, string $secret): string
    {
        $url = self::url();

        if (! self::isValid($url)) {
            return '';
        }

        $secret = $secret === '' ? (string) Tools::genRandomChar(32) : $secret;
        // Without allowed_updates Telegram keeps to those another program has asked for.
        $bot->setWebhook(['url' => $url, 'secret_token' => $secret, 'allowed_updates' => []]);
        // Not before: users are offered to bind Telegram as soon as there is a secret.
        Config::set('telegram_webhook_token', $secret);

        return $url;
    }

    private static function url(): string
    {
        return Tools::callbackUrl(self::PATH);
    }

    private static function isValid(string $url): bool
    {
        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function setting(string $item): string
    {
        $value = Config::obtain($item);

        return is_string($value) ? $value : '';
    }

    private static function remember(string $address, string $error): void
    {
        Config::set(self::STATE, ['address' => $address, 'error' => $error]);
    }
}

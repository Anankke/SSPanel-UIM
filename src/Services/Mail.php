<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Services\Mail\AlibabaCloud;
use App\Services\Mail\Mailchimp;
use App\Services\Mail\MailException;
use App\Services\Mail\Mailgun;
use App\Services\Mail\Mailkube;
use App\Services\Mail\NullMail;
use App\Services\Mail\Postal;
use App\Services\Mail\Postmark;
use App\Services\Mail\Resend;
use App\Services\Mail\SendGrid;
use App\Services\Mail\Ses;
use App\Services\Mail\Smtp;
use App\Services\SysLog\DBHandler;
use Monolog\Logger;
use Smarty\Exception;
use Smarty\Smarty;
use Throwable;
use function array_filter;
use function array_values;
use function base64_decode;
use function error_log;
use function htmlspecialchars;
use function mb_scrub;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_replace;
use const ARRAY_FILTER_USE_BOTH;

/*
 * Mail Service
 */
final class Mail
{
    public static function getClient(): AlibabaCloud|Mailchimp|Mailgun|Mailkube|NullMail|Postal|Postmark|Resend|SendGrid|Ses|Smtp
    {
        return match (Config::obtain('email_driver')) {
            'alibabacloud' => new AlibabaCloud(),
            'mailchimp' => new Mailchimp(),
            'mailgun' => new Mailgun(),
            'mailkube' => new Mailkube(),
            'postal' => new Postal(),
            'resend' => new Resend(),
            'sendgrid' => new SendGrid(),
            'ses' => new Ses(),
            'smtp' => new Smtp(),
            'postmark' => new Postmark(),
            default => new NullMail(),
        };
    }

    public static function isOff(): bool
    {
        return Config::obtain('email_driver') === 'none';
    }

    public static function siteUrl(): string
    {
        $own = $_ENV['mailUrl'] ?? '';

        return $own === '' ? $_ENV['baseUrl'] : $own;
    }

    /**
     * @throws Exception
     */
    public static function genHtml($template, $ary): false|string
    {
        $smarty = new Smarty();
        $smarty->setTemplateDir(BASE_PATH . '/resources/email/');
        $smarty->setCompileDir(BASE_PATH . '/storage/framework/smarty/compile/');
        $smarty->setCacheDir(BASE_PATH . '/storage/framework/smarty/cache/');
        $smarty->assign('config', ['baseUrl' => self::siteUrl()] + View::getConfig());

        $values = (array) $ary + ['link_url' => '', 'link_label' => ''];

        foreach ($values as $key => $value) {
            $smarty->assign($key, $value);
        }

        $html = $smarty->fetch($template);
        $url = htmlspecialchars($values['link_url']);

        if ($url !== '' && ! str_contains($html, 'href="' . $url . '"')) {
            $link = '<a href="' . $url . '" target="_blank">' . htmlspecialchars($values['link_label']) . '</a><br>' . $url;
            $smarty->assign('text', ($values['text'] ?? '') . '<br><br>' . $link);
            $html = $smarty->fetch($template);
        }

        return $html;
    }

    /**
     * Failures go to the system log under $channel, or nowhere with null. What was sent with settings that
     * are not saved is not $counted, as it says nothing about the mail of the site.
     *
     * @throws MailException
     */
    public static function send($to, $subject, $template, $array = [], ?string $channel = 'user', bool $counted = true): void
    {
        try {
            $body = self::genHtml($template, $array);

            self::getClient()->send($to, $subject, $body);

            if ($counted) {
                Health::mailSent();
            }
        } catch (Throwable $e) {
            $reason = self::redact($e->getMessage());

            if ($counted) {
                Health::mailFailed();
            }

            if ($channel !== null) {
                self::log($channel, "邮件发送失败 ({$template}) {$to}: {$reason}");
            }

            throw new MailException($reason, 0, $e);
        }
    }

    public static function log(string $channel, string $message): void
    {
        try {
            $logger = new Logger($channel);
            $logger->pushHandler(new DBHandler());
            $logger->notice(mb_substr($message, 0, 1024));
        } catch (Throwable) {
            error_log($message);
        }
    }

    private static function redact(string $message): string
    {
        $secrets = array_values(array_filter(
            Config::getClass('email'),
            static fn ($value, $item): bool => $value !== '' && preg_match('/_(key|key_id|secret|password)$/', $item) === 1,
            ARRAY_FILTER_USE_BOTH
        ));
        $message = str_replace($secrets, '***', mb_scrub($message));
        // AlibabaCloud sends the mail, reset link included, in the URL that its errors quote.
        $message = preg_replace('/\bHtmlBody=[^&\s]*/', 'HtmlBody=***', $message);

        return preg_replace_callback(
            '~[A-Za-z0-9+/]{4,}={0,2}~',
            static function (array $match) use ($secrets): string {
                $decoded = base64_decode($match[0]);

                return str_replace($secrets, '', $decoded) === $decoded ? $match[0] : '***';
            },
            $message
        );
    }
}

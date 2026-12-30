<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Services\SiteImage;
use App\Services\Withdrawals;
use Psr\Http\Message\ResponseInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use function str_starts_with;

final class ConfigController extends Base
{
    public function guest(ServerRequest $request, Response $response): ResponseInterface
    {
        $logo = SiteImage::logo();

        return self::answer($response, [
            'tos_url' => $_ENV['baseUrl'] . '/tos',
            'is_email_verify' => (int) Config::obtain('reg_email_verify'),
            'is_invite_force' => (int) (Config::obtain('reg_mode') === 'invite'),
            'email_whitelist_suffix' => Config::obtain('mail_filter') === 1 ? Config::obtain('mail_filter_list') : 0,
            'is_captcha' => 0,
            'is_recaptcha' => 0,
            'recaptcha_site_key' => null,
            'app_name' => Config::obtain('appName'),
            'app_description' => null,
            'app_url' => $_ENV['baseUrl'],
            'logo' => match (true) {
                $logo === '' => null,
                str_starts_with($logo, '/') => $_ENV['baseUrl'] . $logo,
                default => $logo,
            },
        ]);
    }

    public function member(ServerRequest $request, Response $response): ResponseInterface
    {
        return self::answer($response, [
            'is_telegram' => 0,
            'telegram_discuss_link' => null,
            'stripe_pk' => null,
            'withdraw_methods' => Withdrawals::methods(),
            'withdraw_close' => (int) (Withdrawals::minimum() === 0),
            'currency' => 'CNY',
            'currency_symbol' => '¥',
            'commission_distribution_enable' => 0,
            'commission_distribution_l1' => null,
            'commission_distribution_l2' => null,
            'commission_distribution_l3' => null,
        ]);
    }

    public function missing(): never
    {
        throw new RequestRefused('面板没有这个接口', 404);
    }
}

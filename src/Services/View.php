<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use Illuminate\Database\DatabaseManager;
use Smarty\Smarty;
use function json_encode;
use const BASE_PATH;

final class View
{
    public static DatabaseManager $connection;
    public static float $beginTime;

    public static function getSmarty(): Smarty
    {
        $user = Auth::getUser();
        $smarty = new ThemedSmarty(self::getTheme($user));
        $smarty->escape_html = true;
        $smarty->registerPlugin(
            'modifier',
            'js',
            static fn ($value): string => (string) json_encode(
                $value,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            )
        );
        $smarty->registerFilter('output', AssetVersion::addTo(...));

        $smarty->setCompileDir(BASE_PATH . '/storage/framework/smarty/compile/'); //设置生成文件存放目录
        $smarty->setCacheDir(BASE_PATH . '/storage/framework/smarty/cache/'); //设置缓存文件存放目录
        // add config
        $smarty->assign('config', self::getConfig());
        $smarty->assign('public_setting', Config::getPublicConfig());
        $smarty->assign('user', $user);

        return $smarty;
    }

    public static function getTheme($user): string
    {
        if ($user->isLogin && ThemedSmarty::hasTheme($user->theme)) {
            return $user->theme;
        }

        return Config::obtain('theme');
    }

    public static function getConfig(): array
    {
        return [
            'appName' => Config::obtain('appName'),
            'logo' => SiteImage::logo(),
            'icon' => SiteImage::icon(),
            'baseUrl' => $_ENV['baseUrl'],
            'jump_delay' => Config::obtain('jump_delay'),
            'enable_kill' => Config::obtain('enable_kill'),
            'enable_change_email' => Config::obtain('enable_change_email'),
            'enable_r2_client_download' => Config::obtain('enable_r2_client_download'),
            'jsdelivr_url' => Config::obtain('jsdelivr_url'),
            'enable_telemetry' => $_ENV['enable_telemetry'] ?? true,
            // site default language
            'locale' => Config::obtain('locale'),
        ];
    }
}

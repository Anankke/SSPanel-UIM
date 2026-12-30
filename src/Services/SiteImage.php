<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use function preg_match;

final class SiteImage
{
    public const string CORE_ICON = '/images/favicon.ico';

    public static function isAddress(string $value): bool
    {
        return preg_match('~^(?:https?://[^\s/]|/(?!/))\S*$~Di', $value) === 1;
    }

    public static function logo(): string
    {
        return AssetVersion::address((string) Config::obtain('site_logo'));
    }

    public static function icon(): string
    {
        return AssetVersion::address((string) Config::obtain('site_icon') ?: self::CORE_ICON);
    }
}

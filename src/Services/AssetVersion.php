<?php

declare(strict_types=1);

namespace App\Services;

use function hash_file;
use function is_file;
use function preg_replace_callback;
use const BASE_PATH;

/**
 * Stylesheets, scripts and images under public/ get an address that changes with their content, so browsers may keep them.
 */
final class AssetVersion
{
    public static function of(string $file): string
    {
        return (string) hash_file('xxh32', $file);
    }

    public static function addTo(string $html): string
    {
        return preg_replace_callback(
            '~(["\'])(/(?!/)[^"\'?#\s]+\.(?:css|m?js|png|jpe?g|gif|svg|webp|avif|ico))\1~',
            static function (array $match): string {
                [$address, $quote, $path] = $match;
                $file = BASE_PATH . '/public' . $path;

                return is_file($file) ? $quote . $path . '?v=' . self::of($file) . $quote : $address;
            },
            $html
        ) ?? $html;
    }
}

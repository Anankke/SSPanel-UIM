<?php

declare(strict_types=1);

namespace App\Services;

use Smarty\Smarty;
use function is_dir;
use function is_file;
use function preg_match;
use const BASE_PATH;

/**
 * A page missing from the theme is rendered as a whole by the fallback theme, header and footer included.
 */
final class ThemedSmarty extends Smarty
{
    private const string FALLBACK = 'tabler';

    public function __construct(private readonly string $theme)
    {
        parent::__construct();
    }

    public static function hasTheme(string $theme): bool
    {
        return preg_match('/^[\w-]+$/D', $theme) === 1 &&
            (is_dir(BASE_PATH . '/resources/views/' . $theme) || is_dir(BASE_PATH . '/local/views/' . $theme));
    }

    /**
     * @return array<string>
     */
    public static function getTemplateDirs(string $theme, string $page): array
    {
        $dirs = self::getThemeDirs($theme);

        foreach ($dirs as $dir) {
            if (is_file($dir . $page)) {
                return $dirs;
            }
        }

        return self::getThemeDirs(self::FALLBACK);
    }

    public function fetch($template = null, $cache_id = null, $compile_id = null)
    {
        $this->setTemplateDir(self::getTemplateDirs($this->theme, $template));

        return parent::fetch($template, $cache_id, $compile_id);
    }

    /**
     * @return array<string>
     */
    private static function getThemeDirs(string $theme): array
    {
        return [
            BASE_PATH . '/local/views/' . $theme . '/',
            BASE_PATH . '/resources/views/' . $theme . '/',
            BASE_PATH . '/resources/views.shared/',
        ];
    }
}

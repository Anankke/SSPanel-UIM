<?php

declare(strict_types=1);

namespace App\Services\Import;

use PhpToken;
use function array_filter;
use function array_keys;
use function chmod;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function getenv;
use function implode;
use function is_writable;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function substr_replace;
use function var_export;
use const ARRAY_FILTER_USE_BOTH;
use const BASE_PATH;
use const PHP_EOL;

/**
 * Has this site answer the back ends and subscription links of the old one: the settings for that are in .config.php.
 */
final readonly class ConfigFile
{
    private const KEY = 'muKey';
    private const KEY_IN_DOCKER = 'SSPANEL_MU_KEY';
    private const WHERE_THE_KEY_IS = '旧站的 server_token（V2Board 在 config/v2board.php 里，Xboard 在后台叫「通讯密钥」）';

    public function __construct(private string $root = BASE_PATH)
    {
    }

    /**
     * @param array<string, string> $addresses webAPIUrl and subUrl
     *
     * @return list<string> what the administrator has to know
     */
    public function adopt(string $server_token, array $addresses): array
    {
        $notes = [];
        $settings = [self::KEY => $server_token, ...$addresses];

        if ($server_token !== '' && $server_token !== $_ENV[self::KEY] && self::isSetByDocker()) {
            $notes[] = '节点密钥要你来改：把 .env 里 ' . self::KEY_IN_DOCKER . ' 那一行改成' . self::WHERE_THE_KEY_IS . '，再执行 docker compose up -d';
            unset($settings[self::KEY]);
        }

        $settings = array_filter(
            $settings,
            static fn (string $value, string $key): bool => $value !== '' && $value !== $_ENV[$key],
            ARRAY_FILTER_USE_BOTH
        );

        if ($server_token === '') {
            $notes[] = '旧站没有设 server_token，新站 .config.php 里的 muKey 要填成节点后端现在用的密钥';
        }

        if (! isset($addresses['webAPIUrl'])) {
            $notes[] = '旧站没有写站点网址，新站 .config.php 里的 webAPIUrl 要填成节点后端现在连的地址，subUrl 填用户的订阅域名，都以 https:// 开头';
        }

        return $settings === [] ? $notes : [...$notes, $this->write($settings)];
    }

    /**
     * @param array<string, string> $settings
     */
    private function write(array $settings): string
    {
        $path = (string) realpath($this->root . '/config/.config.php');

        if (! is_writable($path) || ! copy($path, $path . '.bak')) {
            $lines = [];

            foreach ($settings as $key => $value) {
                $lines[] = self::statement($key, $key === self::KEY ? self::WHERE_THE_KEY_IS : $value);
            }

            return '写不了 config/.config.php，请自己把这几行改成：' . PHP_EOL . implode(PHP_EOL, $lines);
        }

        chmod($path . '.bak', (int) fileperms($path));
        $source = (string) file_get_contents($path);

        foreach ($settings as $key => $value) {
            $source = self::assign($source, $key, $value);
        }

        file_put_contents($path, $source);

        return '新站 .config.php 里的 ' . implode('、', array_keys($settings)) . ' 已经照旧站改好，原来的在 .config.php.bak'
            . (isset($settings['webAPIUrl']) ? '。节点后端里填的面板地址不是 ' . $settings['webAPIUrl'] . ' 的，把 webAPIUrl 改成那边填的' : '');
    }

    private static function isSetByDocker(): bool
    {
        return getenv(self::KEY_IN_DOCKER) !== false || getenv(self::KEY_IN_DOCKER . '_FILE') !== false;
    }

    private static function statement(string $key, string $value): string
    {
        return "\$_ENV['{$key}'] = " . var_export($value, true) . ';';
    }

    /**
     * In place of the last assignment of it, which is the one that counts, or at the end.
     */
    private static function assign(string $source, string $key, string $value): string
    {
        $code = '';
        $start = 0;
        $last = null;

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }

            $start = $code === '' ? $token->pos : $start;
            $code .= $token->text;

            if ($token->text === ';') {
                $last = str_starts_with(str_replace('"', "'", $code), "\$_ENV['{$key}']=") ? [$start, $token->pos + 1 - $start] : $last;
                $code = '';
            }
        }

        return $last === null
            ? rtrim((string) preg_replace('/\?>\s*$/', '', $source)) . PHP_EOL . self::statement($key, $value) . PHP_EOL
            : substr_replace($source, self::statement($key, $value), $last[0], $last[1]);
    }
}

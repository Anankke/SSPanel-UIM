<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\LegacyConfigFile;
use App\Services\LegacyUpgrade;
use App\Services\SiteImage;
use function array_diff;
use function copy;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function is_file;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function str_contains;
use function str_replace;
use function substr;
use function unlink;
use const BASE_PATH;
use const PHP_EOL;

final class Update extends Command
{
    public string $description = <<< END
├─=: php xcat Update - 更新并迁移配置
END;

    public function boot(): void
    {
        if (str_contains((string) file_get_contents(BASE_PATH . '/config/.config.php'), '/docker/config.php')) {
            echo '.config.php 里只有这个站自己的设置，其余的跟着 Docker 镜像更新，没有要合并的。' . PHP_EOL;

            return;
        }

        LegacyUpgrade::begin();

        // 迁移配置
        global $_ENV;
        $copy_result = copy(BASE_PATH . '/config/.config.php', BASE_PATH . '/config/.config.php.bak');

        if (! $copy_result) {
            echo '.config.php 文件备份失败，迁移终止。' . PHP_EOL;
            exit(1);
        }

        echo '.config.php 文件备份成功。' . PHP_EOL;

        $adopted = LegacyConfigFile::adopt();

        if ($adopted !== []) {
            echo '这些设置已按 .config.php 里的值搬进后台「设置 → 站点」：' . implode('、', $adopted) . PHP_EOL;
        }

        $config_old = file_get_contents(BASE_PATH . '/config/.config.php');
        $config_new = file_get_contents(BASE_PATH . '/config/.config.example.php');
        //将旧config迁移到新config上
        $migrated = [];

        foreach ($_ENV as $key => $value_reserve) {
            $regex = '/_ENV\[\'' . $key . '\'\].*?;/s';
            $matches_new = [];
            preg_match($regex, $config_new, $matches_new);

            if (! isset($matches_new[0])) {
                if (in_array($key, $adopted)) {
                    continue;
                }

                echo '未找到配置项：' . $key . ' 未能在新版本 .config.php 文件中找到，可能已被更名或废弃。' . PHP_EOL;
                continue;
            }

            $matches_old = [];
            preg_match($regex, $config_old, $matches_old);

            $config_new = str_replace($matches_new[0], $matches_old[0], $config_new);
            $migrated[] = '_ENV[\'' . $key . '\']';
        }
        //检查新增了哪些config
        $regex_new = '/_ENV\[\'.*?\'\]/s';
        $matches_new_all = [];
        preg_match_all($regex_new, $config_new, $matches_new_all);
        $differences = array_diff($matches_new_all[0], $migrated);

        foreach ($differences as $difference) {
            $comment = [];
            preg_match('/' . preg_quote($difference, '/') . '[^;\n]*;\s*\/\/\s*(.*)/', $config_new, $comment);

            echo '新增 .config.php 配置项：' . substr($difference, 6, -2)
                . (isset($comment[1]) ? '，' . $comment[1] : '') . PHP_EOL;
        }

        if (file_put_contents(BASE_PATH . '/config/.config.php', $config_new) === false) {
            echo '.config.php 写入失败，请用 .config.php.bak 恢复。' . PHP_EOL;
            exit(1);
        }

        (new Tool($this->argv))->updateAppProfile();
        self::dropOldIcon();
        LegacyUpgrade::leave();

        echo '迁移完成。' . PHP_EOL;
    }

    // Left behind where a release is unpacked over an older one, it would be served instead of the icon of the site.
    private static function dropOldIcon(): void
    {
        $old = BASE_PATH . '/public/favicon.ico';

        if (! is_file($old)) {
            return;
        }

        if (file_get_contents($old) === file_get_contents(BASE_PATH . '/public' . SiteImage::CORE_ICON)) {
            unlink($old);

            return;
        }

        echo 'public/favicon.ico 是这个站自己换的图标，没有动它。请把它移到 public/local/favicon.ico，再在后台「设置 → 站点」的标签图标里填 /local/favicon.ico。' . PHP_EOL;
    }
}

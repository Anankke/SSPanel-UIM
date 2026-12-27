<?php

declare(strict_types=1);

namespace App\Command;

use App\Models\Config;
use App\Services\ClientFiles;
use RuntimeException;
use function get_current_user;
use function posix_geteuid;
use function posix_getpwuid;
use const PHP_EOL;

final class ClientDownload extends Command
{
    public string $description = '├─=: php xcat ClientDownload - 把客户端更新到最新版；缺了的定时任务会自己补' . PHP_EOL;

    public function boot(): void
    {
        $user = posix_getpwuid(posix_geteuid())['name'];

        if (! Config::obtain('enable_r2_client_download') && $user !== get_current_user()) {
            echo '当前用户为 ' . $user . '，与文件所有者 ' . get_current_user() . ' 不符，脚本中止。' . PHP_EOL;
            exit(1);
        }

        try {
            (new ClientFiles())->get(true);
        } catch (RuntimeException $e) {
            echo '没有下全：' . $e->getMessage() . PHP_EOL;
            exit(1);
        }
    }
}

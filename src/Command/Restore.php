<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Backup as BackupService;
use App\Services\LegacyDatabase;
use App\Services\Migrations;
use RuntimeException;
use function array_key_last;
use function fgets;
use function implode;
use function in_array;
use function str_replace;
use function trim;
use const BASE_PATH;
use const PHP_EOL;
use const STDIN;

final class Restore extends Command
{
    public string $description = '├─=: php xcat Restore <备份文件> - 用备份替换数据库、.config.php 与订阅模板' . PHP_EOL;

    public function boot(): void
    {
        $backup = new BackupService();
        $path = $this->argv[2] ?? null;

        if ($path === null) {
            echo $this->description . str_replace(BASE_PATH . '/', '', implode(PHP_EOL, $backup->list())) . PHP_EOL;
            exit(2);
        }

        try {
            $this->restore($backup, $path);
        } catch (RuntimeException $e) {
            echo '恢复失败：' . str_replace(BASE_PATH . '/', '', $e->getMessage()) . PHP_EOL;
            exit(1);
        }
    }

    private function restore(BackupService $backup, string $path): void
    {
        $backup->check($path);

        echo '数据库 ' . $_ENV['db_database'] . ' 里现有的表会全部删掉，换成备份里的；备份之后的订单、用户和设置都会丢失。' . PHP_EOL
            . '请先停掉网站和定时任务。现在的状态会先另存一份备份。' . PHP_EOL
            . '继续？(y/N) ';

        if (trim((string) fgets(STDIN)) !== 'y') {
            echo '已取消' . PHP_EOL;
            exit(1);
        }

        echo '恢复前的状态已备份：' . str_replace(BASE_PATH . '/', '', $backup->create()) . PHP_EOL;

        $files = $backup->restore($path);

        echo '恢复完成：数据库、' . implode('、', $files) . PHP_EOL;

        if (! in_array('.config.php', $files)) {
            echo '备份里的 .config.php 连的是另一个数据库，没有替换现在的 .config.php。' . PHP_EOL;
        }

        $migrations = new Migrations();
        $current = LegacyDatabase::version() ?? $migrations->version();
        $latest = Migrations::number((string) array_key_last($migrations->files()));

        if ($current !== $latest) {
            echo "恢复出来的数据库版本是 {$current}，现在的代码要 {$latest}。请换回备份时的代码；"
                . '要留在现在的代码，请运行 php xcat Migration latest 和 php xcat Tool importSetting。' . PHP_EOL;
        }
    }
}

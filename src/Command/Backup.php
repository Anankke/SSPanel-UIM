<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Backup as BackupService;
use RuntimeException;
use function str_replace;
use const BASE_PATH;
use const PHP_EOL;

final class Backup extends Command
{
    public string $description = '├─=: php xcat Backup - 备份数据库、.config.php 与订阅模板，存到 storage/backups/' . PHP_EOL;

    public function boot(): void
    {
        try {
            echo '备份完成：' . str_replace(BASE_PATH . '/', '', (new BackupService())->create()) . PHP_EOL;
        } catch (RuntimeException $e) {
            echo '备份失败：' . str_replace(BASE_PATH . '/', '', $e->getMessage()) . PHP_EOL;
            exit(1);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Backup as BackupService;
use App\Services\UpgradeBackups;
use RuntimeException;
use function str_replace;
use const BASE_PATH;
use const PHP_EOL;

final class Backup extends Command
{
    public string $description = '├─=: php xcat Backup - 备份数据库、.config.php 与订阅模板，存到 storage/backups/' . PHP_EOL;

    public function boot(): void
    {
        // Those that update.sh uses: for the backup before an upgrade, once the upgrade has succeeded, and to go back.
        $upgrade = $this->argv[2] ?? null;

        if ($upgrade === 'finish' || $upgrade === 'undone') {
            $this->note($upgrade, $this->argv[3] ?? '');

            return;
        }

        $kind = $upgrade === 'upgrade' ? BackupService::UPGRADE : BackupService::BY_HAND;

        try {
            echo '备份完成：' . str_replace(BASE_PATH . '/', '', (new BackupService())->create($kind)) . PHP_EOL;
        } catch (RuntimeException $e) {
            echo '备份失败：' . str_replace(BASE_PATH . '/', '', $e->getMessage()) . PHP_EOL;
            exit(1);
        }
    }

    private function note(string $what, string $path): void
    {
        if ($path === '') {
            echo '用法：php xcat Backup ' . $what . ' <升级前的备份>，由 update.sh 运行' . PHP_EOL;
            exit(2);
        }

        if ($what === 'undone') {
            (new UpgradeBackups())->goBackTo($path);

            return;
        }

        foreach ((new UpgradeBackups())->finish($path) as $line) {
            echo $line . PHP_EOL;
        }
    }
}

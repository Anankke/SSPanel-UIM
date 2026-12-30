<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Backup as BackupService;
use App\Services\DB;
use App\Services\Import\ClosedSite;
use App\Services\LegacyDatabase;
use App\Services\Maintenance;
use App\Services\Migrations;
use App\Services\ProcessLock;
use App\Services\TableLocks;
use App\Services\UpgradeBackups;
use PDOException;
use RuntimeException;
use function array_key_last;
use function escapeshellarg;
use function fgets;
use function implode;
use function in_array;
use function passthru;
use function str_replace;
use function trim;
use const BASE_PATH;
use const PHP_BINARY;
use const PHP_EOL;
use const STDIN;

final class Restore extends Command
{
    private const WAIT_SECONDS = 600;

    public string $description = '├─=: php xcat Restore <备份文件> - 用备份替换数据库、.config.php 与订阅模板' . PHP_EOL;

    public function boot(): void
    {
        $backup = new BackupService();
        $path = $this->argv[2] ?? null;

        if ($path === null) {
            echo $this->description . str_replace(BASE_PATH . '/', '', implode(PHP_EOL, $backup->list())) . PHP_EOL;
            exit(2);
        }

        $by_caller = Maintenance::isOfCaller();

        try {
            $this->restore($backup, $path);
        } catch (RuntimeException $e) {
            echo '恢复失败：' . str_replace(BASE_PATH . '/', '', TableLocks::explain($e) ?? $e->getMessage()) . PHP_EOL
                . (! $by_caller && Maintenance::state() === Maintenance::RESTORING ? '网站还关着。解决上面的问题后再运行一次：' . $this->command($path) . PHP_EOL : '');
            exit(1);
        }
    }

    private function restore(BackupService $backup, string $path): void
    {
        $backup->check($path);
        ClosedSite::checkThatNoneRuns();
        // update.sh says so when it undoes an upgrade: what it saves then is of no use but to find out why.
        $kind = ($this->argv[3] ?? null) === BackupService::FAILED ? BackupService::FAILED : BackupService::BY_HAND;
        $state = Maintenance::state();
        $by_hand = ! Maintenance::isOfCaller();
        $ours = $by_hand && in_array($state, [null, Maintenance::WHOLE, Maintenance::RESTORING, Maintenance::IMPORTING], true);
        $is_whole = in_array($state, [null, Maintenance::WHOLE], true);

        echo '数据库 ' . $_ENV['db_database'] . ' 里现有的表会全部删掉，换成备份里的；备份之后的订单、用户和设置都会丢失。' . PHP_EOL
            . '恢复期间网站和定时任务自己停下，恢复完再开。现在的状态会先另存一份备份。' . PHP_EOL
            . '继续？(y/N) ';

        if (trim((string) fgets(STDIN)) !== 'y') {
            echo '已取消' . PHP_EOL;
            exit(1);
        }

        $again = '正在恢复备份，网站关着。中途断了的话，再运行一次：' . $this->command($path);

        if ($ours && $is_whole) {
            Maintenance::close(Maintenance::WHOLE, '', $again);
        }

        try {
            $this->waitForOthers();

            if (! $ours || $state !== Maintenance::RESTORING) {
                echo '恢复前的状态已备份：' . str_replace(BASE_PATH . '/', '', $backup->create($kind)) . PHP_EOL;
            }
        } catch (RuntimeException $e) {
            if ($ours && $is_whole) {
                Maintenance::open();
            }

            throw $e;
        }

        if ($ours) {
            Maintenance::close(Maintenance::RESTORING, $path, $again);
        }

        $files = $backup->restore($path);

        if ($by_hand) {
            (new UpgradeBackups())->forget();
        }

        echo '恢复完成：数据库、' . implode('、', $files) . PHP_EOL;

        if (! in_array('.config.php', $files)) {
            echo '备份里的 .config.php 连的是另一个数据库，没有替换现在的 .config.php。' . PHP_EOL;
        }

        if ($ours && $this->fitsTheCode($path)) {
            Maintenance::open();
            echo '网站已经打开。' . PHP_EOL;
        }
    }

    /**
     * @throws RuntimeException
     */
    private function waitForOthers(): void
    {
        if (! ProcessLock::take(ProcessLock::CRON)) {
            echo '等正在跑的这一轮定时任务结束……' . PHP_EOL;
        }

        if (! ProcessLock::take(ProcessLock::CRON, self::WAIT_SECONDS)) {
            throw new RuntimeException('等了十分钟，定时任务还没跑完，什么都没有改。请过一会儿再运行一次');
        }

        if (! ProcessLock::take(ProcessLock::MIGRATION, self::WAIT_SECONDS)) {
            throw new RuntimeException('数据库迁移正在运行，什么都没有改。请等它结束再运行一次');
        }

        try {
            TableLocks::waitForAll(DB::connection());
        } catch (PDOException $e) {
            throw new RuntimeException((TableLocks::explain($e) ?? $e->getMessage()) . '什么都没有改。', 0, $e);
        }
    }

    private function fitsTheCode(string $path): bool
    {
        $migrations = new Migrations();
        $current = LegacyDatabase::version() ?? $migrations->version();
        $latest = Migrations::number((string) array_key_last($migrations->files()));

        if ($current === $latest) {
            return true;
        }

        echo "恢复出来的数据库版本是 {$current}，现在的代码要 {$latest}。接着升到 {$latest}？要换回备份时的旧版本就答 N。(y/N) ";

        if (trim((string) fgets(STDIN)) !== 'y') {
            Maintenance::close(Maintenance::WHOLE, '', '恢复完了，等着换回备份时的版本。');
            echo PHP_EOL . '网站还关着。' . (Maintenance::isShared()
                ? '把 .env 里的 SSPANEL_VERSION 改成备份时的版本，再运行 docker compose up -d。'
                : '换回备份时的代码，再删掉 storage/maintenance，网站就打开了。')
                . '要留在现在的版本，再运行一次 ' . $this->command($path) . '，这里答 y。' . PHP_EOL;

            return false;
        }

        ProcessLock::releaseAll();

        foreach (['Migration latest', 'Tool importSetting'] as $command) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/xcat') . ' ' . $command, $code);

            if ($code !== 0) {
                echo '网站还关着。解决上面的问题后再运行一次：' . $this->command($path) . PHP_EOL;
                exit(1);
            }
        }

        return true;
    }

    private function command(string $path): string
    {
        return (Maintenance::isShared() ? 'docker compose run --rm init ' : '') . 'php xcat Restore ' . $path;
    }
}

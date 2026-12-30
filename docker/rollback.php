<?php

declare(strict_types=1);

// Goes back to the version and the database from before the last upgrade, also when that has failed. .env is on the host,
// so the command line gives it to this container, and root to write it:
// docker compose run --rm -u root -v "$PWD/.env:/.env" init php docker/rollback.php && docker compose up -d

use App\Services\Boot;
use App\Services\DB;
use App\Services\ImageUpgrade;
use App\Services\Maintenance;
use App\Services\ProcessLock;
use App\Services\TableLocks;
use App\Services\UpgradeBackups;

require '/app/app/predefine.php';
require '/app/vendor/autoload.php';
require '/app/config/.config.php';

const COMMAND = 'docker compose run --rm -u root -v "$PWD/.env:/.env" init php docker/rollback.php && docker compose up -d';
const DATA = '/data/sspanel';
const VERSION_FILE = DATA . '/.version';
const MIGRATION_TAKES = 600;

$stop = static function (string $message): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
};

$env = is_file('/.env') && is_writable('/.env') ? fopen('/.env', 'r+') : false;

if ($env === false) {
    $stop('写不了 .env，什么都没有改。请在放 compose.yaml 的目录里原样运行：' . PHP_EOL . COMMAND);
}

// What this leaves in the data volume has to belong to the user of the other services.
posix_setgid((int) filegroup(DATA));
posix_setuid((int) fileowner(DATA));
Boot::setTime();

try {
    DB::init();
} catch (Throwable $e) {
    $stop('连不上数据库，什么都没有改：' . $e->getMessage());
}

$find_way = static function () use ($stop): ?array {
    if (! ProcessLock::take(ProcessLock::MIGRATION)) {
        echo '等正在跑的数据库迁移结束……' . PHP_EOL;
    }

    if (! ProcessLock::take(ProcessLock::MIGRATION, MIGRATION_TAKES)) {
        $stop('等了十分钟，数据库迁移还没跑完，什么都没有改。请等它结束再运行一次：' . PHP_EOL . COMMAND);
    }

    try {
        TableLocks::limit(DB::connection());

        return ImageUpgrade::wayBack(is_file(VERSION_FILE) ? (string) file_get_contents(VERSION_FILE) : '');
    } catch (PDOException $e) {
        $stop((TableLocks::explain($e) ?? throw $e) . '什么都没有改。');
    }
};
$way = $find_way();

ProcessLock::releaseAll();

if ($way === null) {
    $stop('没有可以退回的升级，什么都没有改。');
}

['version' => $version, 'backup' => $backup] = $way;

echo "退回 {$version}。" . ($version === '26.3.1' ? '升级前是 26.3.1 或 26.3.0，两版的数据库一样，这里用 26.3.1。' : '') . PHP_EOL
    . ($backup === null
        ? '这次升级还没有动过数据库，只把版本改回去。'
        : '数据库、.config.php 和订阅模板换成升级前的备份 ' . $backup . '，升级之后的订单、用户和设置都会丢失。') . PHP_EOL
    . (str_ends_with((string) getenv('SSPANEL_IMAGE'), '/anankke/sspanel-uim') || getenv('SSPANEL_IMAGE') === false
        ? '' : '镜像 ' . getenv('SSPANEL_IMAGE') . ' 如果是自己构建的，请先构建好 ' . $version . ' 的。' . PHP_EOL)
    . '继续？(y/N) ';

if (trim((string) fgets(STDIN)) !== 'y') {
    $stop('已取消');
}

clearstatcache();

if ($find_way() !== $way) {
    $stop('等回答的时候情况变了，别处升级或者退回过。什么都没有改，请再运行一次：' . PHP_EOL . COMMAND);
}

if ($backup !== null) {
    // xcat Restore takes the same lock.
    ProcessLock::releaseAll();

    if (Maintenance::state() !== Maintenance::RESTORING) {
        passthru('php /app/xcat Migration wait', $code);

        if ($code !== 0) {
            $stop('还没有退回，什么都没有改，网站也没有关。解决上面的问题后再运行一次：' . PHP_EOL . COMMAND);
        }
    }

    Maintenance::close(Maintenance::RESTORING, $backup, '退回中途断了，请再运行一次：' . COMMAND);
    passthru('echo y | php /app/xcat Restore ' . escapeshellarg($backup), $code);

    if ($code !== 0) {
        $stop('网站还关着。解决上面的问题后再运行一次：' . PHP_EOL . COMMAND);
    }

    (new UpgradeBackups())->goBackTo($backup);
    // Closed until the other version starts.
    Maintenance::close(Maintenance::WHOLE, '', '请运行 docker compose up -d');
}

$line = 'SSPANEL_VERSION=' . $version;
$lines = (string) stream_get_contents($env);
$changed = (string) preg_replace('/^[ \t]*(export[ \t]+)?SSPANEL_VERSION[ \t]*=.*$/m', $line, $lines, -1, $count);

if ($count === 0) {
    $changed = rtrim($lines, "\n") . PHP_EOL . $line . PHP_EOL;
}

rewind($env);

if (fwrite($env, $changed) !== strlen($changed) || ! ftruncate($env, strlen($changed))) {
    $stop("写不进 .env。请自己把里面的 SSPANEL_VERSION 改成 {$version}，再运行 docker compose up -d");
}

file_put_contents(VERSION_FILE, $version);
ImageUpgrade::forget();
echo ".env 里的 SSPANEL_VERSION 现在是 {$version}。以后要升级，把 <新版本号> 换成要升到的版本再运行：" . PHP_EOL . ImageUpgrade::command('<新版本号>') . PHP_EOL;

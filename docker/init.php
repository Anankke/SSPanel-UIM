<?php

declare(strict_types=1);

// Brings the database to the schema and settings of this image. Runs as the one-shot
// `init` service before web and cron start; exits non-zero when that cannot be done.
// VERSION_FILE holds the version that last did so; another image backs up the site first, once until it has done so.
// Images before 26.4 leave the file as it is, so it does not tell that the site went back to one by hand.

use App\Command\Migration;
use App\Services\Backup;
use App\Services\Boot;
use App\Services\DB;
use App\Services\ImageUpgrade;
use App\Services\Maintenance;
use App\Services\Migrations;
use App\Services\TableLocks;
use App\Services\UpgradeBackups;

require '/app/app/predefine.php';
require '/app/vendor/autoload.php';
require '/app/config/.config.php';

Boot::setTime();

const DB_WAIT_SECONDS = 60;
const VERSION_FILE = '/data/sspanel/.version';
const NO_BACKUP = 'no-backup';

try {
    DB::createSqliteFile();
} catch (RuntimeException $e) {
    fwrite(STDERR, "[sspanel] {$e->getMessage()}; SSPANEL_DB_DATABASE must be a path inside /data" . PHP_EOL);
    exit(1);
}

$deadline = time() + DB_WAIT_SECONDS;

while (true) {
    try {
        DB::init();
        break;
    } catch (Throwable $e) {
        if (time() >= $deadline) {
            fwrite(STDERR, '[sspanel] database not reachable after ' . DB_WAIT_SECONDS . ' s: '
                . $e->getMessage() . PHP_EOL);
            exit(1);
        }

        echo '[sspanel] waiting for database: ' . $e->getMessage() . PHP_EOL;
        sleep(2);
    }
}

// The database may be empty now, which is not to be taken for a new site.
if (Maintenance::state() === Maintenance::RESTORING || Maintenance::state() === Maintenance::IMPORTING && Maintenance::backup() !== '') {
    fwrite(STDERR, '[sspanel] the site is closed until its backup has been restored. ' . (Maintenance::state() === Maintenance::RESTORING
        ? Maintenance::advice()
        : 'Run: docker compose run --rm init php xcat Restore ' . Maintenance::backup()) . PHP_EOL);
    exit(1);
}

// xcat only runs with the key of a site that is still closed.
Maintenance::takeOver();
$last = is_file(VERSION_FILE) ? file_get_contents(VERSION_FILE) : '';
$migrations = new Migrations();

// `Migration new` only accepts a database without tables, `Migration latest` only one with them.
$commands = ['Migration latest', 'Tool importSetting'];

try {
    TableLocks::limit(DB::connection());
    $is_empty = TableLocks::tables(DB::connection()) === [];
    $needs_backup = ! $is_empty && $last !== NO_BACKUP && ($last !== VERSION || $migrations->pending($migrations->files()) !== []);
    $backup = $needs_backup ? ImageUpgrade::backup() : null;
} catch (PDOException $e) {
    fwrite(STDERR, (TableLocks::explain($e) ?? throw $e) . PHP_EOL . '[sspanel] nothing has been changed' . PHP_EOL);
    exit(Migration::EXIT_LOCKED);
}

if ($is_empty) {
    array_unshift($commands, 'Migration new');
} elseif ($needs_backup) {
    if ($backup !== null) {
        echo "[sspanel] going on with an upgrade, {$backup} is from before it" . PHP_EOL;
    } else {
        // Otherwise the backup waits for ever for a table that another connection has.
        passthru('php /app/xcat Migration wait', $code);

        if ($code !== 0) {
            fwrite(STDERR, '[sspanel] nothing has been changed' . PHP_EOL);
            exit($code);
        }

        echo '[sspanel] backing up' . PHP_EOL;

        try {
            $backup = str_replace(BASE_PATH . '/', '', (new Backup())->create(Backup::UPGRADE));
        } catch (RuntimeException $e) {
            fwrite(STDERR, '[sspanel] ' . $e->getMessage() . PHP_EOL . '[sspanel] nothing has been changed; to upgrade '
                . "without a backup, run: docker compose run --rm init sh -c 'printf " . NO_BACKUP . ' > ' . VERSION_FILE . "'" . PHP_EOL);
            exit(1);
        }

        echo '备份完成：' . $backup . PHP_EOL;
        ImageUpgrade::begin($backup, ImageUpgrade::versionBefore($last));
    }
}

foreach ($commands as $command) {
    echo "[sspanel] php xcat {$command}" . PHP_EOL;
    passthru("php /app/xcat {$command}", $code);

    if ($code !== 0) {
        fwrite(STDERR, "[sspanel] php xcat {$command} failed with exit code {$code}" . PHP_EOL);
        exit($code);
    }
}

if ($last !== VERSION) {
    echo '[sspanel] php xcat Tool updateAppProfile' . PHP_EOL;
    passthru('php /app/xcat Tool updateAppProfile', $code);

    if ($code !== 0) {
        fwrite(STDERR, '[sspanel] /data/sspanel/appprofile.php is left as it is, PHP cannot run it (see above)' . PHP_EOL);
    }
}

file_put_contents(VERSION_FILE, VERSION);
ImageUpgrade::finish();

if (isset($backup) && $last !== VERSION) {
    foreach ((new UpgradeBackups())->finish($backup) as $line) {
        echo '[sspanel] ' . $line . PHP_EOL;
    }
}

Maintenance::open();

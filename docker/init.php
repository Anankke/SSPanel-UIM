<?php

declare(strict_types=1);

// Brings the database to the schema and settings of this image. Runs as the one-shot
// `init` service before web and cron start; exits non-zero when that cannot be done.
// VERSION_FILE holds the version that last did so; another image backs up the site first.
// Images before 26.4 leave the file as it is, so it does not tell that the site went back to one.

use App\Services\DB;
use App\Services\Migrations;

require '/app/app/predefine.php';
require '/app/vendor/autoload.php';
require '/app/config/.config.php';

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

$last = is_file(VERSION_FILE) ? file_get_contents(VERSION_FILE) : '';
$migrations = new Migrations();

// `Migration new` only accepts a database without tables, `Migration latest` only one with them.
if (DB::schema()->getTables(DB::schema()->getCurrentSchemaListing()) === []) {
    $commands = ['Migration new'];
} elseif ($last !== NO_BACKUP && ($last !== VERSION || $migrations->pending($migrations->files()) !== [])) {
    $commands = ['Backup'];
} else {
    $commands = [];
}

$commands[] = 'Migration latest';
$commands[] = 'Tool importSetting';

foreach ($commands as $command) {
    echo "[sspanel] php xcat {$command}" . PHP_EOL;
    passthru("php /app/xcat {$command}", $code);

    if ($code !== 0) {
        fwrite(STDERR, "[sspanel] php xcat {$command} failed with exit code {$code}" . PHP_EOL);

        if ($command === 'Backup') {
            fwrite(STDERR, '[sspanel] nothing has been changed; to upgrade without a backup, run: '
                . "docker compose run --rm init sh -c 'printf " . NO_BACKUP . ' > ' . VERSION_FILE . "'" . PHP_EOL);
        }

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

<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\DB;
use App\Services\Import\ConfigFile;
use App\Services\Import\Importer;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldDatabase;
use App\Services\Import\SiteAnswers;
use App\Services\Import\SiteComparison;
use GuzzleHttp\Client;
use function count;
use function extension_loaded;
use function ini_set;
use function ob_end_clean;
use function ob_start;
use function pcntl_async_signals;
use function pcntl_signal;
use function preg_replace;
use function rtrim;
use function time;
use const PHP_EOL;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;

final class V2board extends Command
{
    public string $description = <<<EOL
├─=: php xcat V2board [选项] - 从 V2Board 1.7.4、wyx2685 分支或 Xboard 搬过来
│ ├─ import <目录> - 把旧站的数据读进这个空的新站，目录里放旧站的 .env 和 config/v2board.php，改过订阅模板的再放 resources/rules/custom.*；Xboard 只要 .env，用 SQLite 的再放库文件
│ ├─ compare <目录> <旧站地址> <新站地址> - 导入以后，替每个后端、每个用户向两站各问一遍，逐项比对；有不同就列出来，退出码为 1
EOL;

    public function boot(): void
    {
        ini_set('memory_limit', '-1');
        $action = $this->argv[2] ?? null;
        $directory = $this->argv[3] ?? null;

        try {
            match (true) {
                $action === 'import' && $directory !== null => $this->import(rtrim($directory, '/')),
                $action === 'compare' && count($this->argv) === 6 => $this->compare(rtrim($directory, '/'), $this->argv[4], $this->argv[5]),
                default => $this->help(),
            };
        } catch (ImportRefused $e) {
            echo $e->getMessage() . PHP_EOL;
            exit(1);
        }
    }

    private function import(string $directory): void
    {
        $site = OldDatabase::open($directory);
        self::prepareDatabase();
        $report = Importer::run($site, time());
        $notes = [...(new ConfigFile())->adopt($site->serverToken(), $site->addresses()), ...$report->notes];

        foreach ($report->counts as $what => $count) {
            echo $what . '：' . $count . PHP_EOL;
        }

        foreach ($notes as $note) {
            echo '- ' . $note . PHP_EOL;
        }

        echo <<<EOL

接下来：
1. 站点名、注册方式、返利比例和提醒照旧站填好了；上面写着没有带过来的，请在新站后台填。
2. 比过两边再改域名：php xcat V2board compare {$directory} <旧站地址> <新站地址>

EOL;
    }

    private function compare(string $directory, string $old_url, string $new_url): void
    {
        self::stopInOrder();
        $site = OldDatabase::open($directory);
        $token = $site->serverToken();
        $result = SiteComparison::run(
            $site,
            new SiteAnswers('旧站', new Client(['base_uri' => $old_url, 'http_errors' => false, 'timeout' => 60]), $token),
            new SiteAnswers(
                '新站',
                new Client(['base_uri' => $new_url, 'http_errors' => false, 'timeout' => 60]),
                $token,
                (string) preg_replace('~^https?://~', '', $_ENV['webAPIUrl'])
            ),
            time()
        );

        foreach ($result->compared as $what => $count) {
            echo '比过 ' . $what . '：' . $count . ' 项' . PHP_EOL;
        }

        foreach ($result->expected as $what => $count) {
            echo '本来就不同：' . $what . '，' . $count . ' 处' . PHP_EOL;
        }

        if ($result->differences === []) {
            echo '两站相同' . PHP_EOL;

            return;
        }

        echo '有 ' . count($result->differences) . ' 处不同：' . PHP_EOL;

        foreach ($result->differences as $difference) {
            echo '- ' . $difference . PHP_EOL;
        }

        exit(1);
    }

    private static function prepareDatabase(): void
    {
        if (DB::schema()->getTables(DB::schema()->getCurrentSchemaListing()) === []) {
            (new Migration(['xcat', 'Migration', 'new']))->boot();
        }

        ob_start();
        (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
        ob_end_clean();
    }

    /**
     * Else Ctrl-C or a lost connection would leave the settings as they are during the comparison.
     */
    private static function stopInOrder(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static fn () => throw new ImportRefused('比对中断了'));
        }
    }

    private function help(): never
    {
        echo $this->description . PHP_EOL;
        exit(2);
    }
}

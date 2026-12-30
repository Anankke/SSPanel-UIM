<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\Backup;
use App\Services\DB;
use App\Services\Import\ClosedSite;
use App\Services\Import\ConfigFile;
use App\Services\Import\EarlierImport;
use App\Services\Import\Importer;
use App\Services\Import\ImportRefused;
use App\Services\Import\OldDatabase;
use App\Services\Import\SiteAnswers;
use App\Services\Import\SiteComparison;
use App\Services\TableLocks;
use GuzzleHttp\Client;
use PDOException;
use RuntimeException;
use function count;
use function date;
use function fgets;
use function function_exists;
use function ini_set;
use function mb_substr;
use function ob_end_clean;
use function ob_start;
use function pcntl_async_signals;
use function pcntl_signal;
use function preg_replace;
use function rtrim;
use function str_replace;
use function time;
use function trim;
use const BASE_PATH;
use const PHP_EOL;
use const SIGHUP;
use const SIGINT;
use const SIGTERM;
use const STDIN;

final class V2board extends Command
{
    private const ERROR_LENGTH = 500;

    public string $description = <<<EOL
├─=: php xcat V2board [选项] - 从 V2Board 1.7.4、wyx2685 分支或 Xboard 搬过来
│ ├─ import <目录> - 把旧站的数据读进这个空的新站，里面是上次搬进来的就先问要不要清空，目录里放旧站的 .env 和 config/v2board.php，改过订阅模板的再放 resources/rules/custom.*；Xboard 只要 .env，用 SQLite 的再放库文件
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
        } catch (PDOException $e) {
            $cause = $e->getPrevious() ?? $e;
            echo (TableLocks::explain($e)
                ?? ($cause instanceof ImportRefused ? '' : '没有做成，数据库出错：') . mb_substr($cause->getMessage(), 0, self::ERROR_LENGTH)) . PHP_EOL;
            exit(1);
        }
    }

    private function import(string $directory): void
    {
        self::stopInOrder('搬家中断了');
        ClosedSite::tidy(true);
        $site = OldDatabase::open($directory);
        Importer::check($site);
        $earlier = self::hasTables() && Importer::isFilled() ? self::askToStartOver() : null;
        $closed = ClosedSite::close();

        if ($earlier !== null) {
            self::startOver($earlier, $closed);
        } elseif (! self::hasTables()) {
            $closed->makesTables();
        }

        if (! self::hasTables()) {
            (new Migration(['xcat', 'Migration', 'new']))->boot();
        }

        ob_start();

        try {
            (new Tool(['xcat', 'Tool', 'importSetting']))->importSetting();
        } finally {
            ob_end_clean();
        }

        $report = Importer::run($site, time());
        $notes = [...(new ConfigFile())->adopt($site->serverToken(), $site->addresses()), ...$report->notes];
        $closed->open();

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
        self::stopInOrder('比对中断了');
        ClosedSite::tidy(false);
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

    /**
     * @throws ImportRefused unless the data came from an import and the administrator gives it up
     */
    private static function askToStartOver(): EarlierImport
    {
        $earlier = EarlierImport::find()
            ?? throw new ImportRefused('新站的库里已经有数据，又认不出是 V2board import 搬进来的，没有动它。请换一个空库，或者清空重建，再重新跑这一条');

        echo '新站的库里是 ' . date('Y-m-d H:i', $earlier->at) . ' 用 V2board import 搬进来的数据。' . $earlier->summary() . PHP_EOL
            . '重新搬要先清空整个库，包括在新站后台改过的设置。清空以前会先备份，从备份到搬完网站都关着，搬不成会自己还原。' . PHP_EOL
            . '清空重新搬？(y/N) ';

        return trim((string) fgets(STDIN)) === 'y' ? $earlier : throw new ImportRefused('没有动新站的库');
    }

    /**
     * @throws ImportRefused
     */
    private static function startOver(EarlierImport $agreed, ClosedSite $closed): void
    {
        try {
            TableLocks::waitForAll(DB::connection());
        } catch (PDOException $e) {
            throw new ImportRefused((TableLocks::explain($e) ?? $e->getMessage()) . '没有动新站的库。');
        }

        if (EarlierImport::find()?->isSameAs($agreed) !== true) {
            throw new ImportRefused('关站以前新站又有了付款、余额变动或者新用户，没有动新站的库。请重新跑一次，看清楚再答');
        }

        try {
            $backup = (new Backup())->create();
        } catch (RuntimeException $e) {
            throw new ImportRefused('备份没有做成，没有动新站的库：' . $e->getMessage());
        }

        echo '已备份：' . str_replace(BASE_PATH . '/', '', $backup) . PHP_EOL;
        $closed->empty($backup);
    }

    private static function hasTables(): bool
    {
        return DB::schema()->getTables(DB::schema()->getCurrentSchemaListing()) !== [];
    }

    /**
     * Else Ctrl-C or a lost connection would leave everything as it is halfway.
     */
    private static function stopInOrder(string $message): void
    {
        if (! function_exists('pcntl_signal') || ! function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static fn () => throw new ImportRefused($message));
        }
    }

    private function help(): never
    {
        echo $this->description . PHP_EOL;
        exit(2);
    }
}

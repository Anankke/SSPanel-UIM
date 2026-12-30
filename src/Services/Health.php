<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\DroppedEmail;
use App\Models\EmailQueue;
use App\Models\ScheduledJob;
use App\Services\Bot\Telegram\Webhook;
use App\Services\Node\PushStatus;
use App\Utils\Tools;
use Exception;
use Illuminate\Support\Collection;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_setopt_array;
use function date;
use function implode;
use function in_array;
use function is_writable;
use function max;
use function parse_url;
use function strtotime;
use function time;
use const BASE_PATH;
use const CURLINFO_CERTINFO;
use const CURLOPT_CERTINFO;
use const CURLOPT_CONNECT_ONLY;
use const CURLOPT_CONNECTTIMEOUT;
use const CURLOPT_SSL_VERIFYHOST;
use const CURLOPT_SSL_VERIFYPEER;
use const PHP_MINOR_VERSION;
use const PHP_VERSION;

/**
 * A check returns its status (ok, warning or error) and what to tell the admin.
 *
 * @phpstan-type Check array{status: string, text: string}
 */
final class Health
{
    /** Not a job: a row that says when the site was installed or upgraded, the first round after that deletes it. */
    private const FIRST_ROUND = 'first_round';
    /** Not a job either: the last run that found another one at work, which deletes it when it is done. */
    private const SKIPPED_ROUND = 'skipped_round';
    /** Jobs without which the site works, they are not among its failures. */
    private const DOWNLOADS = [ClientFiles::JOB, GeoIP2::JOB];
    private const DOWNLOAD_TIME = 10800;
    private const CRON_STOPPED_AFTER = 900;
    private const CRON_BROKEN_AFTER = 1800;
    private const MAIL_DOWN_FAILURES = 3;
    private const MAIL_DOWN_AFTER = 600;
    private const MAIL_STUCK_AFTER = 1800;
    private const DROP_REASONS_SHOWN = 3;
    private const DROP_DOMAINS_SHOWN = 3;
    private const GEOIP_OLD_AFTER = 86400 * 180;
    private const CERTIFICATE_DUE_WITHIN = 86400 * 7;

    /**
     * @return array<string, Check>
     */
    public static function checks(): array
    {
        return [
            '定时任务' => self::cron(),
            '每日任务' => self::dailyJob(),
            '发信' => self::mail(),
            ...self::droppedMail(),
            '目录写入' => self::storage(),
            'PHP 版本' => self::php(),
            'GeoIP 数据库' => self::geoip(),
            'Telegram 机器人' => self::telegram(),
            ...ClientFiles::inUse() ? ['客户端下载' => self::clientFiles()] : [],
            ...self::nodePush(),
        ];
    }

    /**
     * @return array<string> what keeps the site from doing its work right now
     */
    public static function failures(): array
    {
        return array_keys(array_filter(
            ['cron' => self::cron(), 'storage' => self::storage()],
            static fn (array $check): bool => $check['status'] === 'error'
        ));
    }

    /**
     * @return Check
     */
    public static function cron(): array
    {
        $last = self::lastCronRun();
        $broken = self::brokenJobs();
        $deployed = (int) (new ScheduledJob())->find(self::FIRST_ROUND)?->succeeded_at_s;
        $docker = ImageUpgrade::isDockerSite();
        $container = '请运行 docker compose ps -a，看 cron 服务有没有在运行';

        if ($deployed > $last && time() - $deployed <= self::CRON_STOPPED_AFTER) {
            return self::result('ok', '刚安装或升级，在等第一轮，' . ($docker ? '最多五分钟' : '配好 crontab 后最多五分钟'));
        }

        if ($last === 0) {
            return self::result('error', '还没有运行过，' . ($docker ? $container : '请在 crontab 里每五分钟运行一次 php xcat Cron'));
        }

        if (time() - $last > self::CRON_STOPPED_AFTER) {
            return self::result('error', '已停止，上次运行于 ' . Tools::toDateTime($last) . '，' . ($docker ? $container : '请检查 crontab'));
        }

        if ($broken !== []) {
            return self::result('error', implode('；', array_map(
                static fn (ScheduledJob $job): string => self::jobFailure($job) . '：' . ($job->error ?: '中途断了'),
                $broken
            )));
        }

        return self::result('ok', '上次运行于 ' . Tools::toDateTime($last));
    }

    /**
     * @return Check
     */
    public static function dailyJob(): array
    {
        $job = (new ScheduledJob())->find('today_bandwidth_reset');
        $last = $job->started_at_s ?? 0;

        if ($last === 0) {
            // The first cron run after an installation or an upgrade enters the job as done, it runs from the next day on.
            return self::result($job !== null && time() - $job->succeeded_at_s > 86400 ? 'warning' : 'ok', '还没有运行过');
        }

        return self::result('ok', '上次运行于 ' . Tools::toDateTime($last));
    }

    /**
     * @return Check
     */
    public static function mail(): array
    {
        $queued = (new EmailQueue())->count();
        $oldest = (int) (new EmailQueue())->min('time');
        $text = "队列里有 {$queued} 封";

        if (self::mailIsDown()) {
            return self::result('error', self::mailFailures() . "，{$text}，原因见系统日志");
        }

        if ($queued > 0 && time() - $oldest > self::MAIL_STUCK_AFTER) {
            return self::result('warning', $text . '，最早一封从 ' . Tools::toDateTime($oldest) . ' 等到现在');
        }

        return self::result('ok', $text);
    }

    /**
     * @return array<string, Check> empty while nothing was dropped
     */
    public static function droppedMail(): array
    {
        $since = time() - DroppedEmail::KEPT_DAYS * 86400;
        $dropped = DroppedEmail::query()->where('time', '>=', $since)->get();

        if ($dropped->isEmpty()) {
            return [];
        }

        $reasons = $dropped->groupBy('reason')->sortByDesc(static fn (Collection $rows): int => $rows->sum('count'));
        $texts = $reasons->take(self::DROP_REASONS_SHOWN)->map(static function (Collection $rows, string $reason): string {
            $domains = $rows->groupBy('domain')->map->sum('count')->sortDesc()->take(self::DROP_DOMAINS_SHOWN);

            return "{$rows->sum('count')} 封因为「{$reason}」，发往 " . $domains->keys()->implode('、');
        });
        $others = $reasons->skip(self::DROP_REASONS_SHOWN)->flatten()->sum('count');

        $text = '最近 ' . DroppedEmail::KEPT_DAYS . " 天有 {$dropped->sum('count')} 封满 24 小时没发出去，不会再发，最近一次在 "
            . Tools::toDateTime((int) $dropped->max('time')) . '：' . $texts->implode('；') . ($others > 0 ? "；其他原因 {$others} 封" : '');

        return ['丢弃的邮件' => self::result('warning', $text)];
    }

    /**
     * @return Check
     */
    public static function storage(): array
    {
        $directories = array_filter(
            ['storage/framework/smarty/compile', 'storage/framework/smarty/cache'],
            static fn (string $directory): bool => ! is_writable(BASE_PATH . '/' . $directory)
        );

        return $directories === []
            ? self::result('ok', '')
            : self::result('error', '网站用户写不了 ' . implode('、', $directories));
    }

    /**
     * @return Check
     */
    public static function php(): array
    {
        // PHP 8.4 came out in 2024, one minor version follows every year, and each gets fixes until the end of its fourth
        // year after that: https://www.php.net/supported-versions.php
        $until = (2024 + PHP_MINOR_VERSION) . '-12-31';

        return date('Y-m-d') > $until
            ? self::result('warning', PHP_VERSION . "，{$until} 起不再有安全更新，请升级 PHP")
            : self::result('ok', PHP_VERSION . "，安全更新到 {$until}");
    }

    /**
     * @return Check
     */
    public static function geoip(): array
    {
        if (! GeoIP2::isConfigured()) {
            return self::result('ok', '没有启用，在「设置 → 站点」里填 MaxMind 的账号和密钥后显示 IP 归属地');
        }

        try {
            $built = GeoIP2::builtAt();
        } catch (Exception) {
            return self::result('error', '文件缺失或损坏，请运行 php xcat Tool updateGeoIP2 重新下载');
        }

        $problem = self::downloadProblem(GeoIP2::JOB);
        $text = date('Y-m-d', $built) . ' 的数据';

        if ($problem !== null) {
            return self::result('warning', "{$text}。{$problem}。每六小时再试一次，也可以运行 php xcat Tool updateGeoIP2");
        }

        return time() - $built > self::GEOIP_OLD_AFTER
            ? self::result('warning', $text . (GeoIP2::updatesItself()
                ? '，下一轮定时任务会更新，也可以运行 php xcat Tool updateGeoIP2'
                : '，在「设置 → 站点」里填上 MaxMind 账号 ID 后自动更新，也可以运行 php xcat Tool updateGeoIP2'))
            : self::result('ok', $text);
    }

    /**
     * @return Check
     */
    public static function telegram(): array
    {
        if (Config::obtain('telegram_token') === '') {
            return self::result('ok', '没有启用，在「设置 → IM」里填 Bot Token 后自动接好');
        }

        $problem = Webhook::problem();

        return $problem === ''
            ? self::result('ok', '已接到本站')
            : self::result(Webhook::isUnknown() ? 'ok' : 'warning', $problem);
    }

    /**
     * @return Check
     */
    public static function clientFiles(): array
    {
        $problem = self::downloadProblem(ClientFiles::JOB);

        return $problem === null
            ? self::result('ok', '缺了的文件由定时任务自动补')
            : self::result('warning', $problem . '。已有的文件照常提供，每六小时再试一次，也可以运行 php xcat ClientDownload');
    }

    /**
     * @return array<string, Check> empty where the push process was never started, or was stopped on purpose
     */
    public static function nodePush(): array
    {
        $status = PushStatus::last();

        return $status === null ? [] : ['节点推送' => PushStatus::isFresh($status)
            ? self::result('ok', "{$status['nodes']} 个节点连着，用户和节点的改动几秒内推过去")
            : self::result('warning', '已停止，上次运行于 ' . Tools::toDateTime($status['time']) . '，节点照旧每分钟来取一次，'
                . (ImageUpgrade::isDockerSite() ? '请运行 docker compose ps -a，看 push 服务有没有在运行' : '请运行 systemctl status sspanel-push 看原因')),
        ];
    }

    /**
     * @return Check
     */
    public static function certificate(): array
    {
        $statuses = [];
        $texts = [];

        foreach (array_unique([$_ENV['baseUrl'], $_ENV['subUrl'], $_ENV['webAPIUrl']]) as $url) {
            $host = parse_url($url, PHP_URL_HOST) ?? $url;
            $expires = self::certificateExpiry($url);

            if ($expires === null) {
                $statuses[] = 'warning';
                $texts[] = "从服务器连不上 {$host}，看不到证书";
                continue;
            }

            $left = $expires - time();
            $statuses[] = $left < 0 ? 'error' : ($left < self::CERTIFICATE_DUE_WITHIN ? 'warning' : 'ok');
            $texts[] = "{$host} " . ($left < 0 ? '已于 ' : '到 ') . date('Y-m-d', $expires) . ($left < 0 ? ' 过期' : '');
        }

        foreach (['error', 'warning'] as $status) {
            if (in_array($status, $statuses)) {
                return self::result($status, implode('；', $texts));
            }
        }

        return self::result('ok', implode('；', $texts));
    }

    public static function deployed(): void
    {
        ScheduledJob::query()->updateOrCreate(
            ['name' => self::FIRST_ROUND],
            ['slot' => '', 'started_at_s' => 0, 'succeeded_at_s' => time(), 'error' => '']
        );
        // The upgrade may have brought another list of files.
        ScheduledJob::query()->whereIn('name', self::DOWNLOADS)->update(['slot' => '']);
    }

    /**
     * A round that takes long is not a cron that has stopped.
     */
    public static function cronStillOn(): void
    {
        ScheduledJob::query()->updateOrCreate(
            ['name' => self::SKIPPED_ROUND],
            ['slot' => '', 'started_at_s' => time(), 'succeeded_at_s' => time(), 'error' => '']
        );
    }

    /**
     * Tells the admins about the rounds before, while nothing in this one can fail the same way yet.
     */
    public static function cronStarted(): void
    {
        $last = self::lastCronRun();
        $broken = self::brokenJobs();

        if ($last !== 0 && time() - $last > self::CRON_BROKEN_AFTER) {
            self::alert(
                'last_cron_alert_time',
                $last,
                '定时任务停过，上次运行于 ' . Tools::toDateTime($last) . '，刚刚恢复。',
                NoticeLink::to('/admin/system', '查看系统状态')
            );
        } elseif ($broken !== []) {
            self::alert(
                'last_cron_alert_time',
                max(array_map(static fn (ScheduledJob $job): int => $job->succeeded_at_s, $broken)),
                implode('；', array_map(self::jobFailure(...), $broken)) . '，原因见后台的系统状态。',
                NoticeLink::to('/admin/system', '查看系统状态')
            );
        }
    }

    public static function cronFinished(): void
    {
        Config::reload();

        if (self::mailIsDown()) {
            self::alert(
                'last_mail_alert_time',
                (int) Config::obtain('mail_failing_since'),
                self::mailFailures() . '，原因见后台的系统日志。',
                NoticeLink::to('/admin/syslog', '查看系统日志')
            );
        }
    }

    public static function mailSent(): void
    {
        Config::reload();

        if ((int) Config::obtain('mail_failures') !== 0) {
            Config::set('mail_failures', 0);
        }
    }

    public static function mailFailed(): void
    {
        Config::reload();
        $failures = (int) Config::obtain('mail_failures');

        if ($failures === 0) {
            Config::set('mail_failing_since', time());
        }

        Config::set('mail_failures', $failures + 1);
    }

    private static function lastCronRun(): int
    {
        return (int) ScheduledJob::query()->max('started_at_s');
    }

    /**
     * @return list<ScheduledJob>
     */
    private static function brokenJobs(): array
    {
        $broken = [];

        /** @var ScheduledJob $job */
        foreach (ScheduledJob::query()->whereNotIn('name', self::DOWNLOADS)->whereColumn('succeeded_at_s', '<', 'started_at_s')->get() as $job) {
            // A job that is still running has not succeeded, but left no error either.
            $since = $job->error === '' ? $job->started_at_s : $job->succeeded_at_s;

            if (time() - $since > self::CRON_BROKEN_AFTER) {
                $broken[] = $job;
            }
        }

        return $broken;
    }

    private static function downloadProblem(string $job): ?string
    {
        $row = (new ScheduledJob())->find($job);

        return match (true) {
            $row === null => null,
            $row->error !== '' => '上次下载失败：' . $row->error,
            $row->succeeded_at_s < $row->started_at_s && time() - $row->started_at_s > self::DOWNLOAD_TIME => '上次下载中途断了',
            default => null,
        };
    }

    private static function jobFailure(ScheduledJob $job): string
    {
        return '任务 ' . $job->name . ' 从 ' . Tools::toDateTime($job->succeeded_at_s) . ' 起没有跑成过';
    }

    private static function mailIsDown(): bool
    {
        return (int) Config::obtain('mail_failures') >= self::MAIL_DOWN_FAILURES
            && time() - (int) Config::obtain('mail_failing_since') >= self::MAIL_DOWN_AFTER;
    }

    private static function mailFailures(): string
    {
        return '从 ' . Tools::toDateTime((int) Config::obtain('mail_failing_since')) . ' 起连续 '
            . (int) Config::obtain('mail_failures') . ' 次发信失败';
    }

    private static function alert(string $sent_at, int $since, string $text, NoticeLink $link): void
    {
        if ((int) Config::obtain($sent_at) < $since && Notification::notifyAdminIm($text, $link)) {
            Config::set($sent_at, time());
        }
    }

    private static function certificateExpiry(string $url): ?int
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CONNECT_ONLY => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_CERTINFO => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        curl_exec($curl);
        $expires = strtotime(curl_getinfo($curl, CURLINFO_CERTINFO)[0]['Expire date'] ?? '');

        return $expires === false ? null : $expires;
    }

    /**
     * @return Check
     */
    private static function result(string $status, string $text): array
    {
        return ['status' => $status, 'text' => $text];
    }
}

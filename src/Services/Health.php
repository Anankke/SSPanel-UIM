<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\ScheduledJob;
use App\Utils\Tools;
use Exception;
use MaxMind\Db\Reader;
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
use function min;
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
    private const CRON_STOPPED_AFTER = 900;
    private const CRON_BROKEN_AFTER = 1800;
    private const MAIL_DOWN_FAILURES = 3;
    private const MAIL_DOWN_AFTER = 600;
    private const MAIL_STUCK_AFTER = 1800;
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
            '目录写入' => self::storage(),
            'PHP 版本' => self::php(),
            'GeoIP 数据库' => self::geoip(),
        ];
    }

    /**
     * @return array<string> what keeps the site from doing its work right now
     */
    public static function failures(): array
    {
        return array_keys(array_filter(
            ['cron' => self::cron(), 'mail' => self::mail(), 'storage' => self::storage()],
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

        if ($last === 0) {
            return self::result('error', '还没有运行过，请在 crontab 里每五分钟运行一次 php xcat Cron');
        }

        if (time() - $last > self::CRON_STOPPED_AFTER) {
            return self::result('error', '已停止，上次运行于 ' . Tools::toDateTime($last) . '，请检查 crontab');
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
            return self::result(time() - ($job->succeeded_at_s ?? 0) > 86400 ? 'warning' : 'ok', '还没有运行过');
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
            $built = min(array_map(
                static fn (string $name): int => (new Reader(BASE_PATH . "/storage/{$name}/{$name}.mmdb"))->metadata()->buildEpoch,
                ['GeoLite2-City', 'GeoLite2-Country']
            ));
        } catch (Exception) {
            return self::result('error', '文件缺失或损坏，请运行 php xcat Tool updateGeoIP2 重新下载');
        }

        return time() - $built > self::GEOIP_OLD_AFTER
            ? self::result('warning', date('Y-m-d', $built) . ' 的数据，请运行 php xcat Tool updateGeoIP2 更新')
            : self::result('ok', date('Y-m-d', $built) . ' 的数据');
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
                '定时任务停过，上次运行于 ' . Tools::toDateTime($last) . '，刚刚恢复。'
            );
        } elseif ($broken !== []) {
            self::alert(
                'last_cron_alert_time',
                max(array_map(static fn (ScheduledJob $job): int => $job->succeeded_at_s, $broken)),
                implode('；', array_map(self::jobFailure(...), $broken)) . '，原因见后台的系统状态。'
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
                self::mailFailures() . '，原因见后台的系统日志。'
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
        foreach (ScheduledJob::query()->whereColumn('succeeded_at_s', '<', 'started_at_s')->get() as $job) {
            // A job that is still running has not succeeded, but left no error either.
            $since = $job->error === '' ? $job->started_at_s : $job->succeeded_at_s;

            if (time() - $since > self::CRON_BROKEN_AFTER) {
                $broken[] = $job;
            }
        }

        return $broken;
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

    private static function alert(string $sent_at, int $since, string $text): void
    {
        if ((int) Config::obtain($sent_at) < $since && Notification::notifyAdminIm($text)) {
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

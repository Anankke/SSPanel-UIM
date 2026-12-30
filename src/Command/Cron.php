<?php

declare(strict_types=1);

namespace App\Command;

use App\Models\Config;
use App\Services\Account\ExpiryReminder;
use App\Services\Account\IdleAccounts;
use App\Services\Bot\Telegram\Webhook;
use App\Services\ClientFiles;
use App\Services\Cron as CronService;
use App\Services\DB;
use App\Services\Detect;
use App\Services\Extension;
use App\Services\GeoIP2;
use App\Services\Health;
use App\Services\ProcessLock;
use App\Services\Schedule\Job;
use App\Services\Schedule\Schedule;
use App\Services\Tickets;
use DateTimeImmutable;
use function array_filter;
use function array_values;

final class Cron extends Command
{
    public string $description = <<<EOL
├─=: php xcat Cron - 站点定时任务，每五分钟；上一轮还没跑完就跳过；有任务报错时退出码 1，其余任务照跑
EOL;

    public function boot(): void
    {
        ini_set('memory_limit', '-1');
        // DB::init() turns it on, and it keeps every query of the run in memory.
        DB::connection()->disableQueryLog();

        $jobs = [...self::jobs(), ...Extension::get()->jobs()];

        if (isset($this->argv[2])) {
            foreach ($jobs as $job) {
                if ($job->download && $job->name === $this->argv[2]) {
                    Schedule::download($job, new DateTimeImmutable());
                }
            }

            return;
        }

        if (! ProcessLock::take(ProcessLock::CRON)) {
            Health::cronStillOn();

            return;
        }

        Health::cronStarted();

        $ok = Schedule::run($jobs, new DateTimeImmutable());

        Health::cronFinished();

        if (! $ok) {
            exit(1);
        }
    }

    /** @return list<Job> */
    private static function jobs(): array
    {
        $daily = static fn (string $name, callable $run): Job => Job::daily(
            $name,
            (int) Config::obtain('daily_job_hour'),
            (int) Config::obtain('daily_job_minute'),
            $run(...)
        );
        $on = static fn (string $setting): bool => (bool) Config::obtain($setting);

        return array_values(array_filter([
            Job::everyRun('pending_order', CronService::processPendingOrder(...)),
            Job::everyRun('plan_renewal', CronService::renewPlans(...)),
            // A plan has to end before the next one starts, both in one run.
            Job::everyRun('plan_expiry', CronService::expirePlans(...)),
            Job::everyRun('plan_traffic_reset', CronService::resetPlanTraffic(...)),
            Job::everyRun('order_activation', CronService::processOrderActivation(...)),
            Job::everyRun('expired_class', CronService::expirePaidUserAccount(...)),
            Job::everyRun('usage_limit_notice', CronService::sendPaidUserUsageLimitNotification(...)),
            Job::everyRun('node_ip', CronService::updateNodeIp(...)),
            Config::obtain('enable_detect_offline') ? Job::everyRun('offline_node', CronService::detectNodeOffline(...)) : null,
            $on('expire_remind_days') ? Job::daily('expire_remind', 11, 30, ExpiryReminder::send(...)) : null,
            $on('ticket_auto_close_days') ? Job::hourly('unanswered_ticket', Tickets::closeUnanswered(...)) : null,
            $daily('clean_db', CronService::cleanDb(...)),
            $daily('node_bandwidth_reset', CronService::resetNodeBandwidth(...)),
            $daily('free_user_bandwidth_reset', CronService::resetFreeUserBandwidth(...)),
            $daily('daily_traffic_report', CronService::sendDailyTrafficReport(...)),
            $on('enable_detect_inactive_user')
                ? $daily('inactive_user', CronService::detectInactiveUser(...))
                : null,
            $on('remove_inactive_user_link_and_invite')
                ? $daily('inactive_user_link', CronService::removeInactiveUserLinkAndInvite(...))
                : null,
            $on('idle_account_days') ? $daily('idle_account', IdleAccounts::delete(...)) : null,
            $on('im_bot_group_notify_diary') ? $daily('diary_notice', CronService::sendDiaryNotification(...)) : null,
            // After the report and the diary, which read what it clears.
            $daily('today_bandwidth_reset', CronService::resetTodayBandwidth(...)),
            $on('im_bot_group_notify_daily_job')
                ? $daily('daily_job_notice', CronService::sendDailyJobNotification(...))
                : null,
            $on('enable_daily_finance_mail')
                ? Job::daily('daily_finance_mail', 0, 0, CronService::sendDailyFinanceMail(...))
                : null,
            $on('enable_weekly_finance_mail')
                ? Job::weekly('weekly_finance_mail', CronService::sendWeeklyFinanceMail(...))
                : null,
            $on('enable_monthly_finance_mail')
                ? Job::monthly('monthly_finance_mail', CronService::sendMonthlyFinanceMail(...))
                : null,
            $on('enable_detect_gfw') ? Job::hourly('gfw_detection', Detect::gfw(...)) : null,
            $on('enable_detect_ban') ? Job::everyRun('audit_ban', CronService::processAuditBans(...)) : null,
            Webhook::isUnknown() ? Job::everyRun('telegram_webhook', Webhook::adopt(...)) : null,
            Job::everyRun('email_queue', CronService::processEmailQueue(...)),
            ClientFiles::inUse() ? Job::download(ClientFiles::JOB, ClientFiles::complete(...)) : null,
            GeoIP2::updatesItself() ? Job::download(GeoIP2::JOB, GeoIP2::update(...)) : null,
        ]));
    }
}

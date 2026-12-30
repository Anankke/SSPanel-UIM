<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ann;
use App\Models\Config;
use App\Models\DetectLog;
use App\Models\DroppedEmail;
use App\Models\EmailQueue;
use App\Models\HourlyUsage;
use App\Models\InviteCode;
use App\Models\Link;
use App\Models\Node;
use App\Models\OnlineLog;
use App\Models\Paylist;
use App\Models\SubscribeLog;
use App\Models\SysLog;
use App\Models\User;
use App\Services\Mail\MailException;
use App\Services\Node\NodeService;
use App\Services\Node\PushNotice;
use App\Services\Purchase\DayTrade;
use App\Services\Purchase\Notice;
use App\Services\Purchase\PlanTime;
use App\Services\Purchase\Purchase;
use App\Services\Purchase\Refused;
use App\Utils\Tools;
use Closure;
use DateTimeImmutable;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use stdClass;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Throwable;
use function array_chunk;
use function array_push;
use function count;
use function date;
use function htmlspecialchars;
use function implode;
use function json_decode;
use function json_encode;
use function microtime;
use function str_replace;
use function time;
use const PHP_EOL;

final class Cron
{
    private const EMAIL_FAILURES_IN_A_ROW = 20;
    // In seconds, doubled on every retry. The grace is for cron runs that start a bit early.
    private const EMAIL_RETRY_AFTER = 300;
    private const EMAIL_RETRY_GRACE = 60;
    // Must be longer than sending one mail can take, or another round sends it a second time.
    private const EMAIL_HOLD = 120;

    private static int $email_seconds_lost = 30;

    public static function cleanDb(): void
    {
        (new SubscribeLog())->where(
            'request_time',
            '<',
            time() - 86400 * Config::obtain('subscribe_log_retention_days')
        )->delete();
        (new HourlyUsage())->where(
            'date',
            '<',
            date('Y-m-d', time() - 86400 * Config::obtain('traffic_log_retention_days'))
        )->delete();
        (new DetectLog())->where('datetime', '<', time() - 86400 * 3)->delete();
        (new OnlineLog())->where('last_time', '<', time() - 86400)->delete();
        NodeService::forgetOldTrafficReports();
        DroppedEmail::forgetOld();

        echo Tools::toDateTime(time()) . ' 数据库清理完成' . PHP_EOL;
    }

    public static function detectInactiveUser(): void
    {
        $checkin_days = Config::obtain('detect_inactive_user_checkin_days');
        $login_days = Config::obtain('detect_inactive_user_login_days');
        $use_days = Config::obtain('detect_inactive_user_use_days');

        (new User())->where('is_admin', 0)
            ->where('is_inactive', 0)
            ->where('last_check_in_time', '<', time() - 86400 * $checkin_days)
            ->where('last_login_time', '<', time() - 86400 * $login_days)
            ->where('last_use_time', '<', time() - 86400 * $use_days)
            ->update(['is_inactive' => 1]);

        (new User())->where('is_admin', 0)
            ->where('is_inactive', 1)
            ->where(static function ($query) use ($checkin_days, $login_days, $use_days): void {
                $query->where('last_check_in_time', '>=', time() - 86400 * $checkin_days)
                    ->orWhere('last_login_time', '>=', time() - 86400 * $login_days)
                    ->orWhere('last_use_time', '>=', time() - 86400 * $use_days);
            })
            ->update(['is_inactive' => 0]);

        echo Tools::toDateTime(time()) .
            ' 检测到 ' . (new User())->where('is_inactive', 1)->count() . ' 个账户处于闲置状态' . PHP_EOL;
    }

    public static function detectNodeOffline(): void
    {
        $nodes = NodeService::shownNodes()->get();

        foreach ($nodes as $node) {
            if ($node->getNodeOnlineStatus() >= 0 && $node->online === 1) {
                continue;
            }

            if ($node->getNodeOnlineStatus() === -1 && $node->online === 1) {
                echo 'Send Node Offline Email to admin users' . PHP_EOL;

                try {
                    Notification::notifyAdmin(
                        Config::obtain('appName') . '-系统警告',
                        '管理员你好，系统发现节点 ' . htmlspecialchars($node->name) . ' 掉线了，请你及时处理。',
                        link: NoticeLink::to('/admin/node/' . $node->id . '/edit', '查看节点')
                    );
                } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                    echo $e->getMessage() . PHP_EOL;
                }

                if (Config::obtain('im_bot_group_notify_node_offline')) {
                    try {
                        Notification::notifyUserGroup(
                            str_replace(
                                '%node_name%',
                                $node->name,
                                I18n::trans('bot.node_offline', Config::obtain('locale'))
                            ),
                        );
                    } catch (TelegramSDKException | GuzzleException $e) {
                        echo $e->getMessage() . PHP_EOL;
                    }
                }

                $node->online = 0;
                $node->save();

                continue;
            }

            if ($node->getNodeOnlineStatus() === 1 && $node->online === 0) {
                echo 'Send Node Online Email to admin user' . PHP_EOL;

                try {
                    Notification::notifyAdmin(
                        Config::obtain('appName') . '-系统提示',
                        '管理员你好，系统发现节点 ' . htmlspecialchars($node->name) . ' 恢复上线了。',
                        link: NoticeLink::to('/admin/node/' . $node->id . '/edit', '查看节点')
                    );
                } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                    echo $e->getMessage() . PHP_EOL;
                }

                if (Config::obtain('im_bot_group_notify_node_online')) {
                    try {
                        Notification::notifyUserGroup(
                            str_replace(
                                '%node_name%',
                                $node->name,
                                I18n::trans('bot.node_online', Config::obtain('locale'))
                            ),
                        );
                    } catch (TelegramSDKException | GuzzleException $e) {
                        echo $e->getMessage() . PHP_EOL;
                    }
                }

                $node->online = 1;
                $node->save();
            }
        }

        echo Tools::toDateTime(time()) . ' 节点离线检测完成' . PHP_EOL;
    }

    public static function expirePaidUserAccount(): void
    {
        $traffic = Entitlement::trafficWithoutClass();
        $text = '你好，系统发现你的账号等级已经过期了。'
            . ($traffic === null ? '' : '流量已经被重置为' . $traffic . 'GB。');

        foreach (Entitlement::ended() as $id) {
            if (Entitlement::end($id, $traffic)) {
                self::tellUser($id, '你的账号等级已经过期了', $text, NoticeLink::to('/user/product', '选购套餐'));
            }
        }

        echo Tools::toDateTime(time()) . ' 付费用户过期检测完成' . PHP_EOL;
    }

    public static function processEmailQueue(): void
    {
        self::dropExpiredEmails();

        // From the start of the cron run, so that slow jobs before the queue do not delay a retry.
        $run = (int) $_SERVER['REQUEST_TIME'];
        $settings_changed = (int) Config::obtain('mail_settings_changed_at');
        $ids = (new EmailQueue())->select(['id', 'array'])
            ->lazyById()
            ->filter(static fn (EmailQueue $email): bool => $email->isReady($run, $settings_changed))
            ->pluck('id')
            ->all();

        if ($ids === []) {
            echo Tools::toDateTime(time()) . ' 邮件队列里没有要发的邮件' . PHP_EOL;
            return;
        }

        $timestamp = time();
        $malformed = [];
        $failed = 0;
        $reason = '';
        $failed_in_a_row = 0;
        $seconds_lost = 0;

        foreach ($ids as $id) {
            if (time() - $timestamp > 299) {
                echo Tools::toDateTime(time()) . '邮件队列处理超时，已跳过' . PHP_EOL;
                break;
            }

            if ($failed_in_a_row >= self::EMAIL_FAILURES_IN_A_ROW || $seconds_lost >= self::$email_seconds_lost) {
                echo Tools::toDateTime(time()) . ' 邮件接连发送失败，剩下的留到下一轮' . PHP_EOL;
                break;
            }

            $email = (new EmailQueue())->find($id);

            $early = $email !== null && $email->due() > $run;

            if ($email === null || ! $email->isReady($run, $settings_changed) || ! $email->hold(time() + self::EMAIL_HOLD)) {
                continue;
            }

            $array = (object) json_decode($email->array);
            $tries = $early ? 0 : $array->_retry->tries;
            unset($array->_retry);
            $retry = null;
            echo '发送邮件至 ' . $email->to_email . PHP_EOL;

            if (Tools::isEmail($email->to_email)) {
                $started = microtime(true);

                try {
                    Mail::send(
                        $email->to_email,
                        $email->subject,
                        $email->template,
                        $array,
                        null
                    );
                    $failed_in_a_row = 0;
                    $seconds_lost = 0;
                } catch (MailException $e) {
                    echo $e->getMessage() . PHP_EOL;
                    $failed++;
                    $failed_in_a_row++;
                    $seconds_lost += microtime(true) - $started;
                    $reason = $email->to_email . ': ' . $e->getMessage();
                    $array->_retry = [
                        'tries' => $tries + 1,
                        'due' => $run + self::EMAIL_RETRY_AFTER * 2 ** $tries - self::EMAIL_RETRY_GRACE,
                        'failed' => $run,
                        'error' => DroppedEmail::reasonWithout($email->to_email, $e->getMessage()),
                    ];
                    // To the back of the queue, so that failing mails do not hold up the others.
                    $retry = $email->replicate()->fill(['array' => json_encode($array)]);
                }
            } else {
                echo $email->to_email . ' 邮箱格式错误，已跳过' . PHP_EOL;
                $malformed[] = $email->to_email;
            }

            DB::connection()->transaction(static function () use ($email, $retry): void {
                $retry?->save();
                $email->delete();
            });
        }

        if ($malformed !== []) {
            Mail::log('cron', '邮件队列丢弃了 ' . count($malformed) . ' 封地址格式不对的信: ' . implode(', ', $malformed));
        }

        if ($failed > 0) {
            self::logOnceAnHour('邮件队列有信没发出去，会再试，满 24 小时丢弃。', "这一轮 {$failed} 封，最近一封 {$reason}");
        }

        echo Tools::toDateTime(time()) . ' 邮件队列处理完成' . PHP_EOL;
    }

    public static function processPendingOrder(): void
    {
        self::each('订单', Purchase::ordersIn('pending_payment'), static function (int $id): void {
            $order = Purchase::chase($id);

            if ($order !== null) {
                echo "订单 #{$id} 现在是{$order->status()}。\n";
            }
        });

        echo Tools::toDateTime(time()) . ' 等待中订单处理完成' . PHP_EOL;
    }

    public static function renewPlans(): void
    {
        self::each('订单', PlanTime::renewals(), static function (int $id): void {
            self::tellBuyer($id, Purchase::renew($id));
        });

        echo Tools::toDateTime(time()) . ' 自动续费处理完成' . PHP_EOL;
    }

    public static function expirePlans(): void
    {
        self::each('订单', PlanTime::overdue(), static function (int $id): void {
            if (Purchase::expire($id)) {
                echo "TABP订单 #{$id} 已过期。\n";
            }
        });

        echo Tools::toDateTime(time()) . ' 订单到期处理完成' . PHP_EOL;
    }

    public static function resetPlanTraffic(): void
    {
        self::each('订单', PlanTime::resets(), static function (int $id): void {
            self::tellBuyer($id, Purchase::reset($id));
        });

        echo Tools::toDateTime(time()) . ' 套餐流量重置完成' . PHP_EOL;
    }

    public static function processOrderActivation(): void
    {
        self::each('订单', Purchase::ordersIn('pending_activation'), static function (int $id): void {
            if (Purchase::activate($id)) {
                echo "订单 #{$id} 已激活。\n";
            }
        });

        echo Tools::toDateTime(time()) . ' 订单激活处理完成' . PHP_EOL;
    }

    public static function processAuditBans(): void
    {
        self::each('用户', AccountStanding::detected(), AccountStanding::countDetections(...));

        echo Tools::toDateTime(time()) . ' 审计封禁检查结束' . PHP_EOL;

        self::each('用户', AccountStanding::detectBansOver(), AccountStanding::endDetectBan(...));

        echo Tools::toDateTime(time()) . ' 审计解封检查结束' . PHP_EOL;
    }

    public static function removeInactiveUserLinkAndInvite(): void
    {
        $inactive = User::query()->select('id')->where('is_inactive', 1);
        Link::query()->whereIn('userid', $inactive)->delete();
        InviteCode::query()->whereIn('user_id', $inactive)->delete();

        echo Tools::toDateTime(time()) . ' Successfully removed inactive user\'s Link and Invite' . PHP_EOL;
    }

    public static function resetNodeBandwidth(DateTimeImmutable $day): void
    {
        (new Node())->where('bandwidthlimit_resetday', (int) $day->format('j'))->update(['node_bandwidth' => 0]);
        PushNotice::due();

        echo Tools::toDateTime(time()) . ' 重设节点流量完成' . PHP_EOL;
    }

    public static function resetTodayBandwidth(): void
    {
        Entitlement::clearToday();

        echo Tools::toDateTime(time()) . ' 重设用户每日流量完成' . PHP_EOL;
    }

    public static function resetFreeUserBandwidth(DateTimeImmutable $day): void
    {
        foreach (Entitlement::freeResets((int) $day->format('j')) as $id) {
            $traffic = Entitlement::resetFreeTraffic($id);

            if ($traffic !== null) {
                self::tellUser(
                    $id,
                    '免费流量重置通知',
                    '你好，你的免费流量已经被重置为' . $traffic . 'GB。',
                    NoticeLink::to('/user', '查看流量')
                );
            }
        }

        echo Tools::toDateTime(time()) . ' 免费用户流量重置完成' . PHP_EOL;
    }

    public static function sendDailyFinanceMail(DateTimeImmutable $end): void
    {
        $paylists = (new Paylist())->where('status', 1)
            ->whereBetween('datetime', [$end->modify('-1 day')->getTimestamp(), $end->getTimestamp()])->get();

        if (count($paylists) > 0) {
            $names = User::query()->whereIn('id', $paylists->pluck('userid')->unique())->pluck('user_name', 'id');
            $text_html = '<table><tr><td>金额</td><td>用户ID</td><td>用户名</td><td>充值时间</td></tr>';

            foreach ($paylists as $paylist) {
                $text_html .= '<tr>';
                $text_html .= '<td>' . $paylist->total . '</td>';
                $text_html .= '<td>' . $paylist->userid . '</td>';
                $text_html .= '<td>' . htmlspecialchars($names[$paylist->userid] ?? '') . '</td>';
                $text_html .= '<td>' . Tools::toDateTime((int) $paylist->datetime) . '</td>';
                $text_html .= '</tr>';
            }

            $text_html .= '</table>';
            $text_html .= '<br>昨日总收入笔数：' . count($paylists) . '<br>昨日总收入金额：' . $paylists->sum('total');

            $text_html = str_replace([
                '<table>',
                '<tr>',
                '<td>',
            ], [
                '<table style="width: 100%;border: 1px solid black;border-collapse: collapse;">',
                '<tr style="border: 1px solid black;padding: 5px;">',
                '<td style="border: 1px solid black;padding: 5px;">',
            ], $text_html);

            echo 'Sending daily finance email to admin user' . PHP_EOL;

            try {
                Notification::notifyAdmin(
                    '财务日报',
                    $text_html,
                    'finance.tpl',
                    NoticeLink::to('/admin/gateway', '查看网关记录')
                );
            } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                echo $e->getMessage() . PHP_EOL;
            }

            echo Tools::toDateTime(time()) . ' Successfully sent daily finance email' . PHP_EOL;
        } else {
            echo 'No paylist found' . PHP_EOL;
        }
    }

    public static function sendWeeklyFinanceMail(DateTimeImmutable $end): void
    {
        $paylists = (new Paylist())->where('status', 1)
            ->whereBetween('datetime', [$end->modify('-1 week')->getTimestamp(), $end->getTimestamp()])
            ->get();

        $text_html = '<br>上周总收入笔数：' . count($paylists) . '<br>上周总收入金额：' . $paylists->sum('total');
        echo 'Sending weekly finance email to admin user' . PHP_EOL;

        try {
            Notification::notifyAdmin(
                '财务周报',
                $text_html,
                'finance.tpl',
                NoticeLink::to('/admin/gateway', '查看网关记录')
            );
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            echo $e->getMessage() . PHP_EOL;
        }

        echo Tools::toDateTime(time()) . ' 成功发送财务周报' . PHP_EOL;
    }

    public static function sendMonthlyFinanceMail(DateTimeImmutable $end): void
    {
        $paylists = (new Paylist())->where('status', 1)
            ->whereBetween('datetime', [$end->modify('-1 month')->getTimestamp(), $end->getTimestamp()])
            ->get();

        $text_html = '<br>上月总收入笔数：' . count($paylists) . '<br>上月总收入金额：' . $paylists->sum('total');
        echo 'Sending monthly finance email to admin user' . PHP_EOL;

        try {
            Notification::notifyAdmin(
                '财务月报',
                $text_html,
                'finance.tpl',
                NoticeLink::to('/admin/gateway', '查看网关记录')
            );
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            echo $e->getMessage() . PHP_EOL;
        }

        echo Tools::toDateTime(time()) . ' 成功发送财务月报' . PHP_EOL;
    }

    public static function sendPaidUserUsageLimitNotification(): void
    {
        $unit_text = ['per' => '%', 'mb' => 'MB'][Config::obtain('notify_limit_mode')] ?? '';
        $paid = User::query()->toBase()->where('class', '>', 0)->orderBy('id')
            ->get(['id', 'u', 'd', 'transfer_enable', 'traffic_notified']);

        foreach ($paid as $usage) {
            $under_limit = self::isTrafficLow($usage);

            if ($under_limit === (bool) $usage->traffic_notified) {
                continue;
            }

            $user = (new User())->find($usage->id);

            if ($user === null) {
                continue;
            }

            if ($under_limit) {
                $trade = self::tradeDays($user);

                // The days that were taken are no reminder: he hears of those anyway.
                if ($user->remind_traffic === 0 && $trade === null) {
                    $user->traffic_notified = true;
                    $user->save();

                    continue;
                }

                try {
                    Notification::notifyUser(
                        $user,
                        Config::obtain('appName') . '-你的剩余流量过低',
                        '你好，系统发现你剩余流量已经低于 ' . Config::obtain('notify_limit_value') . $unit_text . ' 。'
                            . ($trade === null ? '' : '按你的设置，已经' . htmlspecialchars(Extension::get()->autoDayTradeName()) . '：用 ' . $trade->days . ' 天等级时间换了 ' . $trade->gb . ' GB 流量。'),
                        link: NoticeLink::to('/user/product', '前往商店')
                    );

                    $user->traffic_notified = true;
                } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
                    // Or the next run would take more days.
                    $user->traffic_notified = $trade !== null;
                    echo $e->getMessage() . PHP_EOL;
                }
            } else {
                $user->traffic_notified = false;
            }

            $user->save();
        }

        echo Tools::toDateTime(time()) . ' 付费用户用量限制提醒完成' . PHP_EOL;
    }

    public static function sendDailyTrafficReport(): void
    {
        $users = User::query()->whereIn('daily_mail_enable', [1, 2])->lazyById();
        $ann_latest_raw = (new Ann())->where('status', '>', 0)
            ->orderBy('status', 'desc')
            ->orderBy('sort')
            ->orderBy('date', 'desc')->first();

        if ($ann_latest_raw === null) {
            $ann_latest = '<br><br>';
        } else {
            $ann_latest = $ann_latest_raw->content . '<br><br>';
        }

        foreach ($users as $user) {
            $user->sendDailyNotification($ann_latest);
        }

        echo Tools::toDateTime(time()) . ' Successfully sent daily traffic report' . PHP_EOL;
    }

    public static function sendDailyJobNotification(): void
    {
        try {
            Notification::notifyUserGroup(
                I18n::trans('bot.daily_job_run', Config::obtain('locale'))
            );
        } catch (TelegramSDKException | GuzzleException $e) {
            echo $e->getMessage() . PHP_EOL;
        }

        echo Tools::toDateTime(time()) . ' Successfully sent daily job notification' . PHP_EOL;
    }

    public static function sendDiaryNotification(): void
    {
        try {
            Notification::notifyUserGroup(
                str_replace(
                    [
                        '%checkin_user%',
                        '%lastday_total%',
                    ],
                    [
                        Analytics::getTodayCheckinUser(),
                        Analytics::getTodayTrafficUsage(),
                    ],
                    I18n::trans('bot.diary', Config::obtain('locale'))
                )
            );
        } catch (TelegramSDKException | GuzzleException $e) {
            echo $e->getMessage() . PHP_EOL;
        }

        echo Tools::toDateTime(time()) . ' Successfully sent diary notification' . PHP_EOL;
    }

    public static function updateNodeIp(): void
    {
        if (! Config::obtain('resolve_node_ip')) {
            return;
        }

        $nodes = NodeService::shownNodes()->get();

        foreach ($nodes as $node) {
            $node->updateNodeIp();
            $node->save();
        }

        echo Tools::toDateTime(time()) . ' 更新节点 IP 完成' . PHP_EOL;
    }

    private static function isTrafficLow(stdClass $usage): bool
    {
        $left = $usage->transfer_enable - $usage->u - $usage->d;

        return match (Config::obtain('notify_limit_mode')) {
            'per' => $left * 100 < Config::obtain('notify_limit_value') * $usage->transfer_enable,
            'mb' => Tools::bToMB($left) < Config::obtain('notify_limit_value'),
            default => false,
        };
    }

    private static function dropExpiredEmails(): void
    {
        $expired = (new EmailQueue())->where('time', '<', time() - 86400)->pluck('id')->all();
        $dropped = [];

        foreach (array_chunk($expired, 1000) as $ids) {
            $emails = DB::connection()->transaction(static function () use ($ids): array {
                $emails = (new EmailQueue())->whereIn('id', $ids)->lockForUpdate()->get(['id', 'to_email', 'array']);
                (new EmailQueue())->whereIn('id', $emails->pluck('id'))->delete();
                DroppedEmail::record($emails);

                return $emails->pluck('to_email')->all();
            });
            array_push($dropped, ...$emails);
        }

        if ($dropped !== []) {
            Mail::log('cron', '邮件队列丢弃了 ' . count($dropped) . ' 封 24 小时没发出去的信: ' . implode(', ', $dropped));
        }
    }

    /**
     * One that cannot be processed must not hold up the ones after it.
     */
    private static function each(string $what, array $ids, Closure $process): void
    {
        $failed = [];
        $last = null;

        foreach ($ids as $id) {
            try {
                $process($id);
            } catch (Throwable $e) {
                $failed[] = '#' . $id;
                $last = $e;
            }
        }

        if ($last !== null) {
            throw new RuntimeException($what . ' ' . implode('、', $failed) . ' 处理失败：' . $last->getMessage(), 0, $last);
        }
    }

    private static function tellBuyer(int $order_id, ?Notice $notice): void
    {
        if ($notice !== null) {
            echo "订单 #{$order_id}：{$notice->title}。\n";
            self::tellUser($notice->user_id, $notice->title, $notice->text, $notice->link);
        }
    }

    private static function tradeDays(User $user): ?DayTrade
    {
        if ($user->auto_day_trade === 0) {
            return null;
        }

        try {
            $trade = DayTrade::offer($user);

            if ($trade !== null) {
                DayTrade::accept($user->id, $trade->days);
            }

            return $trade;
        } catch (Refused) {
            return null;
        }
    }

    private static function tellUser(int $user_id, string $title, string $text, ?NoticeLink $link): void
    {
        $user = (new User())->find($user_id);

        if ($user === null) {
            return;
        }

        try {
            Notification::notifyUser($user, Config::obtain('appName') . '-' . $title, $text, link: $link);
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            echo $e->getMessage() . PHP_EOL;
        }
    }

    private static function logOnceAnHour(string $title, string $detail): void
    {
        $logged = (new SysLog())->where('channel', 'cron')
            ->whereLike('message', $title . '%')
            ->where('datetime', '>', time() - 3600)
            ->exists();

        if (! $logged) {
            Mail::log('cron', $title . $detail);
        }
    }
}

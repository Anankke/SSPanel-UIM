<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\DB;
use App\Services\IM;
use App\Services\IM\ImType;
use App\Services\IM\Telegram;
use App\Services\NoticeLink;
use App\Services\RateLimit;
use App\Utils\Tools;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\Query\Builder;
use Ramsey\Uuid\Uuid;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function date;
use function error_log;
use function hash;
use function in_array;
use function nl2br;
use function round;
use const PHP_EOL;

/**
 * @property int $id
 * @property string $user_name
 * @property string $email
 * @property string $pass
 * @property string $passwd 节点用，登录用的是 pass
 * @property string $uuid
 * @property int $u
 * @property int $d
 * @property int $transfer_today
 * @property int $transfer_total
 * @property int $transfer_enable
 * @property int $traffic_started_at 0 为没有记录
 * @property int $port
 * @property string $last_detect_ban_time
 * @property int $all_detect_number
 * @property int $last_use_time
 * @property int $last_check_in_time
 * @property int $last_login_time
 * @property string $reg_date
 * @property float $money
 * @property numeric-string $commission
 * @property int $ref_by
 * @property int|null $discount 减百分之几
 * @property numeric-string|null $commission_rate 百分之几，0 跟随站点
 * @property int|null $commission_type 0 跟随站点
 * @property string $method
 * @property string $reg_ip
 * @property int $node_speedlimit
 * @property int $node_iplimit
 * @property int $is_admin
 * @property int $im_type
 * @property string $im_value
 * @property int $contact_method
 * @property int $daily_mail_enable
 * @property int $class
 * @property string $class_expire
 * @property string $theme 空的跟随站点
 * @property string $remark
 * @property int $node_group
 * @property string $account_standing active、banned_manual 或 banned_detect
 * @property int $detect_ban_until 没有审计封禁时为 0
 * @property int $is_banned 只给旧版本读
 * @property string $banned_reason
 * @property int $is_shadow_banned
 * @property string|null $expire_reminded_for
 * @property int $traffic_notified
 * @property int|null $remind_expire
 * @property int|null $remind_traffic
 * @property int $auto_day_trade
 * @property int $auto_reset_day
 * @property float $auto_reset_bandwidth
 * @property string $api_token
 * @property int $is_dark_mode
 * @property int $is_inactive
 * @property string $locale
 *
 * @mixin Builder
 */
final class User extends Model
{
    private const SEEN_BY_NODES = [
        'uuid',
        'passwd',
        'class',
        'class_expire',
        'node_group',
        'node_speedlimit',
        'node_iplimit',
        'transfer_enable',
        'u',
        'd',
        'account_standing',
        'is_admin',
    ];

    /**
     * 已登录
     *
     * @var bool
     */
    public bool $isLogin;

    protected $connection = 'default';
    protected $table = 'user';
    protected $attributes = [
        'remark' => '',
        'account_standing' => 'active',
    ];

    /**
     * 强制类型转换
     *
     * @var array
     */
    protected $casts = [
        'money' => 'float',
        'commission' => 'decimal:2',
        'auto_reset_bandwidth' => 'decimal:2',
        'port' => 'int',
        'daily_mail_enable' => 'int',
        'ref_by' => 'int',
        'discount' => 'int',
        'commission_rate' => 'decimal:2',
        'commission_type' => 'int',
    ];

    /**
     * DiceBear 头像
     */
    public function getDiceBearAttribute(): string
    {
        return 'https://api.dicebear.com/8.x/identicon/svg?seed=' . hash('sha3-256', $this->email);
    }

    /**
     * User identifier
     */
    public function getIdentifierAttribute(): string
    {
        return hash('sha3-256', $this->id . ':' . $this->email);
    }

    /**
     * 联系方式类型
     */
    public function imType(): string
    {
        return match (ImType::tryFrom($this->im_type)) {
            ImType::Slack => 'Slack',
            ImType::Discord => 'Discord',
            default => 'Telegram',
        };
    }

    /**
     * 最后使用时间
     */
    public function lastUseTime(): string
    {
        return $this->last_use_time === 0 ? '从未使用' : Tools::toDateTime($this->last_use_time);
    }

    /**
     * 最后签到时间
     */
    public function lastCheckInTime(): string
    {
        return $this->last_check_in_time === 0 ? '从未签到' : Tools::toDateTime($this->last_check_in_time);
    }

    /*
     * 总流量[自动单位]
     */
    public function enableTraffic(): string
    {
        return Tools::autoBytes($this->transfer_enable);
    }

    /*
     * 当期用量[自动单位]
     */
    public function usedTraffic(): string
    {
        return Tools::autoBytes($this->u + $this->d);
    }

    /*
     * 累计用量[自动单位]
     */
    public function totalTraffic(): string
    {
        return Tools::autoBytes($this->transfer_total);
    }

    /*
     * 剩余流量[自动单位]
     */
    public function unusedTraffic(): string
    {
        return Tools::autoBytes($this->transfer_enable - ($this->u + $this->d));
    }

    /*
     * 剩余流量占总流量的百分比
     */
    public function unusedTrafficPercent(): float
    {
        return $this->transfer_enable === 0 ?
            0
            :
            round(($this->transfer_enable - ($this->u + $this->d)) / $this->transfer_enable, 2) * 100;
    }

    /*
     * 今天使用的流量[自动单位]
     */
    public function todayUsedTraffic(): string
    {
        return Tools::autoBytes($this->transfer_today);
    }

    /*
     * 今天使用的流量占总流量的百分比
     */
    public function todayUsedTrafficPercent(): float
    {
        return $this->transfer_enable === 0 ?
            0
            :
            round($this->transfer_today / $this->transfer_enable, 2) * 100;
    }

    /*
     * 今天之前已使用的流量[自动单位]
     */
    public function lastUsedTraffic(): string
    {
        return Tools::autoBytes($this->u + $this->d - $this->transfer_today);
    }

    /*
     * 今天之前已使用的流量占总流量的百分比
     */
    public function lastUsedTrafficPercent(): float
    {
        return $this->transfer_enable === 0 ?
            0
            :
            round(($this->u + $this->d - $this->transfer_today) / $this->transfer_enable, 2) * 100;
    }

    /*
     * 是否可以签到
     */
    public function isAbleToCheckin(): bool
    {
        return date('Ymd') !== date('Ymd', $this->last_check_in_time) && ! $this->is_shadow_banned;
    }

    public function isBanned(): bool
    {
        return $this->account_standing !== 'active';
    }

    public function isNewUser(): bool
    {
        return ! (new Order())->where('user_id', $this->id)->where('status', '!=', 'cancelled')->exists();
    }

    // 连接密码和 UUID 要一起换，各协议认的不是同一个
    public function renewConnection(): void
    {
        $this->passwd = Tools::genRandomChar(16);
        $this->uuid = Uuid::uuid4()->toString();
    }

    /**
     * 删除用户的订阅链接
     */
    public function removeLink(): void
    {
        (new Link())->where('userid', $this->id)->delete();
    }

    public function revokeSubscription(): void
    {
        DB::connection()->transaction(function (): void {
            $this->renewConnection();
            $this->save();
            $this->removeLink();
        }, 3);
    }

    /**
     * 销户
     */
    public function kill(): bool
    {
        $uid = $this->id;

        (new DetectBanLog())->where('user_id', $uid)->delete();
        (new DetectLog())->where('user_id', $uid)->delete();
        (new InviteCode())->where('user_id', $uid)->delete();
        (new OnlineLog())->where('user_id', $uid)->delete();
        (new Link())->where('userid', $uid)->delete();
        (new LoginIp())->where('userid', $uid)->delete();
        (new SubscribeLog())->where('user_id', $uid)->delete();

        $deleted = $this->delete();
        // After the user, whose row the registration of a device locks.
        (new MFADevice())->where('userid', $uid)->delete();

        return $deleted;
    }

    public function bindIM(ImType $type, string $value): bool
    {
        if ((new self())->where('im_type', $type->value)->where('im_value', $value)->exists()) {
            return false;
        }

        $this->im_type = $type->value;
        $this->im_value = $value;

        return $this->save();
    }

    // 不经 unbindIM，那里会把人踢出群
    public function takeIM(ImType $type, string $value): void
    {
        DB::connection()->transaction(function () use ($type, $value): void {
            (new self())->where('im_type', $type->value)
                ->where('im_value', $value)
                ->where('id', '!=', $this->id)
                ->update(['im_type' => ImType::None->value, 'im_value' => '']);
            self::query()->findOrFail($this->id)->bindIM($type, $value);
        }, 3);
    }

    public function unbindIM(): bool
    {
        if ($this->im_type === ImType::Telegram->value && Config::obtain('telegram_unbind_kick_member')) {
            try {
                (new Telegram())->banGroupMember((int) $this->im_value);
            } catch (TelegramSDKException $e) {
                error_log($e->getMessage());
            }
        }

        $this->im_type = ImType::None->value;
        $this->im_value = '';

        return $this->save();
    }

    /**
     * 发送每日流量报告
     *
     * @param string $ann 公告
     */
    public function sendDailyNotification(string $ann = ''): void
    {
        $lastday_traffic = $this->todayUsedTraffic();
        $enable_traffic = $this->enableTraffic();
        $used_traffic = $this->usedTraffic();
        $unused_traffic = $this->unusedTraffic();
        $link = NoticeLink::to('/user', '查看流量');

        if ($this->daily_mail_enable === 1) {
            echo 'Sending daily mail to user: ' . $this->id . PHP_EOL;

            (new EmailQueue())->add(
                $this->email,
                Config::obtain('appName') . '-每日流量报告以及公告',
                'traffic_report.tpl',
                [
                    'user' => $this,
                    'text' => '站点公告:<br><br>' . $ann . '<br><br>晚安！',
                    'lastday_traffic' => $lastday_traffic,
                    'enable_traffic' => $enable_traffic,
                    'used_traffic' => $used_traffic,
                    'unused_traffic' => $unused_traffic,
                    ...$link->forMail(),
                ]
            );
        } elseif ($this->daily_mail_enable === 2 && $this->im_value !== '') {
            echo 'Sending daily IM message to user: ' . $this->id . PHP_EOL;

            $text = date('Y-m-d') . ' 流量使用报告' . PHP_EOL . PHP_EOL;
            $text .= '流量总计：' . $enable_traffic . PHP_EOL;
            $text .= '已用流量：' . $used_traffic . PHP_EOL;
            $text .= '剩余流量：' . $unused_traffic . PHP_EOL;
            $text .= '今日使用：' . $lastday_traffic;

            try {
                IM::sendHtml($this->im_value, nl2br($text), $this->im_type, $link->forChat());
            } catch (GuzzleException|TelegramSDKException $e) {
                echo $e->getMessage() . PHP_EOL;
            }
        }
    }

    public function checkMfaStatus(): array
    {
        $devices = MFADevice::query()->where('userid', $this->id)->get();
        $totp = $devices->contains('type', 'totp');
        $key = $devices->contains(static fn (MFADevice $device): bool => $device->isKeyForThisSite());

        // Templates that do not know elsewhere show the button, whose answer explains it.
        return [
            'require' => $devices->contains(static fn (MFADevice $device): bool => $device->isSecondFactor()),
            'totp' => $totp,
            'fido' => $key || ! $totp,
            'elsewhere' => ! $key && ! $totp,
        ];
    }

    public function disableMfa(): void
    {
        (new MFADevice())->where('userid', $this->id)->delete();
        (new RateLimit())->forgetWrongCodes($this->id);
    }

    protected static function isSeenByNodes(string $column): bool
    {
        return in_array($column, self::SEEN_BY_NODES, true);
    }
}

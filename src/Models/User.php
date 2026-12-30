<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\DB;
use App\Services\IM;
use App\Services\IM\ImType;
use App\Services\IM\Telegram;
use App\Services\NoticeLink;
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
 * @property int    $id 用户ID
 * @property string $user_name 用户名
 * @property string $email E-Mail
 * @property string $pass 登录密码
 * @property string $passwd 节点密码
 * @property string $uuid UUID
 * @property int    $u 账户当前上传流量
 * @property int    $d 账户当前下载流量
 * @property int    $transfer_today 账户今日所用流量
 * @property int    $transfer_total 账户累计使用流量
 * @property int    $transfer_enable 账户当前可用流量
 * @property int    $traffic_started_at 流量最近一次重新计的时间，0 为没有记录
 * @property int    $port 端口
 * @property string $last_detect_ban_time 最后一次被封禁的时间
 * @property int    $all_detect_number 累计违规次数
 * @property int    $last_use_time 最后使用时间
 * @property int    $last_check_in_time 最后签到时间
 * @property int    $last_login_time 最后登录时间
 * @property string $reg_date 注册时间
 * @property float  $money 账户余额
 * @property numeric-string $commission 佣金，能转进余额，也能提现
 * @property int    $ref_by 邀请人ID
 * @property int|null $discount 买东西减百分之几，充值不减
 * @property numeric-string|null $commission_rate 返利比例，百分之几，0 跟随站点
 * @property int|null $commission_type 每个被邀请人返几次：0 跟随站点，1 每单都返，2 只返首单
 * @property string $method Shadowsocks加密方式
 * @property string $reg_ip 注册IP
 * @property int    $node_speedlimit 用户限速
 * @property int    $node_iplimit 同时可连接IP数
 * @property int    $is_admin 是否管理员
 * @property int    $im_type 联系方式类型
 * @property string $im_value 联系方式
 * @property int    $contact_method 偏好的联系方式
 * @property int    $daily_mail_enable 每日报告开关
 * @property int    $class 等级
 * @property string $class_expire 等级过期时间
 * @property string $theme 自己挑的网站主题，空的跟随站点
 * @property string $remark 备注
 * @property int    $node_group 节点分组
 * @property string $account_standing 是否封禁，以及由谁封禁：active、banned_manual 或 banned_detect
 * @property int    $detect_ban_until 审计封禁到期的时间，没有审计封禁时为 0
 * @property int    $is_banned 是否封禁，只给旧版本读
 * @property string $banned_reason 封禁理由
 * @property int    $is_shadow_banned 是否处于账户异常状态
 * @property string|null $expire_reminded_for 上一次到期提醒说的是哪个等级过期时间
 * @property int    $traffic_notified 流量提醒
 * @property int|null $remind_expire 到期前提醒他
 * @property int|null $remind_traffic 流量不多时提醒他
 * @property int    $auto_day_trade 流量不足时是否自动用等级天数换
 * @property int    $auto_reset_day 自动重置流量日
 * @property float  $auto_reset_bandwidth 自动重置流量
 * @property string $api_token API 密钥
 * @property int    $is_dark_mode 是否启用暗黑模式
 * @property int    $is_inactive 是否处于闲置状态
 * @property string $locale 显示语言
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

    /**
     * 没有下过订单的用户，取消了的不算
     */
    public function isNewUser(): bool
    {
        return ! (new Order())->where('user_id', $this->id)->where('status', '!=', 'cancelled')->exists();
    }

    /**
     * 更换节点认的凭据，连接密码和 UUID 要一起换，各协议认的不是同一个
     */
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

    /**
     * 作废已经给出去的订阅，连同里面的节点凭据
     */
    public function revokeSubscription(): void
    {
        DB::connection()->transaction(function (): void {
            $this->renewConnection();
            $this->save();
            $this->removeLink();
        });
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
        (new MFADevice())->where('userid', $uid)->delete();

        return $this->delete();
    }

    /**
     * @return bool false when that account of the service is bound already
     */
    public function bindIM(ImType $type, string $value): bool
    {
        if ((new self())->where('im_type', $type->value)->where('im_value', $value)->exists()) {
            return false;
        }

        $this->im_type = $type->value;
        $this->im_value = $value;

        return $this->save();
    }

    /**
     * 从原来绑着它的账号换到这个账号。不经 unbindIM，那里会把人踢出群
     */
    public function takeIM(ImType $type, string $value): void
    {
        DB::connection()->transaction(function () use ($type, $value): void {
            (new self())->where('im_type', $type->value)
                ->where('im_value', $value)
                ->where('id', '!=', $this->id)
                ->update(['im_type' => ImType::None->value, 'im_value' => '']);
            $this->bindIM($type, $value);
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

    /**
     * 检查多因素认证启用状态
     *
     * @return array
     */
    public function checkMfaStatus(): array
    {
        $fido = (new MFADevice())->where('userid', $this->id)->where('type', 'fido')->first();
        $totp = (new MFADevice())->where('userid', $this->id)->where('type', 'totp')->first();
        $hasFido = $fido !== null;
        $hasTotp = $totp !== null;
        if (! $hasFido && ! $hasTotp) {
            return ['require' => false];
        }
        return ['require' => true, 'fido' => $hasFido, 'totp' => $hasTotp];
    }

    public function disableMfa(): void
    {
        (new MFADevice())->where('userid', $this->id)->whereIn('type', ['totp', 'fido'])->delete();
    }

    protected static function isSeenByNodes(string $column): bool
    {
        return in_array($column, self::SEEN_BY_NODES, true);
    }
}

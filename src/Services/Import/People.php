<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\InviteCode;
use App\Models\Link;
use App\Models\User;
use App\Models\UserMoneyLog;
use App\Services\IM\ImType;
use App\Services\Purse;
use App\Utils\Tools;
use function array_chunk;
use function bccomp;
use function count;
use function date;
use function explode;
use function range;
use function shuffle;
use function strtolower;

final class People
{
    public const NEVER = '2099-12-31 00:00:00';
    private const ROWS_AT_ONCE = 200;

    /**
     * @param list<OldUser> $users
     */
    public function __construct(private readonly array $users, private readonly Access $access, private readonly int $now)
    {
    }

    public function add(): void
    {
        $ports = range((int) Config::obtain('min_port'), (int) Config::obtain('max_port'));
        shuffle($ports);

        foreach (array_chunk($this->users, self::ROWS_AT_ONCE) as $index => $users) {
            $rows = [];
            $links = [];
            $money = [];

            foreach ($users as $offset => $user) {
                $port = $ports[($index * self::ROWS_AT_ONCE + $offset) % count($ports)];
                $rows[] = $this->row($user, $port);
                $links[] = ['token' => $user->subscribe_token, 'userid' => $user->id];

                foreach ([Purse::Money->value => $user->balance, Purse::Commission->value => $user->commission] as $purse => $amount) {
                    if (bccomp($amount, '0', 2) !== 0) {
                        $money[] = [
                            'user_id' => $user->id,
                            'purse' => $purse,
                            'before' => '0.00',
                            'after' => $amount,
                            'amount' => $amount,
                            'remark' => '从旧站带来的' . Purse::LABELS[$purse],
                            'create_time' => $this->now,
                        ];
                    }
                }
            }

            Rows::add(User::class, $rows);
            Rows::add(Link::class, $links);
            Rows::add(UserMoneyLog::class, $money);
        }
    }

    /**
     * @param array<int, non-empty-list<string>> $codes user id => codes, the one to show first
     */
    public function addInviteCodes(array $codes): void
    {
        $first = $others = [];

        foreach ($this->users as $user) {
            foreach ($codes[$user->id] ?? [] as $index => $code) {
                $code = strtolower($code);

                if (isset($first[$code]) || isset($others[$code])) {
                    continue;
                }

                if ($index === 0) {
                    $first[$code] = ['code' => $code, 'user_id' => $user->id];
                } else {
                    $others[$code] = ['code' => $code, 'user_id' => $user->id];
                }
            }
        }

        // The lowest number is the one to show, and no database promises an order within one statement.
        Rows::add(InviteCode::class, $first);
        Rows::add(InviteCode::class, $others);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(OldUser $user, int $port): array
    {
        $access = $user->group_id !== null && $user->hasAccess($this->now)
            ? $this->access->ofGroup($user->group_id)
            : ['class' => 0, 'group' => 0];

        return [
            'id' => $user->id,
            'user_name' => explode('@', $user->email)[0],
            'email' => $user->email,
            'pass' => $user->password_hash,
            'passwd' => Tools::genRandomChar(16),
            'uuid' => $user->uuid,
            'api_token' => Tools::genRandomChar(32),
            'port' => $port,
            'method' => Config::obtain('reg_method'),
            'u' => $user->up,
            'd' => $user->down,
            'transfer_enable' => $user->traffic,
            // The old site has told him already.
            'traffic_notified' => (int) ($user->up + $user->down > $user->traffic * 0.8),
            'class' => $access['class'],
            'class_expire' => $user->expires_at === null ? self::NEVER : date('Y-m-d H:i:s', $user->expires_at),
            'node_group' => $access['group'],
            'node_speedlimit' => $user->speed_limit,
            'node_iplimit' => $user->device_limit,
            'money' => $user->balance,
            'commission' => $user->commission,
            'is_admin' => (int) $user->is_admin,
            'account_standing' => $user->is_banned ? 'banned_manual' : 'active',
            'is_banned' => (int) $user->is_banned,
            'ref_by' => $user->invited_by ?? 0,
            'discount' => $user->discount,
            'commission_rate' => $user->commission_rate,
            'commission_type' => $user->commission_type,
            'remind_expire' => (int) $user->wants_expiry_reminders,
            'remind_traffic' => (int) $user->wants_traffic_reminders,
            'im_type' => $user->telegram_id === null ? ImType::None->value : ImType::Telegram->value,
            'im_value' => $user->telegram_id ?? '',
            'reg_date' => date('Y-m-d H:i:s', $user->registered_at),
            'last_login_time' => $user->last_login_at,
            'last_use_time' => $user->last_used_at,
            'theme' => '',
            'locale' => Config::obtain('locale'),
            'remark' => $user->remark,
        ];
    }
}

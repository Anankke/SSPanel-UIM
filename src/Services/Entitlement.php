<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\User;
use App\Services\Node\PushNotice;
use App\Services\Purchase\Content;
use App\Services\Purchase\DayTrade;
use App\Utils\Tools;
use DateTime;
use Illuminate\Database\Eloquent\Builder;
use function array_flip;
use function array_intersect_key;
use function array_rand;
use function array_reverse;
use function date;
use function explode;
use function is_string;
use function max;
use function strtotime;
use function time;

// Class, traffic quota, group and limits of an existing user only change here; lock the user before read-modify-write.
final class Entitlement
{
    private const array COLUMNS = [
        'transfer_enable',
        'node_group',
        'class',
        'class_expire',
        'auto_reset_day',
        'auto_reset_bandwidth',
        'node_speedlimit',
        'node_iplimit',
    ];

    // The caller saves the user.
    public static function register(User $user): void
    {
        $settings = Config::getClass('reg');
        $groups = is_string($settings['random_group']) ? explode(',', $settings['random_group']) : [0];

        $user->fill([
            'u' => 0,
            'd' => 0,
            'transfer_enable' => Tools::gbToB($settings['reg_traffic']),
            'traffic_started_at' => time(),
            'auto_reset_day' => $settings['free_user_reset_day'],
            'auto_reset_bandwidth' => $settings['free_user_reset_bandwidth'],
            'class' => $settings['reg_class'],
            'class_expire' => date('Y-m-d H:i:s', time() + (int) $settings['reg_class_time'] * 86400),
            'node_iplimit' => $settings['reg_ip_limit'],
            'node_speedlimit' => $settings['reg_speed_limit'],
            'node_group' => (int) $groups[array_rand($groups)],
        ]);
    }

    // The caller saves the user.
    /** @param array<string, mixed> $values */
    public static function set(User $user, array $values): void
    {
        foreach (array_intersect_key($values, array_flip(self::COLUMNS)) as $column => $value) {
            $user->setAttribute($column, $column === 'transfer_enable' ? Tools::autoBytesR((string) $value) : $value);
        }
    }

    public static function applyPlan(User $user, Content $content, bool $anew, bool $adds_days = true): void
    {
        if ($anew) {
            self::startTraffic($user, $content->bandwidth);
        } else {
            $user->transfer_enable += Tools::gbToB($content->bandwidth);
        }

        self::applyClass($user, $content, $adds_days);
        $user->save();
    }

    public static function resetTraffic(User $user, Content $content): void
    {
        self::startTraffic($user, $content->bandwidth);
        $user->save();
    }

    public static function clearUsed(User $user): bool
    {
        $user->u = 0;
        $user->d = 0;

        return $user->save();
    }

    public static function addTime(User $user, Content $content): bool
    {
        if ($user->class !== $content->class && $user->class > 0) {
            return false;
        }

        self::applyClass($user, $content, true);
        $user->save();

        return true;
    }

    // The caller saves the user, also after the next three.
    public static function takeDays(User $user, int $days): bool
    {
        $end = (new DateTime($user->class_expire))->modify('-' . $days . ' days');
        $goes_on = $end->getTimestamp() > time();
        $user->class_expire = $goes_on ? $end->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');

        return $goes_on;
    }

    public static function takeTraffic(User $user, int $bytes, int $more = 0): void
    {
        $user->transfer_enable = max(0, $user->transfer_enable - $bytes + $more);
    }

    /** @param list<Content> $contents */
    public static function giveLimitsBack(User $user, array $contents): void
    {
        foreach (array_reverse($contents) as $content) {
            self::applyLimits($user, $content);
        }
    }

    public static function endClass(User $user, int|float|null $traffic): void
    {
        if ($traffic !== null) {
            self::startTraffic($user, $traffic);
        }

        $user->class = 0;
    }

    public static function trafficWithoutClass(): ?int
    {
        $traffic = (int) Config::obtain('class_expire_reset_traffic');

        return $traffic >= 0 ? $traffic : null;
    }

    public static function tradeDays(User $user, DayTrade $trade): void
    {
        $user->class_expire = (new DateTime($user->class_expire))
            ->modify('-' . $trade->days . ' days')->format('Y-m-d H:i:s');
        $user->transfer_enable += Tools::gbToB($trade->gb);
        $user->save();
    }

    public static function addTraffic(int $user_id, int $bytes): void
    {
        User::query()->whereKey($user_id)->increment('transfer_enable', $bytes);
        PushNotice::due();
    }

    public static function checkIn(int $user_id, int $bytes): bool
    {
        PushNotice::due();

        return User::query()->whereKey($user_id)
            ->where('is_shadow_banned', 0)
            ->where(static function (Builder $query): void {
                $query->where('last_check_in_time', '<', strtotime('today'))
                    ->orWhere('last_check_in_time', '>=', strtotime('tomorrow'));
            })
            ->increment('transfer_enable', $bytes, ['last_check_in_time' => time()]) > 0;
    }

    /** @return array<int> */
    public static function ended(): array
    {
        return User::query()->where('class', '>', 0)
            ->where('class_expire', '<', date('Y-m-d H:i:s'))
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    public static function end(int $user_id, int|float|null $traffic): bool
    {
        return DB::connection()->transaction(static function () use ($user_id, $traffic): bool {
            $user = User::findLocked($user_id);

            if ($user === null || $user->class <= 0 || strtotime($user->class_expire) >= time()) {
                return false;
            }

            self::endClass($user, $traffic);
            $user->save();

            return true;
        }, 3);
    }

    /** @return array<int> */
    public static function freeResets(int $day): array
    {
        return User::query()->where('class', 0)->where('auto_reset_day', $day)->orderBy('id')->pluck('id')->all();
    }

    public static function resetFreeTraffic(int $user_id): ?float
    {
        return DB::connection()->transaction(static function () use ($user_id): ?float {
            $user = User::findLocked($user_id);

            if ($user?->class !== 0) {
                return null;
            }

            $traffic = (float) $user->auto_reset_bandwidth;
            // The daily report, which comes after this, still tells the traffic of today.
            $today = $user->transfer_today;
            self::startTraffic($user, $traffic);
            $user->transfer_today = $today;
            $user->save();

            return $traffic;
        }, 3);
    }

    public static function clearUsage(): void
    {
        User::query()->where('account_standing', 'active')->update(['u' => 0, 'd' => 0, 'transfer_today' => 0]);
        PushNotice::due();
    }

    public static function clearToday(): void
    {
        User::query()->update(['transfer_today' => 0]);
    }

    private static function startTraffic(User $user, int|float $gb): void
    {
        $user->u = 0;
        $user->d = 0;
        $user->transfer_today = 0;
        $user->transfer_enable = Tools::gbToB($gb);
        $user->traffic_started_at = time();
    }

    private static function applyClass(User $user, Content $content, bool $adds_days): void
    {
        $extends = $adds_days && $user->class === $content->class && strtotime($user->class_expire) > time();

        $user->class_expire = (new DateTime($extends ? $user->class_expire : 'now'))
            ->modify('+' . $content->class_time . ' days')->format('Y-m-d H:i:s');
        $user->class = $content->class;
        self::applyLimits($user, $content);
    }

    private static function applyLimits(User $user, Content $content): void
    {
        $user->node_group = $content->node_group ?? $user->node_group;
        $user->node_speedlimit = $content->speed_limit ?? $user->node_speedlimit;
        $user->node_iplimit = $content->ip_limit ?? $user->node_iplimit;
    }
}

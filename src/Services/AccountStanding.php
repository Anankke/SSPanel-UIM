<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\DetectBanLog;
use App\Models\DetectLog;
use App\Models\User;
use App\Utils\Tools;
use Closure;
use function in_array;
use function strtotime;
use function time;

/**
 * The only writer of the bans of users. account_standing is active, banned_manual or banned_detect: a ban by an
 * administrator or the site, or one by the audit, which ends at detect_ban_until. is_shadow_banned goes with any of them.
 *
 * is_banned, and DetectBan as the banned_reason, say the same to 26.3 and earlier, for a site that has to go back to one
 * of those. The next release drops both.
 */
final class AccountStanding
{
    private const DETECT_REASON = 'DetectBan';

    /**
     * @return array<int> ids of the users with detections that no audit has looked at
     */
    public static function detected(): array
    {
        return DetectLog::query()->where('status', 0)->distinct()->orderBy('user_id')->pluck('user_id')->all();
    }

    /**
     * Counts the new detections of a user. Returns whether they were enough for a ban.
     */
    public static function countDetections(int $user_id): bool
    {
        return DB::connection()->transaction(static function () use ($user_id): bool {
            $user = User::findLocked($user_id);
            $found = DetectLog::query()->where('user_id', $user_id)->where('status', 0)->update(['status' => 1]);

            if ($found === 0 || $user === null || $user->isBanned() || self::isExempt($user)) {
                return false;
            }

            $user->all_detect_number += $found;
            $before = DetectBanLog::query()->where('user_id', $user_id)->orderByDesc('id')->value('all_detect_number');
            $number = $user->all_detect_number - (int) $before;
            $banned = $number >= Config::obtain('auto_detect_ban_number');

            if ($banned) {
                self::banDetected($user, $number);
            }

            $user->save();

            return $banned;
        }, 3);
    }

    /**
     * @return array<int> ids of the users whose ban by the audit has run out
     */
    public static function detectBansOver(): array
    {
        return User::query()->where('account_standing', 'banned_detect')
            ->where('detect_ban_until', '<=', time())
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * Returns whether the ban of the user by the audit has just ended.
     */
    public static function endDetectBan(int $user_id): bool
    {
        return DB::connection()->transaction(static function () use ($user_id): bool {
            $user = User::findLocked($user_id);

            if ($user?->account_standing !== 'banned_detect' || $user->detect_ban_until > time()) {
                return false;
            }

            self::set($user, 'active', '');
            $user->save();

            return true;
        }, 3);
    }

    /**
     * @param string|null $reason what the user is told; null keeps the present reason, and a ban by the audit as it is
     *
     * @throws AccountStandingRefused
     */
    public static function ban(int $user_id, ?string $reason = null): void
    {
        self::change($user_id, static function (User $user) use ($reason): void {
            self::decide($user, 'banned_manual', $reason ?? $user->banned_reason);
        });
    }

    /**
     * Bans a user who is not saved yet, for Registration::apply().
     *
     * @throws AccountStandingRefused
     */
    public static function banNew(User $user, string $reason): void
    {
        self::decide($user, 'banned_manual', $reason);
    }

    public static function unban(int $user_id): void
    {
        self::change($user_id, static function (User $user): void {
            self::set($user, 'active', $user->account_standing === 'banned_detect' ? '' : $user->banned_reason);
        });
    }

    /**
     * Changes the reason only. A ban by the audit that is given another one becomes one by the administrator.
     *
     * @throws AccountStandingRefused
     */
    public static function setReason(int $user_id, string $reason): void
    {
        self::change($user_id, static function (User $user) use ($reason): void {
            self::decide($user, $user->isBanned() ? 'banned_manual' : 'active', $reason);
        });
    }

    public static function setShadowBan(int $user_id, bool $on): void
    {
        self::change($user_id, static function (User $user) use ($on): void {
            $user->is_shadow_banned = (int) $on;
        });
    }

    /**
     * @param Closure(User): void $change
     */
    private static function change(int $user_id, Closure $change): void
    {
        DB::connection()->transaction(static function () use ($user_id, $change): void {
            $user = User::findLocked($user_id) ?? throw new AccountStandingRefused('用户不存在');
            $change($user);
            $user->save();
        }, 3);
    }

    private static function decide(User $user, string $standing, string $reason): void
    {
        if ($reason !== self::DETECT_REASON) {
            self::set($user, $standing, $reason);
        } elseif ($user->account_standing !== 'banned_detect') {
            throw new AccountStandingRefused('封禁理由不能填 DetectBan，这个词留给审计封禁用，请换一种写法');
        }
    }

    private static function isExempt(User $user): bool
    {
        return ($user->is_admin && Config::obtain('auto_detect_ban_allow_admin'))
            || in_array($user->id, (array) Config::obtain('auto_detect_ban_allow_users'));
    }

    private static function banDetected(User $user, int $number): void
    {
        $now = time();
        DetectBanLog::query()->create([
            'user_id' => $user->id,
            'detect_number' => $number,
            'ban_time' => Config::obtain('auto_detect_ban_time'),
            'start_time' => strtotime($user->last_detect_ban_time),
            'end_time' => $now,
            'all_detect_number' => $user->all_detect_number,
        ]);

        $user->last_detect_ban_time = Tools::toDateTime($now);
        self::set($user, 'banned_detect', self::DETECT_REASON, $now + (int) Config::obtain('auto_detect_ban_time') * 60);
    }

    private static function set(User $user, string $standing, string $reason, int $until = 0): void
    {
        $user->account_standing = $standing;
        $user->detect_ban_until = $until;
        $user->is_banned = (int) ($standing !== 'active');
        $user->banned_reason = $reason;
    }
}

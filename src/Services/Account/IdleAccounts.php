<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Config;
use App\Models\EmailQueue;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\Paylist;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\DB;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use function array_slice;
use function count;
use function date;
use const PHP_EOL;

/**
 * Deletes the free accounts nobody uses: class 0, no balance or commission, and neither used nor registered within idle_account_days.
 * Administrators stay, and so does everyone who has ever paid.
 */
final class IdleAccounts
{
    private const BALANCE = 0.01;

    // A site that turns this on has years of them, which go a few at a time.
    private const A_DAY = 100;

    /**
     * @return array<int> ids, those unused for the longest first
     */
    public static function due(DateTimeImmutable $now): array
    {
        $days = (int) Config::obtain('idle_account_days');

        return $days > 0
            ? self::idleSince($now->getTimestamp() - $days * 86400)->orderBy('last_use_time')->orderBy('id')->pluck('id')->all()
            : [];
    }

    public static function delete(DateTimeImmutable $now): void
    {
        $days = (int) Config::obtain('idle_account_days');
        $since = $now->getTimestamp() - $days * 86400;
        $due = array_slice(self::due($now), 0, self::A_DAY);

        foreach ($due as $id) {
            self::deleteOne((int) $id, $since, $days);
        }

        echo '删除了 ' . count($due) . ' 个闲置账号' . PHP_EOL;
    }

    private static function deleteOne(int $id, int $since, int $days): void
    {
        $email = DB::connection()->transaction(static function () use ($id, $since): ?string {
            // Again under the lock: they may have come back since.
            $still_idle = self::idleSince($since)->where('id', $id);
            $still_idle->lockForUpdate();
            $user = $still_idle->first();
            $user?->kill();

            return $user?->email;
        });

        if ($email !== null) {
            /** @var string $site */
            $site = Config::obtain('appName');
            (new EmailQueue())->add($email, $site . '-你的账号已被删除', 'warn.tpl', [
                'text' => '你好，你的账号已经 ' . $days . ' 天没有使用，已被删除。',
            ]);
        }
    }

    /**
     * @return Builder<User>
     */
    private static function idleSince(int $time): Builder
    {
        $users = User::query();
        $users->where('class', 0)
            ->where('is_admin', 0)
            ->where('money', '<=', self::BALANCE)
            ->where('commission', '<=', 0)
            ->where('last_use_time', '<', $time)
            ->where('reg_date', '<', date('Y-m-d H:i:s', $time))
            ->whereNotIn('id', Paylist::query()->where('status', 1)->select('userid'))
            ->whereNotIn('id', Order::query()->whereNotIn('status', ['pending_payment', 'cancelled'])->select('user_id'))
            ->whereNotIn('id', GiftCard::query()->where('status', 1)->select('use_user'))
            ->whereNotIn('id', Withdrawal::query()->where('status', 'pending')->select('user_id'));

        return $users;
    }
}

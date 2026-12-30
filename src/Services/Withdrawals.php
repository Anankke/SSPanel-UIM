<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Config;
use App\Models\User;
use App\Models\Withdrawal;
use Closure;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Client\ClientExceptionInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use function array_filter;
use function array_map;
use function array_values;
use function bccomp;
use function error_log;
use function explode;
use function htmlspecialchars;
use function in_array;
use function is_string;
use function max;
use function mb_strlen;
use function time;
use function trim;

/**
 * The only writer of withdrawals. The administrator pays by hand, and here it is written down. A withdrawal locks before
 * its user.
 */
final class Withdrawals
{
    private const LONGEST_ACCOUNT = 255;

    /**
     * @return int in yuan, 0 when nobody can withdraw and rewards go into the balance
     */
    public static function minimum(): int
    {
        return max(0, (int) Config::obtain('withdraw_min'));
    }

    /**
     * @return list<string>
     */
    public static function methods(): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode("\n", self::setting('withdraw_methods'))),
            static fn (string $method): bool => $method !== ''
        ));
    }

    /**
     * @param numeric-string $amount
     *
     * @throws CommissionRefused
     */
    public static function apply(int $user_id, string $amount, string $method, string $account): void
    {
        $minimum = self::minimum();
        $account = trim($account);

        if ($minimum === 0) {
            throw new CommissionRefused('现在不能提现');
        }

        if (bccomp($amount, (string) $minimum, 2) < 0) {
            throw new CommissionRefused('满 ' . $minimum . ' 元才能提现');
        }

        if (! in_array($method, self::methods(), true)) {
            throw new CommissionRefused('请选择提现方式');
        }

        if ($account === '' || mb_strlen($account) > self::LONGEST_ACCOUNT) {
            throw new CommissionRefused('请填写收款账号，不超过 ' . self::LONGEST_ACCOUNT . ' 个字');
        }

        $withdrawal = DB::connection()->transaction(
            static function () use ($user_id, $amount, $method, $account): Withdrawal {
                User::findLocked($user_id);

                if (Withdrawal::query()->where('user_id', $user_id)->where('status', 'pending')->exists()) {
                    throw new CommissionRefused('你还有一笔提现没处理完');
                }

                Wallet::takeCommission($user_id, $amount, '申请提现');

                return Withdrawal::query()->create([
                    'user_id' => $user_id,
                    'amount' => $amount,
                    'method' => $method,
                    'account' => $account,
                    'create_time' => time(),
                ]);
            },
            3
        );

        self::tell(static fn () => Notification::notifyAdmin(
            self::setting('appName') . '-新的提现申请',
            '管理员，用户 #' . $user_id . ' 申请提现 ' . $withdrawal->amount . ' 元，请你及时处理。',
            link: NoticeLink::to('/admin/withdrawal', '处理提现申请')
        ));
    }

    /**
     * @throws CommissionRefused
     */
    public static function markPaid(int $id): void
    {
        self::settle($id, 'paid', '');
    }

    /**
     * @throws CommissionRefused
     */
    public static function reject(int $id, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new CommissionRefused('请填写退回的原因');
        }

        self::settle($id, 'rejected', $reason);
    }

    private static function setting(string $item): string
    {
        $value = Config::obtain($item);

        return is_string($value) ? $value : '';
    }

    private static function settle(int $id, string $status, string $note): void
    {
        [$user, $amount] = DB::connection()->transaction(static function () use ($id, $status, $note): array {
            $withdrawal = Withdrawal::findLocked($id);

            if ($withdrawal?->status !== 'pending') {
                throw new CommissionRefused('这笔申请不存在，或者已经处理过了');
            }

            $withdrawal->status = $status;
            $withdrawal->note = $note;
            $withdrawal->update_time = time();
            $withdrawal->save();
            $user = User::findLocked($withdrawal->user_id);

            if ($status === 'rejected' && $user !== null) {
                Wallet::credit($user->id, $withdrawal->amount, '提现申请 #' . $id . ' 退回', Purse::Commission);
            }

            return [$user, $withdrawal->amount];
        }, 3);

        if ($user === null) {
            return;
        }

        self::tell(static fn () => Notification::notifyUser(
            $user,
            self::setting('appName') . '-提现申请' . Withdrawal::STATUSES[$status],
            $status === 'paid'
                ? '你好，你申请提现的 ' . $amount . ' 元已经打款，请查收。'
                : '你好，你申请提现的 ' . $amount . ' 元没有通过，钱已经退回佣金。原因：' . htmlspecialchars($note),
            link: NoticeLink::to('/user/invite', '查看提现记录')
        ));
    }

    /**
     * By now it is saved, so a notice that cannot be sent is no failure.
     */
    private static function tell(Closure $send): void
    {
        try {
            $send();
        } catch (GuzzleException|ClientExceptionInterface|TelegramSDKException $e) {
            error_log($e->getMessage());
        }
    }
}

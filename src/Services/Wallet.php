<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\UserMoneyLog;
use LogicException;
use function bcadd;
use function bccomp;
use function bcround;
use function bcsub;
use function is_string;
use function sprintf;

/**
 * 用户余额和佣金的写入口：调用方只传意图，这里锁住用户行后在同一事务里改数并写一条记录，已有调用方事务时并入其中
 */
final class Wallet
{
    public static function credit(
        int $userId,
        string|int|float $amount,
        string $remark,
        Purse $purse = Purse::Money
    ): string {
        return self::apply($userId, self::normalize($amount), $remark, $purse);
    }

    /**
     * 扣款金额由调用方在锁内按当前余额算好，余额不足属于调用方错误
     */
    public static function debit(
        int $userId,
        string|int|float $amount,
        string $remark,
        Purse $purse = Purse::Money
    ): string {
        return self::apply($userId, bcsub('0', self::normalize($amount), 2), $remark, $purse);
    }

    /**
     * 没有反过来的：余额里有充值的钱，不能变成可以提现的佣金
     *
     * @throws CommissionRefused
     */
    public static function toBalance(int $userId, string $amount): void
    {
        DB::connection()->transaction(static function () use ($userId, $amount): void {
            self::takeCommission($userId, $amount, '转入余额');
            self::credit($userId, $amount, '佣金转入');
        }, 3);
    }

    /**
     * 金额是用户自己填的，要在事务里调用
     *
     * @throws CommissionRefused
     */
    public static function takeCommission(int $userId, string $amount, string $remark): void
    {
        $user = User::findLocked($userId);

        if ($user === null || $user->is_shadow_banned) {
            throw new CommissionRefused('佣金暂时不能用');
        }

        if (bccomp($amount, '0', 2) <= 0) {
            throw new CommissionRefused('金额要大于 0，最多两位小数');
        }

        if (bccomp(self::normalize($amount), $user->commission, 2) > 0) {
            throw new CommissionRefused('佣金不够');
        }

        self::debit($userId, $amount, $remark, Purse::Commission);
    }

    private static function normalize(string|int|float $amount): string
    {
        if (is_string($amount)) {
            return bcround($amount, 2);
        }

        return bcround(sprintf('%.10F', $amount), 2);
    }

    private static function apply(int $userId, string $delta, string $remark, Purse $purse): string
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() === 0) {
            return $connection->transaction(
                static fn (): string => self::write($userId, $delta, $remark, $purse),
                3
            );
        }

        return self::write($userId, $delta, $remark, $purse);
    }

    private static function write(int $userId, string $delta, string $remark, Purse $purse): string
    {
        $user = (new User())->lockForUpdate()->findOrFail($userId);
        $before = (string) $user->{$purse->value};
        $after = bcadd($before, $delta, 2);

        if (bccomp($after, '0', 2) < 0) {
            throw new LogicException('Insufficient ' . $purse->value . ' for user #' . $userId);
        }

        $user->{$purse->value} = $after;
        $user->save();

        (new UserMoneyLog())->add($userId, (float) $before, (float) $after, (float) $delta, $remark, $purse);

        return $after;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Models\Config;
use App\Models\Invoice;
use App\Models\User;
use App\Models\UserMoneyLog;
use function get_object_vars;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * An import that filled this site before, and what the site has got of its own since.
 */
final readonly class EarlierImport
{
    private const SETTING = 'v2board_import';

    private function __construct(public int $at, public int $payments, public int $changes_of_balance, public int $users)
    {
    }

    /**
     * To be found again by the next one.
     */
    public static function record(int $at): void
    {
        $last_user_id = (int) User::query()->max('id');
        Config::set(self::SETTING, json_encode(['at' => $at, 'last_user_id' => $last_user_id], JSON_THROW_ON_ERROR));
    }

    /**
     * @return self|null null when nothing proves that the data came from an import
     */
    public static function find(): ?self
    {
        /** @var array{at?: int, last_user_id?: int} $import */
        $import = (array) Config::obtain(self::SETTING);

        return ! isset($import['at'], $import['last_user_id']) ? null : new self(
            $import['at'],
            Invoice::query()->where('pay_time', '>', $import['at'])->count(),
            UserMoneyLog::query()->where('create_time', '>', $import['at'])->count(),
            User::query()->where('id', '>', $import['last_user_id'])->count()
        );
    }

    public function isSameAs(self $other): bool
    {
        return get_object_vars($this) === get_object_vars($other);
    }

    public function summary(): string
    {
        return $this->payments + $this->changes_of_balance + $this->users === 0
            ? '没有查到搬进来以后新站自己的付款、余额变动和新用户。'
            : '注意，搬进来以后新站自己又有：付过款的账单 ' . $this->payments . ' 张、余额变动 ' . $this->changes_of_balance . ' 笔、新注册的用户 '
                . $this->users . ' 个。清空以后就没有了。';
    }
}

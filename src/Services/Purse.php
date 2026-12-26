<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Where users have money: the column of the user, and what user_money_log.purse says
 */
enum Purse: string
{
    case Money = 'money';
    case Commission = 'commission';

    public const array LABELS = [
        self::Money->value => '余额',
        self::Commission->value => '佣金',
    ];
}

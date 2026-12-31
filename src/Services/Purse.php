<?php

declare(strict_types=1);

namespace App\Services;

// The values are columns of user and are stored in user_money_log.purse.
enum Purse: string
{
    case Money = 'money';
    case Commission = 'commission';

    public const array LABELS = [
        self::Money->value => '余额',
        self::Commission->value => '佣金',
    ];
}

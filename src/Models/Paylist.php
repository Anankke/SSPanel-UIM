<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property int $id
 * @property int $userid
 * @property numeric-string $total
 * @property int $status
 * @property int $invoice_id
 * @property string $tradeno
 * @property string $gateway
 * @property int $datetime
 * @property numeric-string $asked_amount 按网关的单位
 * @property string $asked_currency
 *
 * @mixin Builder
 */
final class Paylist extends Model
{
    public const array STATUSES = [
        0 => '未支付',
        1 => '已支付',
    ];

    protected $connection = 'default';
    protected $table = 'paylist';
    protected $casts = [
        'total' => 'decimal:2',
        'asked_amount' => 'decimal:2',
    ];

    /**
     * 网关记录状态
     */
    public function status(): string
    {
        return self::STATUSES[$this->status] ?? '未知';
    }
}

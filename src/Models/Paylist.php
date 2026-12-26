<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property int    $id         记录ID
 * @property int    $userid     用户ID
 * @property numeric-string $total      总金额
 * @property int    $status     状态
 * @property int    $invoice_id 账单ID
 * @property string $tradeno    网关识别码
 * @property string $gateway    支付网关
 * @property int    $datetime   创建时间
 * @property numeric-string $asked_amount   向网关报的金额，按网关的单位
 * @property string $asked_currency 向网关报的币种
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

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property int    $id 申请ID
 * @property int    $user_id 用户ID
 * @property numeric-string $amount 金额
 * @property string $method 提现方式
 * @property string $account 收款账号
 * @property string $status 状态
 * @property string $note 退回的原因
 * @property int    $create_time 申请时间
 * @property int    $update_time 处理时间
 *
 * @mixin Builder
 */
final class Withdrawal extends Model
{
    public const array STATUSES = [
        'pending' => '待处理',
        'paid' => '已打款',
        'rejected' => '已退回',
    ];

    protected $connection = 'default';
    protected $table = 'withdrawal';
    protected $attributes = [
        'status' => 'pending',
        'note' => '',
        'update_time' => 0,
    ];
    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function status(): string
    {
        return self::STATUSES[$this->status];
    }
}

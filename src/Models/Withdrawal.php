<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;

/**
 * @property int $id
 * @property int $user_id
 * @property numeric-string $amount
 * @property string $method
 * @property string $account
 * @property string $status
 * @property string $note
 * @property int $create_time
 * @property int $update_time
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

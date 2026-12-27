<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purse;
use Illuminate\Database\Query\Builder;
use function time;

/**
 * @property int $id 记录ID
 * @property int $user_id 用户ID
 * @property string $purse 变动的是余额还是佣金
 * @property float $before 变动前的数
 * @property float $after 变动后的数
 * @property float $amount 变动总额
 * @property string $remark 备注
 * @property int $create_time 创建时间
 *
 * @mixin Builder
 */
final class UserMoneyLog extends Model
{
    protected $connection = 'default';
    protected $table = 'user_money_log';
    protected $attributes = [
        'remark' => '',
    ];
    protected $casts = [
        'before' => 'decimal:2',
        'after' => 'decimal:2',
        'amount' => 'decimal:2',
    ];

    public function add(
        int $user_id,
        float $before,
        float $after,
        float $amount,
        string $remark,
        Purse $purse
    ): void {
        $this->user_id = $user_id;
        $this->purse = $purse->value;
        $this->before = $before;
        $this->after = $after;
        $this->amount = $amount;
        $this->remark = $remark;
        $this->create_time = time();
        $this->save();
    }
}

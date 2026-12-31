<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purse;
use Illuminate\Database\Query\Builder;
use function time;

/**
 * @property int $id
 * @property int $user_id
 * @property string $purse
 * @property float $before
 * @property float $after
 * @property float $amount
 * @property string $remark
 * @property int $create_time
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

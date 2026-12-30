<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purchase\Content;
use Illuminate\Database\Query\Builder;

/**
 * @property int $id
 * @property int $user_id
 * @property int $product_id
 * @property string $product_type
 * @property string $product_name
 * @property string $product_content
 * @property string $coupon
 * @property numeric-string $price
 * @property string $status
 * @property int $create_time
 * @property int $update_time 激活过的订单是激活时间
 * @property string $activate_mode after_current 或 now
 * @property int $auto_renew
 * @property int $renew_notified
 * @property int $next_reset_at 0 为不重置
 * @property numeric-string|null $plan_credit 激活时退回余额的旧套餐剩余，没有顶掉旧套餐的为空
 *
 * @mixin Builder
 */
final class Order extends Model
{
    public const array STATUSES = [
        'pending_payment' => '等待中',
        'pending_activation' => '待激活',
        'activated' => '已激活',
        'expired' => '已过期',
        'cancelled' => '已取消',
        'refunded' => '已退款',
    ];

    public const array PRODUCT_TYPES = [
        'tabp' => '时间流量包',
        'time' => '时间包',
        'bandwidth' => '流量包',
        'topup' => '充值',
        'reset' => '重置流量',
    ];

    protected $connection = 'default';
    protected $table = 'order';
    protected $attributes = [
        'product_content' => '{}',
    ];
    protected $casts = [
        'price' => 'decimal:2',
        'plan_credit' => 'decimal:2',
    ];

    /**
     * 订单状态
     */
    public function status(): string
    {
        return self::STATUSES[$this->status] ?? '未知';
    }

    public function content(): Content
    {
        return Content::read($this->product_content);
    }

    /**
     * 订单商品类型
     */
    public function productType(): string
    {
        return self::PRODUCT_TYPES[$this->product_type] ?? '其他';
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purchase\Content;
use Illuminate\Database\Query\Builder;

/**
 * @property int    $id              订单ID
 * @property int    $user_id         提交用户ID
 * @property int    $product_id      商品ID
 * @property string $product_type    商品类型
 * @property string $product_name    商品名称
 * @property string $product_content 商品内容
 * @property string $coupon          订单优惠码
 * @property numeric-string $price           订单金额
 * @property string $status          订单状态
 * @property int    $create_time     创建时间
 * @property int    $update_time     更新时间，激活过的订单是激活时间
 * @property string $activate_mode   何时激活，after_current 或 now
 * @property int    $auto_renew      是否自动续费
 * @property int    $renew_notified  是否已通知续费余额不足
 * @property int    $next_reset_at   下次重置流量的时间，0 为不重置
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

    /**
     * 下单时的商品内容
     */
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

<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Query\Builder;
use function count;
use function in_array;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * @property int $id
 * @property string $type
 * @property int $user_id
 * @property int $order_id
 * @property string $content
 * @property numeric-string $price
 * @property string $status
 * @property int $create_time
 * @property int $update_time
 * @property int $pay_time
 *
 * @mixin Builder
 */
final class Invoice extends Model
{
    public const array STATUSES = [
        'unpaid' => '未支付',
        'paid_gateway' => '已支付（支付网关）',
        'paid_balance' => '已支付（账户余额）',
        'paid_admin' => '已支付（管理员）',
        'cancelled' => '已取消',
        'refunded_balance' => '已退款（账户余额）',
        'refunded_topup' => '已退款（余额已扣回）',
        'partially_paid' => '部分支付',
    ];

    protected $connection = 'default';
    protected $table = 'invoice';
    protected $attributes = [
        'content' => '{}',
    ];
    protected $casts = [
        'price' => 'decimal:2',
    ];

    /**
     * 账单状态
     */
    public function status(): string
    {
        return self::STATUSES[$this->status] ?? '未知';
    }

    public function type(): string
    {
        return match ($this->type) {
            'product' => '商品',
            'topup' => '充值',
            default => '未知',
        };
    }

    public function acceptsPayment(): bool
    {
        return in_array($this->status, ['unpaid', 'partially_paid'], true);
    }

    public function isPaid(): bool
    {
        return in_array($this->status, ['paid_gateway', 'paid_balance', 'paid_admin'], true);
    }

    public function addLine(string $name, string $price): void
    {
        $content = json_decode($this->content, true);
        $content[] = [
            'content_id' => count($content),
            'name' => $name,
            'price' => $price,
        ];
        $this->content = json_encode($content, JSON_THROW_ON_ERROR);
    }

    public function isSettled(): bool
    {
        return ! $this->acceptsPayment()
            && ! ($this->type === 'topup' && (new Order())->where('id', $this->order_id)->where('status', 'pending_activation')->exists());
    }
}

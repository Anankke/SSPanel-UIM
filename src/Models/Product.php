<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purchase\Content;
use App\Services\Purchase\Period;
use Illuminate\Database\Query\Builder;

/**
 * @property int    $id          商品ID
 * @property string $type        类型
 * @property string $name        名称
 * @property numeric-string $price       售价
 * @property string $content     内容
 * @property string $limit       购买限制
 * @property int    $status      销售状态
 * @property int    $create_time 创建时间
 * @property int    $update_time 更新时间
 * @property int    $sale_count  累计销量
 * @property int    $stock       库存
 * @property int    $display_order 显示次序，小的在前
 *
 * @mixin Builder
 */
final class Product extends Model
{
    protected $connection = 'default';
    protected $table = 'product';
    protected $attributes = [
        'content' => '{}',
        'limit' => '{}',
    ];
    protected $casts = [
        'price' => 'decimal:2',
    ];

    /**
     * 商品状态
     */
    public function status(): string
    {
        return $this->status ? '正常' : '下架';
    }

    public function content(): Content
    {
        return Content::read($this->content);
    }

    public function canAutoRenew(): bool
    {
        return $this->type === 'tabp' && $this->content()->auto_renew;
    }

    /**
     * @return non-empty-list<Period> its own time first
     */
    public function periods(): array
    {
        $content = $this->content();

        return [new Period($content->time, $this->price), ...$content->periods];
    }

    /**
     * @param int|null $days null for its own time
     */
    public function period(?int $days): ?Period
    {
        foreach ($this->periods() as $period) {
            if ($days === null || $period->days === $days) {
                return $period;
            }
        }

        return null;
    }

    /**
     * 商品类型
     */
    public function type(): string
    {
        return match ($this->type) {
            'tabp' => '时间流量包',
            'time' => '时间包',
            'bandwidth' => '流量包',
            default => '其他',
        };
    }

    /**
     * 商品库存
     */
    public function stock(): string|int
    {
        return $this->stock < 0 ? '无限制' : $this->stock;
    }
}

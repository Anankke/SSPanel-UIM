<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Purchase\Content;
use App\Services\Purchase\Period;
use Illuminate\Database\Query\Builder;

/**
 * @property int $id
 * @property string $type
 * @property string $name
 * @property numeric-string $price
 * @property string $content
 * @property string $limit
 * @property int $status
 * @property int $create_time
 * @property int $update_time
 * @property int $sale_count
 * @property int $stock
 * @property int $display_order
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

    /** @return non-empty-list<Period> */
    public function periods(): array
    {
        $content = $this->content();

        return [new Period($content->time, $this->price), ...$content->periods];
    }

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

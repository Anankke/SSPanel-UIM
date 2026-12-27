<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Config;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Purchase\Content;
use App\Services\Purchase\PlanTime;
use App\Utils\Tools;
use function array_filter;
use function ceil;
use function implode;
use function json_encode;
use function max;
use function round;
use function strtotime;
use function time;

/**
 * What a user has now, the way V2Board tells it.
 */
final readonly class Plan
{
    // Clients take 0 for no plan.
    private const WITHOUT_ORDER = -1;

    private function __construct(private User $user, private ?Order $order)
    {
    }

    /**
     * Returns null for a user who cannot use any node.
     */
    public static function of(User $user): ?self
    {
        if ($user->class < 0 || ($user->class === 0 && ! Config::obtain('free_node_access'))) {
            return null;
        }

        $orders = Order::query()->where('user_id', $user->id)
            ->where('product_type', 'tabp')
            ->where('status', 'activated');
        $orders->orderBy('update_time', 'desc')->orderBy('id', 'desc');

        return new self($user, $user->class === 0 ? null : $orders->first());
    }

    public static function endOf(User $user): ?int
    {
        return $user->class <= 0 ? null : (int) strtotime($user->class_expire);
    }

    /**
     * Only what is sold for a time that V2Board has a name for can be shown.
     */
    public static function forSale(Product $product): bool
    {
        return $product->type === 'tabp' && $product->status === 1 && array_filter(
            [Periods::RESET => null] + Periods::prices($product),
            static fn (?int $price): bool => $price !== null
        ) !== [];
    }

    /**
     * @param array<string, int|null> $prices
     *
     * @return array<string, mixed>
     */
    public static function describe(int $id, string $name, Content $content, array $prices): array
    {
        return [
            'id' => $id,
            'group_id' => $content->node_group ?? 0,
            'name' => $name,
            'content' => self::text($content),
            'tags' => [],
            'transfer_enable' => (int) round($content->bandwidth),
            'speed_limit' => $content->speed_limit ?: null,
            'device_limit' => $content->ip_limit ?: null,
            'capacity_limit' => null,
            'show' => 1,
            'sell' => 1,
            'renew' => 1,
            'sort' => $id,
            'reset_traffic_method' => $content->reset_days > 0 ? 1 : 2,
        ] + $prices;
    }

    public function id(): int
    {
        return $this->order->product_id ?? self::WITHOUT_ORDER;
    }

    public function nextReset(): ?int
    {
        return PlanTime::nextReset($this->user);
    }

    public function daysToReset(): ?int
    {
        $at = $this->nextReset();

        return $at === null ? null : max((int) ceil(($at - time()) / 86400), 0);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $product = Product::query()->find($this->id());
        $content = $this->order?->content() ?? Content::read((string) json_encode([
            'bandwidth' => Tools::bToGB($this->user->transfer_enable),
            'class' => $this->user->class,
            'node_group' => $this->user->node_group,
            'speed_limit' => $this->user->node_speedlimit,
            'ip_limit' => $this->user->node_iplimit,
        ]));

        return self::describe(
            $this->id(),
            $this->order->product_name ?? '等级 ' . $this->user->class,
            $content,
            [Periods::RESET => Periods::prices($product)[Periods::RESET]]
                + Periods::prices($product !== null && self::forSale($product) ? $product : null)
        );
    }

    private static function text(Content $content): string
    {
        return implode('，', array_filter([
            ...$content->highlights(),
            '流量 ' . $content->bandwidth . ' GB',
            '等级 ' . $content->class,
            $content->speed_limit ? '限速 ' . $content->speed_limit . ' Mbps' : '',
            $content->ip_limit ? '最多 ' . $content->ip_limit . ' 台设备同时在线' : '',
            $content->reset_days > 0 ? '每 ' . $content->reset_days . ' 天重置流量' : '',
        ]));
    }
}

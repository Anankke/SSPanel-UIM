<?php

declare(strict_types=1);

namespace App\Controllers\UserApi;

use App\Models\Product;
use App\Services\Purchase\Period;
use function array_fill_keys;
use function array_keys;

/**
 * V2Board names the lengths a plan is sold for, we count the days.
 */
final class Periods
{
    public const RESET = 'reset_price';

    private const DAYS = [
        'month_price' => [28, 31],
        'quarter_price' => [84, 93],
        'half_year_price' => [168, 186],
        'year_price' => [360, 372],
        'two_year_price' => [720, 744],
        'three_year_price' => [1080, 1116],
    ];

    public static function name(int $days): ?string
    {
        foreach (self::DAYS as $name => [$least, $most]) {
            if ($days >= $least && $days <= $most) {
                return $name;
            }
        }

        return null;
    }

    public static function find(Product $product, string $name): ?Period
    {
        foreach ($product->periods() as $period) {
            if (self::name($period->days) === $name) {
                return $period;
            }
        }

        return null;
    }

    /**
     * Themes offer a price that is missing, and hide one that is null.
     *
     * @return array<string, int|null>
     */
    public static function prices(?Product $product): array
    {
        $prices = array_fill_keys([...array_keys(self::DAYS), 'onetime_price', self::RESET], null);

        foreach ($product?->periods() ?? [] as $period) {
            $name = self::name($period->days);

            if ($name !== null) {
                $prices[$name] ??= Base::cents($period->price);
            }
        }

        $reset_price = $product?->content()->reset_price;

        return [self::RESET => $reset_price === null ? null : Base::cents($reset_price)] + $prices;
    }
}

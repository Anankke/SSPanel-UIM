<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Node;
use App\Services\Node\RateRanges;
use Illuminate\Support\Collection;
use function array_map;
use function date;
use function gmdate;
use function is_numeric;
use function json_decode;
use function max;
use function range;
use function sprintf;
use function strtotime;

final class DynamicRate
{
    public const RANGES = 2;
    private const METHODS = [0 => 'logistic', 1 => 'linear'];

    /**
     * 这个节点此刻几倍，计费和给人看的都问这里
     */
    public static function now(Node $node): float
    {
        return self::at($node, (int) date('H'), (int) date('i'));
    }

    /**
     * @return list<float> 每个整点几倍
     */
    public static function ofDay(Node $node): array
    {
        return array_map(static fn (int $hour): float => self::at($node, $hour, 0), range(0, 23));
    }

    /**
     * @param Collection<int, Node> $nodes
     *
     * @return array<int, float>
     */
    public static function highestOf(Collection $nodes): array
    {
        $behind = $nodes->pluck('parent_id')->filter()->unique();
        $landings = $behind->isEmpty() ? [] : Node::query()->whereIn('id', $behind)->get()->keyBy('id');

        return $nodes->map(static fn (Node $node): float => self::highest($landings[$node->parent_id] ?? $node))->all();
    }

    public static function ranges(Node $node): RateRanges
    {
        return RateRanges::of(json_decode($node->dynamic_rate_config, true)['ranges'] ?? []);
    }

    public static function getRateByTime(
        float $max_rate,
        int $max_rate_time,
        float $min_rate,
        int $min_rate_time,
        int $time,
        string $method = 'logistic',
    ): float {
        if (! self::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time)) {
            return 1;
        }

        if ($time === $max_rate_time || $max_rate_time === $min_rate_time || $max_rate === $min_rate) {
            return $max_rate;
        }

        if ($time === $min_rate_time) {
            return $min_rate;
        }

        if ($time < $min_rate_time) {
            $time += 24;
        }

        if ($time > $max_rate_time) {
            $min_rate_time += 24;
        }

        return match ($method) {
            'logistic' => self::logistic($max_rate, $max_rate_time, $min_rate, $min_rate_time, $time),
            'linear' => self::linear($max_rate, $max_rate_time, $min_rate, $min_rate_time, $time),
        };
    }

    public static function validateData(
        float $max_rate,
        int $max_rate_time,
        float $min_rate,
        int $min_rate_time,
    ): bool {
        return ! ($max_rate < 0 ||
            $min_rate < 0 ||
            $max_rate > 999 ||
            $min_rate > 999 ||
            $max_rate_time < 0 ||
            $min_rate_time < 0 ||
            $max_rate_time > 24 ||
            $min_rate_time > 24 ||
            $min_rate_time > $max_rate_time);
    }

    public static function logistic(
        float $max_rate,
        int $max_rate_time,
        float $min_rate,
        int $min_rate_time,
        int $time,
    ): float {
        $k = $time < $max_rate_time ? -0.7 : 1.3;
        $e = M_E;

        return round(
            ($max_rate - $min_rate) / (1 + $e ** ($k * ($time - ($max_rate_time + $min_rate_time) / 2))) + $min_rate,
            2
        );
    }

    public static function linear(
        float $max_rate,
        int $max_rate_time,
        float $min_rate,
        int $min_rate_time,
        int $time,
    ): float {
        $k = ($max_rate - $min_rate) / ($max_rate_time - $min_rate_time);
        $b = $max_rate - $k * $max_rate_time;

        return round(
            $k * $time + $b,
            2
        );
    }

    private static function highest(Node $node): float
    {
        if (! $node->is_dynamic_rate || $node->dynamic_rate_type !== self::RANGES) {
            return max(self::ofDay($node));
        }

        $ranges = self::ranges($node);
        $times = ['00:00'];

        foreach ($ranges->ranges as $range) {
            $times[] = $range['start'];
            $times[] = gmdate('H:i', strtotime($range['end'] . ' UTC') + 60);
        }

        return max(array_map(static fn (string $time): float => $ranges->at($time) ?? $node->traffic_rate, $times));
    }

    private static function at(Node $node, int $hour, int $minute): float
    {
        if (! $node->is_dynamic_rate) {
            return $node->traffic_rate;
        }

        if ($node->dynamic_rate_type === self::RANGES) {
            return self::ranges($node)->at(sprintf('%02d:%02d', $hour, $minute)) ?? $node->traffic_rate;
        }

        $method = self::METHODS[$node->dynamic_rate_type] ?? null;
        $config = json_decode($node->dynamic_rate_config, true);

        foreach (['max_rate', 'max_rate_time', 'min_rate', 'min_rate_time'] as $key) {
            if ($method === null || ! is_numeric($config[$key] ?? null)) {
                return $node->traffic_rate;
            }
        }

        return self::getRateByTime(
            (float) $config['max_rate'],
            (int) $config['max_rate_time'],
            (float) $config['min_rate'],
            (int) $config['min_rate_time'],
            $hour,
            $method
        );
    }
}

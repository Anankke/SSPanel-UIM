<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Node;
use App\Services\DynamicRate;
use App\Services\Node\Region;
use Illuminate\Support\Collection;
use function array_count_values;
use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function arsort;
use function ceil;
use function count;
use function implode;
use function in_array;
use function round;
use function sort;
use function str_contains;

/**
 * @phpstan-type Choice array{value: string, text: string, count: int, is_chosen: bool}
 */
final readonly class NodeChoice
{
    private const MANY = 20;

    /**
     * @param Collection<int, Node> $chosen
     * @param Choice|null $daily
     * @param list<Choice> $regions
     * @param list<Choice> $rates
     * @param list<Choice> $tags
     */
    private function __construct(
        public Only $only,
        public int $total,
        public Collection $chosen,
        public ?array $daily,
        public bool $has_high_rates,
        public array $regions,
        public array $rates,
        public array $tags,
    ) {
    }

    /**
     * @param Collection<int, Node> $nodes
     */
    public static function of(Collection $nodes, mixed $value): self
    {
        $only = Only::of($value);
        $chosen = $only->nodes($nodes);
        $daily = Only::daily();
        $low = $daily->nodes($nodes);
        $has_daily = $daily->rate > 0 && count($low) > 0 && count($low) < count($nodes);
        $can_pick = count($nodes) > self::MANY;

        return new self(
            $only,
            count($nodes),
            $chosen,
            $has_daily ? self::choice((string) $daily, self::upTo((float) $daily->rate), count($low), (string) $only === (string) $daily) : null,
            $has_daily && $chosen->diff($low)->isNotEmpty(),
            $can_pick ? self::regions($nodes, $only) : [],
            $can_pick ? self::rates($nodes, $only) : [],
            $can_pick ? self::tags($nodes, $only) : [],
        );
    }

    public function isShown(): bool
    {
        return $this->daily !== null || $this->regions !== [] || ! $this->only->isAll();
    }

    public function isEmpty(): bool
    {
        return ! $this->only->isAll() && $this->chosen->isEmpty();
    }

    public function isPicked(): bool
    {
        return ! $this->only->isAll() && ! ($this->daily['is_chosen'] ?? false);
    }

    public function text(): string
    {
        return implode('，', array_filter([
            implode('、', array_map(Region::name(...), $this->only->regions)),
            $this->only->rate === null ? '' : self::upTo($this->only->rate),
            implode('、', $this->only->tags),
        ]));
    }

    /**
     * @param Collection<int, Node> $nodes
     *
     * @return list<Choice>
     */
    private static function regions(Collection $nodes, Only $only): array
    {
        $counts = array_count_values($nodes->map(static fn (Node $node): string => Region::of($node->name))->all());
        arsort($counts);
        $unknown = array_filter([Region::UNKNOWN => $counts[Region::UNKNOWN] ?? 0]);
        unset($counts[Region::UNKNOWN]);
        $counts += $unknown;

        return array_map(
            static fn (string $code, int $count): array => self::choice($code, Region::name($code), $count, in_array($code, $only->regions, true)),
            array_keys($counts),
            $counts
        );
    }

    /**
     * @param Collection<int, Node> $nodes
     *
     * @return list<Choice>
     */
    private static function rates(Collection $nodes, Only $only): array
    {
        $rates = DynamicRate::highestOf($nodes);
        // A rate with more decimals than a link takes is rounded up, so that its own node stays within it.
        $limits = array_unique(array_map(static fn (float $rate): float => ceil(round($rate * 1e6, 3)) / 1e6, $rates));
        sort($limits);
        $limits = array_unique([...array_slice($limits, 0, -1), ...$only->rate === null ? [] : [$only->rate]]);
        sort($limits);

        return array_map(static fn (float $limit): array => self::choice(
            Only::number($limit) . 'x',
            self::upTo($limit),
            count(array_filter($rates, static fn (float $rate): bool => $rate <= $limit)),
            $limit === $only->rate
        ), $limits);
    }

    /**
     * @param Collection<int, Node> $nodes
     *
     * @return list<Choice>
     */
    private static function tags(Collection $nodes, Only $only): array
    {
        $choices = [];

        foreach (Only::knownTags() as $code => $text) {
            $count = count($nodes->filter(static fn (Node $node): bool => str_contains($node->name, $text)));
            $choices[] = self::choice($code, $text, $count, isset($only->tags[$code]));
        }

        return array_slice(array_filter($choices, static fn (array $choice): bool => $choice['count'] > 0), 0);
    }

    private static function upTo(float $rate): string
    {
        return Only::number($rate) . ' 倍以内';
    }

    /**
     * @return Choice
     */
    private static function choice(string $value, string $text, int $count, bool $is_chosen): array
    {
        return ['value' => $value, 'text' => $text, 'count' => $count, 'is_chosen' => $is_chosen];
    }
}

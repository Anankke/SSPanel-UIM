<?php

declare(strict_types=1);

namespace App\Services\Subscribe;

use App\Models\Config;
use App\Models\Node;
use App\Models\User;
use App\Services\DynamicRate;
use App\Services\Node\Region;
use App\Services\Subscribe;
use Illuminate\Support\Collection;
use Stringable;
use function array_all;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function min;
use function number_format;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function rtrim;
use function sort;
use function str_contains;
use function strlen;
use function trim;

final readonly class Only implements Stringable
{
    private const MAX_LENGTH = 500;
    private const NOTHING = '-';
    private const RATE = '\d{1,3}(?:\.\d{1,6})?';

    /**
     * @param list<string> $regions
     * @param array<string, string> $tags
     */
    private function __construct(
        public array $regions = [],
        public ?float $rate = null,
        public array $tags = [],
        private bool $is_nothing = false,
    ) {
    }

    public function __toString(): string
    {
        return $this->is_nothing ? self::NOTHING : implode('-', [
            ...$this->regions,
            ...$this->rate === null ? [] : [self::number($this->rate) . 'x'],
            ...array_keys($this->tags),
        ]);
    }

    public static function of(mixed $value): self
    {
        $given = is_array($value) ? $value : [$value ?? ''];
        $strings = array_filter($given, is_string(...));
        $text = implode('-', array_diff($strings, ['']));

        if ($strings !== $given || strlen($text) > self::MAX_LENGTH) {
            return new self(is_nothing: true);
        }

        $words = $text === '' ? [] : array_unique(explode('-', $text));
        $known = $words === [] ? [] : self::knownTags();
        $regions = $rates = $tags = [];
        $is_nothing = false;

        foreach ($words as $word) {
            if (preg_match('/^[A-Z]{2}$/D', $word) === 1) {
                $regions[] = $word;
            } elseif (preg_match('/^(' . self::RATE . ')x$/D', $word, $match) === 1) {
                $rates[] = (float) $match[1];
            } elseif (isset($known[$word])) {
                $tags[$word] = $known[$word];
            } else {
                $is_nothing = true;
            }
        }

        sort($regions);
        ksort($tags);

        return new self($regions, $rates === [] ? null : min($rates), $tags, $is_nothing);
    }

    /**
     * @return array<string, string>
     */
    public static function knownTags(): array
    {
        $tags = [];

        foreach (preg_split('/[,，\n]/u', self::setting('subscribe_tags')) ?: [] as $tag) {
            if (preg_match('/^\s*(?![A-Z]{2}\s*=)([A-Za-z][A-Za-z0-9_]*)\s*=\s*(\S.*?)\s*$/Du', $tag, $match) === 1) {
                $tags[$match[1]] = $match[2];
            }
        }

        return $tags;
    }

    public static function daily(): self
    {
        return preg_match('/^(' . self::RATE . ')x?$/Di', trim(self::setting('subscribe_daily_rate')), $match) === 1
            ? self::of($match[1] . 'x')
            : new self(is_nothing: true);
    }

    public static function number(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.');
    }

    /**
     * @param array<mixed> $written
     * @param array<mixed> $own of the template
     */
    public function hasNone(array $written, array $own = []): bool
    {
        return ! $this->isAll() && $written === [] && $own === [];
    }

    public function isAll(): bool
    {
        return (string) $this === '';
    }

    public function query(): string
    {
        return $this->isAll() ? '' : '?only=' . $this;
    }

    public function link(User $user, string $format): string
    {
        return Subscribe::getUniversalSubLink($user) . '/' . $format . $this->query();
    }

    /**
     * @param Collection<int, Node> $nodes what is left of those of the user
     *
     * @return array<string> the names of the others
     */
    public function leftOut(User $user, Collection $nodes): array
    {
        return $this->isAll() ? [] : array_diff(Subscribe::getUserNodes($user)->pluck('name')->all(), $nodes->pluck('name')->all());
    }

    /**
     * @param string $rules of Clash or Surge
     * @param array<string> $policies
     */
    public static function rejected(string $rules, array $policies): string
    {
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $policies));
        $before = '(?:MATCH|FINAL)[ \t]*,|(?:AND|OR|NOT)[ \t]*,.*\)[ \t]*,|[^,\n]*-REGEX[ \t]*,.*,|[^,\n]+,(?![ \t]*\()[^,\n]*,';

        return $policies === [] ? $rules : (string) preg_replace(
            "~^([ \t]*(?i:{$before}))[ \t]*\"?(?:{$names})\"?(?=[ \t]*(?:,|\$)|[ \t]+(?:#|;|//))~m",
            '$1REJECT',
            $rules
        );
    }

    /**
     * @param Collection<int, Node> $nodes
     *
     * @return Collection<int, Node>
     */
    public function nodes(Collection $nodes): Collection
    {
        if ($this->isAll()) {
            return $nodes;
        }

        $rates = $this->rate === null || $this->is_nothing ? [] : DynamicRate::highestOf($nodes);

        return $nodes->filter(fn (Node $node, int $index): bool => ! $this->is_nothing
            && ($this->regions === [] || in_array(Region::of($node->name), $this->regions, true))
            && ($this->rate === null || $rates[$index] <= $this->rate)
            && array_all($this->tags, static fn (string $text): bool => str_contains($node->name, $text)))->values();
    }

    private static function setting(string $item): string
    {
        $value = Config::obtain($item);

        return is_string($value) ? $value : '';
    }
}

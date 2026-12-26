<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function get_object_vars;
use function is_numeric;
use function json_decode;
use function json_encode;
use function preg_replace;
use function sprintf;
use function trim;
use const JSON_THROW_ON_ERROR;

/**
 * What a product gives, stored as JSON in the product and copied into its orders.
 * A null limit leaves that of the user as it is.
 */
final readonly class Content
{
    private const array KEYS = [
        'tabp' => ['time', 'bandwidth', 'class', 'class_time', 'node_group', 'speed_limit', 'ip_limit', 'reset_days', 'reset_price', 'periods', 'auto_renew', 'description'],
        'time' => ['time', 'class', 'class_time', 'node_group', 'speed_limit', 'ip_limit', 'periods', 'description'],
        'bandwidth' => ['bandwidth', 'description'],
        'topup' => ['amount'],
    ];

    public int $time;
    public int $class;
    public int $class_time;
    public int|float $bandwidth;
    public int $reset_days;
    public ?int $node_group;
    public ?int $speed_limit;
    public ?int $ip_limit;
    /**
     * What it costs to have the traffic start over at once, null when that is not sold.
     *
     * @var numeric-string|null
     */
    public ?string $reset_price;
    public ?string $amount;
    public bool $auto_renew;
    public string $description;

    /**
     * @param array<string, mixed> $values
     * @param list<Period> $periods of a product, those it is sold for besides its own time; of an order, the one bought
     */
    private function __construct(array $values, public array $periods)
    {
        $number = static fn (string $key): int|float|null => is_numeric($values[$key] ?? null) ? $values[$key] + 0 : null;

        $this->time = (int) $number('time');
        $this->class = (int) $number('class');
        $this->class_time = (int) $number('class_time');
        $this->bandwidth = $number('bandwidth') ?? 0;
        $this->reset_days = (int) $number('reset_days');
        $this->node_group = self::toInt($number('node_group'));
        $this->speed_limit = self::toInt($number('speed_limit'));
        $this->ip_limit = self::toInt($number('ip_limit'));
        $this->reset_price = $number('reset_price') > 0 ? sprintf('%.2F', $number('reset_price')) : null;
        $this->amount = isset($values['amount']) ? (string) $values['amount'] : null;
        $this->auto_renew = (bool) ($number('auto_renew') ?? 1);
        $this->description = trim((string) preg_replace('/\s*\R\s*/u', "\n", (string) ($values['description'] ?? '')));
    }

    public static function read(string $json): self
    {
        $values = json_decode($json, true) ?? [];

        return new self($values, array_map(
            static fn (array $period): Period => new Period($period['days'], $period['price']),
            array_values($values['periods'] ?? [])
        ));
    }

    /**
     * @param array<string, mixed> $values
     *
     * @throws Refused when a product of this type cannot be sold like this
     */
    public static function of(string $type, array $values): self
    {
        $values = array_intersect_key($values, array_flip(self::KEYS[$type] ?? []));
        $periods = Period::parse((string) ($values['periods'] ?? ''));
        $numbers = array_diff_key($values, ['periods' => null, 'description' => null]);

        foreach ($numbers as $value) {
            if ($value !== '' && $value !== null && ! is_numeric($value)) {
                throw new Refused('无效商品数据');
            }
        }

        $content = new self($values, $periods);
        $days = [$content->time, ...array_column($periods, 'days')];

        if (count($days) !== count(array_unique($days))) {
            throw new Refused('同一个天数只能有一个价格');
        }

        $complete = match ($type) {
            'tabp' => $content->time > 0 && $content->class_time > 0 && $content->bandwidth > 0,
            'time' => $content->time > 0 && $content->class_time > 0,
            'bandwidth' => $content->bandwidth > 0,
            'topup' => $content->amount !== null,
            default => false,
        };

        if (! $complete) {
            throw new Refused('无效商品数据');
        }

        return $content;
    }

    /**
     * What an order for this period gives.
     */
    public function lasting(Period $period): self
    {
        $days = $period->days === $this->time ? [] : ['time' => $period->days, 'class_time' => $period->days];

        return new self(['auto_renew' => 1, 'description' => '', ...$days] + get_object_vars($this), [$period]);
    }

    /**
     * @return list<string> what the shop says about the product, line by line
     */
    public function highlights(): array
    {
        return $this->description === '' ? [] : explode("\n", $this->description);
    }

    public function toJson(string $type): string
    {
        $values = array_intersect_key(['auto_renew' => 0] + get_object_vars($this), array_flip(self::KEYS[$type]));

        if ($this->reset_days === 0) {
            unset($values['reset_days']);
        }

        if ($this->periods === []) {
            unset($values['periods']);
        }

        if ($this->auto_renew) {
            unset($values['auto_renew']);
        }

        if ($this->description === '') {
            unset($values['description']);
        }

        return json_encode(array_filter($values, static fn (mixed $value): bool => $value !== null), JSON_THROW_ON_ERROR);
    }

    private static function toInt(int|float|null $number): ?int
    {
        return $number === null ? null : (int) $number;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Node;

use InvalidArgumentException;
use function array_map;
use function explode;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function preg_match;
use function trim;

/**
 * 一天里按时段变的倍率：按分钟比，两头都含，先写的先算
 */
final readonly class RateRanges
{
    private const TIME = '(?:[01]\d|2[0-3]):[0-5]\d';
    private const MAX_RATE = 999;

    /**
     * @param list<array{start: string, end: string, rate: float}> $ranges
     */
    private function __construct(public array $ranges)
    {
    }

    /**
     * @param mixed $ranges 存着的，或者旧站的；看不懂的、起点晚于终点的不算
     */
    public static function of(mixed $ranges): self
    {
        $valid = [];

        foreach (is_array($ranges) ? $ranges : [] as $range) {
            [$start, $end, $rate] = [$range['start'] ?? null, $range['end'] ?? null, $range['rate'] ?? null];

            if (self::isTime($start) && self::isTime($end) && $start <= $end && is_numeric($rate) && $rate >= 0) {
                $valid[] = ['start' => $start, 'end' => $end, 'rate' => (float) $rate];
            }
        }

        return new self($valid);
    }

    /**
     * @param string $text 一行一段：起点-终点，空格，倍率
     *
     * @throws InvalidArgumentException
     */
    public static function parse(string $text): self
    {
        $text = trim($text);

        return new self($text === '' ? [] : array_map(self::line(...), explode("\n", $text)));
    }

    /**
     * @param string $time 时:分
     *
     * @return float|null 不在任何一段里时为 null
     */
    public function at(string $time): ?float
    {
        foreach ($this->ranges as $range) {
            if ($range['start'] <= $time && $time <= $range['end']) {
                return $range['rate'];
            }
        }

        return null;
    }

    public function text(): string
    {
        return implode("\n", array_map(
            static fn (array $range): string => $range['start'] . '-' . $range['end'] . ' ' . $range['rate'],
            $this->ranges
        ));
    }

    /**
     * @return array{start: string, end: string, rate: float}
     */
    private static function line(string $line): array
    {
        $line = trim($line);

        if (preg_match('/^(' . self::TIME . ')\s*-\s*(' . self::TIME . ')\s+(\d{1,3}(?:\.\d{1,2})?)$/D', $line, $match) !== 1
            || (float) $match[3] > self::MAX_RATE) {
            throw new InvalidArgumentException('看不懂这个时段：' . $line . '。每行写起点、终点和倍率，例如 19:00-23:59 2');
        }

        if ($match[1] > $match[2]) {
            throw new InvalidArgumentException('时段 ' . $line . ' 的起点晚于终点，跨零点的请拆成两段写');
        }

        return ['start' => $match[1], 'end' => $match[2], 'rate' => (float) $match[3]];
    }

    /**
     * @phpstan-assert-if-true string $time
     */
    private static function isTime(mixed $time): bool
    {
        return is_string($time) && preg_match('/^' . self::TIME . '$/D', $time) === 1;
    }
}

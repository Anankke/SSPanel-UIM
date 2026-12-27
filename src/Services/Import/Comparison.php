<?php

declare(strict_types=1);

namespace App\Services\Import;

use function array_keys;
use function count;
use function is_bool;

/**
 * What came out of asking both sites the same.
 */
final class Comparison
{
    /**
     * @var array<string, int> what was looked at => how many values of it
     */
    public array $compared = [];

    /**
     * @var array<string, int> difference that is meant to be => how often
     */
    public array $expected = [];

    /**
     * @var list<string>
     */
    public array $differences = [];

    public function expect(string $what): void
    {
        $this->expected[$what] = ($this->expected[$what] ?? 0) + 1;
    }

    /**
     * @param string $what for the count
     * @param string $whose where a difference is, for the reader
     * @param array<string, bool|int|string> $old
     * @param array<string, bool|int|string> $new
     */
    public function compare(string $what, string $whose, array $old, array $new): void
    {
        $keys = array_keys($old + $new);
        $this->compared[$what] = ($this->compared[$what] ?? 0) + count($keys);

        foreach ($keys as $key) {
            $before = $old[$key] ?? '';
            $after = $new[$key] ?? '';

            if ($before !== $after) {
                $this->differences[] = $whose . '，' . $key . '：旧站 ' . self::show($before) . '，新站 ' . self::show($after);
            }
        }
    }

    private static function show(bool|int|string $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '是' : '否',
            $value === '' => '（没有）',
            default => (string) $value,
        };
    }
}

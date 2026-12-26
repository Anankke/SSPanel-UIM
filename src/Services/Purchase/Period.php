<?php

declare(strict_types=1);

namespace App\Services\Purchase;

use function array_map;
use function bcadd;
use function explode;
use function is_numeric;
use function preg_match;
use function trim;

/**
 * A length that a product is sold for, at a price of its own.
 */
final readonly class Period
{
    /**
     * @param numeric-string $price
     */
    public function __construct(public int $days, public string $price)
    {
    }

    /**
     * @param string $text one period on a line: its days, a space and its price
     *
     * @return list<self>
     *
     * @throws Refused
     */
    public static function parse(string $text): array
    {
        $text = trim($text);

        return $text === '' ? [] : array_map(static function (string $line): self {
            if (preg_match('/^([1-9]\d{0,4})\s+(\d{1,9}(?:\.\d{1,2})?)$/D', trim($line), $match) !== 1
                || ! is_numeric($match[2])) {
                throw new Refused('看不懂这个周期：' . $line . '。每行写天数和价格，中间空一格，例如 90 55.00');
            }

            return new self((int) $match[1], bcadd($match[2], '0', 2));
        }, explode("\n", $text));
    }
}

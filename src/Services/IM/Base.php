<?php

declare(strict_types=1);

namespace App\Services\IM;

use function array_column;
use function array_filter;
use function array_merge;
use function array_pop;
use function array_slice;
use function count;
use function end;
use function implode;
use function intdiv;
use function mb_convert_encoding;
use function mb_scrub;
use function mb_strlen;
use function mb_substr;
use function preg_split;
use function str_contains;
use function str_replace;
use function strlen;
use function trim;

abstract class Base
{
    public const string CUT = '……';
    protected const array TIMEOUTS = ['connect_timeout' => 10, 'timeout' => 30];

    public function send(string $to, string $msg): void
    {
        $this->deliver($to, $this->fit([new Span(mb_scrub($msg, 'UTF-8'))], [], self::CUT));
    }

    // $end is never cut. With {count} in $cut only whole lines are left out; it counts those that are not blank.
    public function sendHtml(string $to, string $html, string $end = '', string $cut = self::CUT): void
    {
        $spans = HtmlReader::read($html);
        $end = HtmlReader::read($end);
        $this->deliver($to, $this->fit($spans, $spans === [] || $end === [] ? $end : [new Span("\n\n"), ...$end], $cut));
    }

    /** @param list<Span> $spans */
    abstract protected function deliver(string $to, array $spans): void;

    /** @param list<Span> $spans */
    abstract protected function fits(array $spans): bool;

    protected static function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * @param list<Span> $spans
     * @param list<Span> $end
     *
     * @return list<Span>
     */
    private function fit(array $spans, array $end, string $cut): array
    {
        $whole = self::join($spans, $end);

        if ($this->fits($whole)) {
            return $whole;
        }

        $text = implode('', array_column($spans, 'text'));
        $lines = str_contains($cut, '{count}') ? (array) preg_split('/(?<=\n)/', $text) : null;
        $message = static function (int $kept) use ($spans, $end, $cut, $lines): array {
            $left = array_filter(array_slice($lines ?? [], $kept), static fn (string $line): bool => trim($line) !== '');

            return self::join(
                self::start($spans, $lines === null ? $kept : mb_strlen(implode('', array_slice($lines, 0, $kept)))),
                HtmlReader::read(str_replace('{count}', (string) count($left), $cut)),
                $end
            );
        };
        $kept = 0;
        $most = $lines === null ? mb_strlen($text) : count($lines);

        while ($kept < $most) {
            $middle = intdiv($kept + $most + 1, 2);

            if ($this->fits($message($middle))) {
                $kept = $middle;
            } else {
                $most = $middle - 1;
            }
        }

        return $message($kept);
    }

    /**
     * @param list<Span> ...$parts
     *
     * @return list<Span>
     */
    private static function join(array ...$parts): array
    {
        $spans = [];

        foreach (array_merge(...$parts) as $span) {
            Span::add($spans, $span);
        }

        return $spans;
    }

    /**
     * @param list<Span> $spans
     *
     * @return list<Span>
     */
    private static function start(array $spans, int $length): array
    {
        $start = [];

        foreach ($spans as $span) {
            if ($length < mb_strlen($span->text)) {
                break;
            }

            $start[] = $span;
            $length -= mb_strlen($span->text);
        }

        $next = $spans[count($start)] ?? null;

        if ($next?->url === null) {
            return $length > 0 && $next !== null ? [...$start, $next->with(mb_substr($next->text, 0, $length))] : $start;
        }

        while ($start !== [] && end($start)->url === $next->url) {
            array_pop($start);
        }

        return $start;
    }
}

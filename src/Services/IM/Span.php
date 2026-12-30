<?php

declare(strict_types=1);

namespace App\Services\IM;

use function array_key_last;
use function get_object_vars;

final readonly class Span
{
    public function __construct(
        public string $text,
        public bool $bold = false,
        public bool $italic = false,
        public bool $underline = false,
        public bool $strike = false,
        public bool $code = false,
        public ?string $url = null
    ) {
    }

    /**
     * @param list<self> $spans
     */
    public static function add(array &$spans, self $next): void
    {
        $last = array_key_last($spans);

        if ($last !== null && $spans[$last]->looksLike($next)) {
            $spans[$last] = $next->with($spans[$last]->text . $next->text);
        } else {
            $spans[] = $next;
        }
    }

    public function looksLike(self $other): bool
    {
        return get_object_vars($this->with('')) === get_object_vars($other->with(''));
    }

    public function with(string $text): self
    {
        return new self($text, $this->bold, $this->italic, $this->underline, $this->strike, $this->code, $this->url);
    }
}

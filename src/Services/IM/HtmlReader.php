<?php

declare(strict_types=1);

namespace App\Services\IM;

use App\Services\Mail;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use function array_key_last;
use function array_pop;
use function in_array;
use function max;
use function min;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function trim;
use const LIBXML_NOERROR;

final class HtmlReader
{
    private const array UNSEEN = ['head', 'script', 'style', 'template', 'noscript', 'iframe', 'object', 'audio', 'video'];
    private const array APART = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'blockquote', 'ul', 'ol', 'dl', 'table', 'figure'];
    private const array ON_ITS_OWN = [
        'address', 'article', 'aside', 'caption', 'center', 'dd', 'details', 'div', 'dt', 'figcaption', 'footer', 'form',
        'header', 'li', 'main', 'nav', 'section', 'summary', 'tr',
    ];
    private const array BOLD = ['b', 'strong', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const string PAGE = '/user/announcement';
    private const array CODE = ['code', 'kbd', 'pre', 'samp', 'tt'];

    /**
     * @var list<Span>
     */
    private array $spans = [];
    private int $breaks = 0;
    private ?Span $space = null;
    private bool $atMarker = false;
    private int $rowBreaks = 0;

    /**
     * @var list<int|null>
     */
    private array $lists = [];

    private function __construct()
    {
    }

    /**
     * @return list<Span>
     */
    public static function read(string $html): array
    {
        $reader = new self();
        $reader->readAll(HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8'), new Span(''));

        return $reader->spans;
    }

    private function readAll(Node $parent, Span $style): void
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof Text) {
                $this->readText($node->data, $style, $parent);
            } elseif ($node instanceof Element && ! in_array($node->localName, self::UNSEEN, true)) {
                $this->readElement($node, $style);
            }
        }
    }

    private function readText(string $text, Span $style, Node $parent): void
    {
        if ($parent instanceof Element && $parent->closest('pre') !== null) {
            $this->write(rtrim($text, "\n"), $style);
            $this->breaks += strlen($text) - strlen(rtrim($text, "\n"));

            return;
        }

        $text = (string) preg_replace('/[\s\x{A0}]+/u', ' ', $text);

        if (str_starts_with($text, ' ')) {
            $this->space ??= $style;
        }

        $this->write(trim($text, ' '), $style);

        if (str_ends_with($text, ' ')) {
            $this->space ??= $style;
        }
    }

    private function readElement(Element $element, Span $style): void
    {
        $name = $element->localName;
        $apart = self::distance($element);
        $this->breaks = $this->atMarker ? 0 : max($this->breaks, $apart);

        match ($name) {
            'br' => $this->breaks += 1,
            'hr' => $this->write('——————————', new Span('')),
            'img' => $this->readImage($element, $style),
            'ul', 'ol' => $this->readList($element, $style),
            'li' => $this->startItem(),
            'tr' => $this->rowBreaks = $this->breaks,
            'td', 'th' => $this->startCell($element),
            default => null,
        };

        if ($name !== 'ul' && $name !== 'ol') {
            $this->readAll($element, self::styleOf($element, $style));
        }

        if ($name === 'a') {
            $this->addAddress($element->getAttribute('href') ?? '', $element->textContent, $style);
        }

        if (in_array($name, ['li', 'td', 'th'], true)) {
            $this->atMarker = false;
        }

        $this->breaks = max($this->breaks, $apart);
    }

    private static function distance(Element $element): int
    {
        $name = $element->localName;

        return match (true) {
            in_array($name, self::APART, true) => $element->parentElement?->closest('li, table') === null ? 2 : 1,
            $name === 'hr', in_array($name, self::ON_ITS_OWN, true) => 1,
            default => 0,
        };
    }

    private function readList(Element $list, Span $style): void
    {
        $this->lists[] = $list->localName === 'ol' ? (int) ($list->getAttribute('start') ?? 1) : null;
        $this->readAll($list, $style);
        array_pop($this->lists);
    }

    private function startItem(): void
    {
        $list = array_key_last($this->lists);
        $marker = '•';

        if ($list !== null && $this->lists[$list] !== null) {
            $marker = $this->lists[$list] . '.';
            $this->lists[$list] += 1;
        }

        $this->write(str_repeat('    ', (int) $list) . $marker . ' ', new Span(''));
        $this->atMarker = true;
    }

    private function startCell(Element $cell): void
    {
        if ($cell->previousElementSibling === null) {
            return;
        }

        $this->breaks = $this->rowBreaks;
        $this->space = null;
        $this->write(' | ', new Span(''));
        $this->atMarker = true;
    }

    private function readImage(Element $image, Span $style): void
    {
        $text = trim($image->getAttribute('alt') ?? '');
        $text = $text === '' ? '图片' : $text;
        $source = $image->getAttribute('src') ?? '';

        if (! in_array(self::resolve($source)?->getScheme(), ['http', 'https'], true)) {
            $text .= '（见站内公告）';
            $source = self::PAGE;
        }

        $this->write($text, new Span('', url: $style->url ?? self::link($source)));

        if ($style->url === null) {
            $this->addAddress($source, $text, $style);
        }
    }

    private function addAddress(string $address, string $text, Span $style): void
    {
        $address = trim($address);

        if (preg_match('/^mailto:([^?]+)/i', $address, $mail) === 1) {
            $address = $mail[1];
        } elseif ($address === '' || self::link($address) !== null || preg_match('/^(mailto|javascript|data|file|cid|[a-z]):/i', $address) === 1) {
            return;
        } else {
            $address = preg_match('/^[a-z][a-z0-9+.-]*:/i', $address) === 1 ? $address : (string) self::resolve($address);
            $address .= ' ';
        }

        if (! str_contains($text, trim($address))) {
            $this->write('（' . $address . '）', $style);
        }
    }

    private function write(string $text, Span $style): void
    {
        if ($text === '') {
            return;
        }

        if ($this->spans !== []) {
            if ($this->breaks > 0) {
                $this->add(str_repeat("\n", min($this->breaks, 2)), new Span(''));
            } elseif ($this->space !== null && ! $this->atMarker) {
                $this->add(' ', $this->space);
            }
        }

        $this->breaks = 0;
        $this->space = null;
        $this->atMarker = false;
        $this->rowBreaks = 0;
        $this->add($text, $style);
    }

    private function add(string $text, Span $style): void
    {
        $last = array_key_last($this->spans);

        if ($last !== null && $this->spans[$last]->looksLike($style)) {
            $this->spans[$last] = $style->with($this->spans[$last]->text . $text);
        } else {
            $this->spans[] = $style->with($text);
        }
    }

    private static function styleOf(Element $element, Span $style): Span
    {
        $name = $element->localName;
        $css = $element->getAttribute('style') ?? '';

        return new Span(
            '',
            $style->bold || in_array($name, self::BOLD, true) || preg_match('/font-weight:\s*(bold|[6-9]00)/i', $css) === 1,
            $style->italic || in_array($name, ['i', 'em'], true) || preg_match('/font-style:\s*italic/i', $css) === 1,
            $style->underline || in_array($name, ['u', 'ins'], true) || preg_match('/text-decoration[^;]*underline/i', $css) === 1,
            $style->strike || in_array($name, ['s', 'strike', 'del'], true) || preg_match('/text-decoration[^;]*line-through/i', $css) === 1,
            $style->code || in_array($name, self::CODE, true),
            $name === 'a' ? self::link($element->getAttribute('href') ?? '') : $style->url
        );
    }

    private static function resolve(string $address): ?Uri
    {
        try {
            return UriResolver::resolve(new Uri(Mail::siteUrl() . self::PAGE), new Uri(trim($address)));
        } catch (MalformedUriException) {
            return null;
        }
    }

    private static function link(string $address): ?string
    {
        $url = self::resolve($address);

        return trim($address) !== '' && $url !== null && in_array($url->getScheme(), ['http', 'https'], true)
            && preg_match('/\.|^\[/', $url->getHost()) === 1 ? (string) $url : null;
    }
}

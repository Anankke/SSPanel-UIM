<?php

declare(strict_types=1);

namespace App\Services;

use Dom\HTMLDocument;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\UriInterface;
use function preg_match;
use function trim;
use const LIBXML_NOERROR;

// The editor writes addresses relative to a page of the site.
final class AnnContent
{
    public const string PAGE = '/user/announcement';
    private const array ADDRESSES = ['href', 'src', 'poster'];

    public static function forMail(string $html): string
    {
        $page = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8');
        $is_changed = false;

        foreach (self::ADDRESSES as $attribute) {
            foreach ($page->querySelectorAll("[{$attribute}]") as $element) {
                $address = $element->getAttribute($attribute) ?? '';
                $url = preg_match('/^\s*(?:$|#|[a-z][a-z0-9+.-]*:)/i', $address) === 1 ? null : self::resolve($address);

                if ($url !== null) {
                    $element->setAttribute($attribute, (string) $url);
                    $is_changed = true;
                }
            }
        }

        return $is_changed ? $page->body->innerHTML ?? $html : $html;
    }

    public static function resolve(string $address): ?UriInterface
    {
        try {
            return UriResolver::resolve(new Uri(Mail::siteUrl() . self::PAGE), new Uri(trim($address)));
        } catch (MalformedUriException) {
            return null;
        }
    }
}

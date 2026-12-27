<?php

declare(strict_types=1);

use App\Services\AssetVersion;
use App\Services\DB;
use App\Services\View;

require_once dirname(__DIR__, 2) . '/app/predefine.php';

beforeEach(function () {
    $this->public = BASE_PATH . '/public';
    $this->previousUser = $GLOBALS['user'] ?? null;
    $this->previousBeginTime = View::$beginTime ?? 0.0;
    View::$beginTime = microtime(true);
    DB::connection()->beginTransaction();
    importTestSettings();
});

afterEach(function () {
    DB::connection()->rollBack();
    View::$beginTime = $this->previousBeginTime;
    $GLOBALS['user'] = $this->previousUser;
});

/**
 * @return list<string> the stylesheets, scripts and images of the panel that are named without their version
 */
function unversionedAssets(string $html): array
{
    preg_match_all('~/[\w./-]+\.(?:css|m?js|png|jpe?g|gif|svg|webp|avif|ico)\b(?!\?v=)~', $html, $matches);

    return array_values(array_filter($matches[0], static fn (string $path): bool => is_file(BASE_PATH . '/public' . $path)));
}

/**
 * @return Generator<string>
 */
function filesWithExtension(string $extension, string ...$directories): Generator
{
    foreach ($directories as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === $extension) {
                yield $file->getPathname();
            }
        }
    }
}

it('changes the address of a stylesheet, script or image with its content only', function (string $extension) {
    $path = '/assets/version-test.' . $extension;
    $address = function (string $content, int $time) use ($path): string {
        file_put_contents($this->public . $path, $content);
        touch($this->public . $path, $time);

        return AssetVersion::addTo('<x src="' . $path . '">');
    };

    try {
        $first = $address('a', 1700000000);
        $touched = $address('a', 1800000000);
        $changed = $address('b', 1800000000);
    } finally {
        unlink($this->public . $path);
    }

    expect($first)->toMatch('~^<x src="' . $path . '\?v=[0-9a-f]{8}">$~')
        ->and($touched)->toBe($first)
        ->and($changed)->toMatch('~^<x src="' . $path . '\?v=[0-9a-f]{8}">$~')->not->toBe($first);
})->with(['css', 'js', 'svg']);

it('leaves every other address as it is', function (string $html) {
    expect(AssetVersion::addTo($html))->toBe($html);
})->with([
    '<script src="//cdn.example.com/assets/js/panel.js"></script>',
    '<script src="https://cdn.example.com/assets/js/panel.js"></script>',
    '<script src="/assets/js/panel.js?v=1"></script>',
    '<script src="/assets/js/no-such-file.js"></script>',
    '<img src="/images/no-such-file.svg"><a href="/user">/assets/js/panel.js</a>',
]);

it('names the stylesheets, scripts and images of a page by their version', function (string $theme) {
    siteSetting('theme', $theme);
    $GLOBALS['user'] = null;

    $page = (string) $this->get('/auth/login')->getBody();

    expect($page)->toContain('"/assets/js/simplewebauthn.min.js?v=' . AssetVersion::of($this->public . '/assets/js/simplewebauthn.min.js') . '"')
        ->and(unversionedAssets($page))->toBe([]);
})->with(static fn (): array => array_map('basename', glob(dirname(__DIR__, 2) . '/resources/views/*', GLOB_ONLYDIR)));

it('finds no template that names a stylesheet, script or image in a way that gets no version', function () {
    $missed = [];

    foreach (filesWithExtension('tpl', ...glob(BASE_PATH . '/resources/views*'), ...glob(BASE_PATH . '/local/views*')) as $template) {
        $missed[$template] = unversionedAssets(AssetVersion::addTo(file_get_contents($template)));
    }

    expect($missed)->not->toBeEmpty()
        ->and(array_filter($missed))->toBe([]);
});

it('names the images and fonts in the stylesheets by the version of their content', function () {
    $named = $expected = [];

    foreach (filesWithExtension('css', $this->public . '/assets', $this->public . '/theme') as $stylesheet) {
        preg_match_all('~url\((["\']?)(?!data:|https?:|//|#)([^"\')?]+)([^"\')]*)\1\)~', file_get_contents($stylesheet), $matches, PREG_SET_ORDER);

        foreach ($matches as [, , $path, $query]) {
            $named[] = $stylesheet . ': ' . $path . $query;
            $expected[] = $stylesheet . ': ' . $path . '?v=' . AssetVersion::of(dirname($stylesheet) . '/' . $path);
        }
    }

    expect($named)->not->toBeEmpty()->toBe($expected);
});

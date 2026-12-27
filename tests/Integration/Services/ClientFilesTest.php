<?php

declare(strict_types=1);

use App\Services\ClientFiles;
use App\Services\DB;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

beforeEach(function () {
    DB::init();
    DB::connection()->beginTransaction();
    importTestSettings();
    $this->root = sys_get_temp_dir() . '/uim-clients-' . bin2hex(random_bytes(6));

    foreach (['config', 'storage', 'public/clients'] as $directory) {
        mkdir($this->root . '/' . $directory, 0700, true);
    }

    $this->list = fn (string ...$sources): int|false => file_put_contents($this->root . '/config/clients.json', json_encode(['clients' => [[
        'name' => 'App',
        'tagMethod' => 'github_release',
        'gitRepo' => 'owner/app',
        'savePath' => 'public/clients/',
        'downloads' => array_map(
            static fn (string $name, string $source): array => ['sourceName' => $source, 'saveName' => $name],
            array_keys($sources),
            $sources
        ),
    ]]]));
    // Runs with these answers of GitHub, returns what was asked for.
    $this->get = function (bool $latest, Response ...$answers): array {
        $asked = [];
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::tap(static function ($request) use (&$asked): void {
            $asked[] = (string) $request->getUri();
        }));
        ob_start();

        try {
            (new ClientFiles($this->root, new Client(['handler' => $stack])))->get($latest);
            $this->error = null;
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage();
        } finally {
            ob_end_clean();
        }

        return $asked;
    };
    $this->tag = static fn (string $tag): Response => new Response(200, [], json_encode(['tag_name' => $tag]));
    $this->file = fn (string $name): string|false => @file_get_contents($this->root . '/public/clients/' . $name);
});

afterEach(function () {
    DB::connection()->rollBack();
    exec('rm -rf ' . escapeshellarg($this->root));
});

it('gets what is missing or comes from another place now, and no newer release', function () {
    $api = 'https://api.github.com/repos/owner/app/releases/latest';
    $releases = 'https://github.com/owner/app/releases/download/';
    ($this->list)(...['a.exe' => 'a-%tagName1%.exe', 'b.dmg' => 'b %tagName%.dmg']);

    expect(($this->get)(false, ($this->tag)('v1.0'), new Response(200, [], 'a1'), new Response(200, [], 'b1')))
        ->toBe([$api, $releases . 'v1.0/a-1.0.exe', $releases . 'v1.0/b%20v1.0.dmg'])
        ->and($this->error)->toBeNull()
        ->and(($this->get)(false))->toBe([]);

    unlink($this->root . '/public/clients/a.exe');
    expect(($this->get)(false, ($this->tag)('v2.0'), new Response(200, [], 'a2')))->toBe([$api, $releases . 'v2.0/a-2.0.exe'])
        ->and(($this->file)('a.exe'))->toBe('a2')
        ->and(($this->file)('b.dmg'))->toBe('b1');

    ($this->list)(...['a.exe' => 'a-%tagName1%.exe', 'b.dmg' => 'new-%tagName%.dmg']);
    expect(($this->get)(false, ($this->tag)('v2.0'), new Response(200, [], 'b2')))->toBe([$api, $releases . 'v2.0/new-v2.0.dmg'])
        ->and(($this->file)('b.dmg'))->toBe('b2')
        ->and(($this->get)(true, ($this->tag)('v3.0'), new Response(200, [], 'a3'), new Response(200, [], 'b3')))->toHaveCount(3)
        ->and(($this->file)('a.exe'))->toBe('a3');
});

it('goes on after a file that fails and keeps the old one', function () {
    ($this->list)(...['a.exe' => 'a.exe', 'b.dmg' => 'b.dmg']);
    file_put_contents($this->root . '/public/clients/a.exe', 'old');

    ($this->get)(false, ($this->tag)('v1.0'), new Response(404), new Response(200, [], 'b1'));

    expect($this->error)->toStartWith('a.exe：')->toContain('404')->not->toContain('b.dmg')
        ->and(($this->file)('a.exe'))->toBe('old')
        ->and(($this->file)('b.dmg'))->toBe('b1')
        ->and(scandir($this->root . '/public/clients'))->toHaveCount(4);
});

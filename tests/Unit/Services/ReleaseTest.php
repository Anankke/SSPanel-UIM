<?php

declare(strict_types=1);

use App\Services\Release;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

function releaseFrom(Response|ConnectException $answer): Release
{
    return new Release(new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]));
}

it('reads the version from the latest release', function () {
    expect(releaseFrom(new Response(200, [], '{"tag_name":"26.3.1","name":"26.3.1"}'))->getLatestVersion())
        ->toBe('26.3.1');
});

it('says why there is no version', function (Response|ConnectException $answer, string $reason) {
    expect(static fn () => releaseFrom($answer)->getLatestVersion())->toThrow(RuntimeException::class, $reason);
})->with([
    'rate limited' => [new Response(403, [], '{"message":"API rate limit exceeded"}'), 'GitHub 返回 403'],
    'unreachable' => [new ConnectException('timed out', new Request('GET', '/')), '连不上 GitHub'],
    'not JSON' => [new Response(200, [], '<html></html>'), 'GitHub 返回的内容里没有版本号'],
    'no version tag' => [new Response(200, [], '{"tag_name":"uim"}'), 'GitHub 返回的内容里没有版本号'],
]);

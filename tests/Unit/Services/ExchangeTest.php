<?php

declare(strict_types=1);

use App\Services\Cache;
use App\Services\Exchange;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

const EXCHANGE_FIRST = '[{"date":"2026-12-24","base":"CNY","quote":"USD","rate":0.15},{"date":"2026-12-24","base":"CNY","quote":"EUR","rate":0.14}]';
const EXCHANGE_SECOND = '{"date":"2026-12-24","cny":{"usd":0.151,"eur":0.141,"cny":1}}';

beforeEach(function () {
    exchangeRates(null);
    $this->sources = new MockHandler();
    $this->exchange = new Exchange(new Client(['handler' => HandlerStack::create($this->sources)]));
});

afterEach(function () {
    exchangeRates(null);
});

it('asks the first source once an hour', function () {
    $this->sources->append(new Response(200, [], EXCHANGE_FIRST));

    expect($this->exchange->exchange(100, 'CNY', 'USD'))->toBe(15.0)
        ->and($this->exchange->exchange(100, 'CNY', 'EUR'))->toBe(14.0)
        ->and((new Cache())->initRedis()->ttl('exchange_rates_fresh:CNY'))->toBeGreaterThan(3500)
        ->and((new Cache())->initRedis()->ttl('exchange_rates:CNY'))->toBeGreaterThan(3 * 86400 - 100);
});

it('asks the second source when the first has no rates', function (int $status, string $body) {
    $this->sources->append(new Response($status, [], $body), new Response(200, [], EXCHANGE_SECOND));

    expect($this->exchange->exchange(100, 'CNY', 'USD'))->toBe(15.1);
})->with([
    'refused' => [403, '<title>Just a moment...</title>'],
    'no JSON' => [200, '<html>'],
    'no rates' => [200, '[]'],
]);

it('goes on with the last rates while neither source answers', function () {
    exchangeRates(['USD' => 0.149], false);
    $this->sources->append(new Response(503), new Response(503));

    expect($this->exchange->exchange(100, 'CNY', 'USD'))->toBe(14.9)
        ->and($this->exchange->exchange(100, 'CNY', 'USD'))->toBe(14.9)
        ->and((new Cache())->initRedis()->ttl('exchange_rates:CNY'))->toBeLessThanOrEqual(60);
});

it('knows a currency by the rates, and does not deny one without them', function () {
    exchangeRates(['USD' => 0.15]);

    expect($this->exchange->knows('USD'))->toBeTrue()
        ->and($this->exchange->knows('XXX'))->toBeFalse();

    exchangeRates(null);
    $this->sources->append(new Response(503), new Response(503));

    expect($this->exchange->knows('XXX'))->toBeTrue();
});

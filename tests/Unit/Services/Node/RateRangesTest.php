<?php

declare(strict_types=1);

use App\Services\Node\RateRanges;

it('reads a range on each line and writes them back', function () {
    $ranges = RateRanges::parse(" 00:00-07:59 0.5\r\n19:00 - 23:59  2\n");

    expect($ranges->ranges)->toBe([['start' => '00:00', 'end' => '07:59', 'rate' => 0.5], ['start' => '19:00', 'end' => '23:59', 'rate' => 2.0]])
        ->and($ranges->text())->toBe("00:00-07:59 0.5\n19:00-23:59 2")
        ->and(RateRanges::parse('')->ranges)->toBe([]);
});

it('counts both ends in and takes the first that fits', function (string $time, ?float $rate) {
    expect(RateRanges::parse("08:00-09:30 0.5\n09:00-10:00 3")->at($time))->toBe($rate);
})->with([['07:59', null], ['08:00', 0.5], ['09:30', 0.5], ['09:31', 3.0], ['10:00', 3.0], ['10:01', null]]);

it('says what is wrong with a line', function (string $line, string $message) {
    expect(static fn () => RateRanges::parse($line))->toThrow(InvalidArgumentException::class, $message);
})->with([
    ['19:00 2', '看不懂这个时段：19:00 2'],
    ['19:00-24:00 2', '看不懂这个时段'],
    ['19:00-20:00 1000', '看不懂这个时段'],
    ['22:00-02:00 2', '跨零点的请拆成两段写'],
]);

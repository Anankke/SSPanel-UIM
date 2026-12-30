<?php

declare(strict_types=1);

use App\Models\Node;
use App\Services\DynamicRate;

function dynamicRateNode(int $type, array $config, int $is_dynamic = 1): Node
{
    return (new Node())->forceFill([
        'traffic_rate' => 1.5, 'is_dynamic_rate' => $is_dynamic, 'dynamic_rate_type' => $type, 'dynamic_rate_config' => json_encode($config),
    ]);
}

it('gets full day rates', function () {
    $max_rate = 3;
    $max_rate_time = 22;
    $min_rate = 0.5;
    $min_rate_time = 3;

    $expected_rates = [
        2.14, 1.36, 0.81, 0.5, 0.51, 0.51, 0.53, 0.55, 0.6, 0.7, 0.87, 1.15,
        1.53, 1.97, 2.35, 2.63, 2.8, 2.9, 2.95, 2.97, 2.99, 2.99, 3.0, 2.69,
    ];

    $rates = DynamicRate::ofDay(dynamicRateNode(0, compact('max_rate', 'max_rate_time', 'min_rate', 'min_rate_time')));

    expect($rates)->toBe($expected_rates);
});

it('gets rate by time', function () {
    $max_rate = 3;
    $max_rate_time = 22;
    $min_rate = 0.5;
    $min_rate_time = 3;
    $method = 'logistic';

    $expected_rate = 2.69;

    $rate = DynamicRate::getRateByTime($max_rate, $max_rate_time, $min_rate, $min_rate_time, -1, $method);

    expect($rate)->toBe($expected_rate);
});

it('validates data correctly', function () {
    $max_rate = 3;
    $max_rate_time = 22;
    $min_rate = 0.5;
    $min_rate_time = 3;

    expect(DynamicRate::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time))->toBeTrue();

    // Test with invalid max rate
    $max_rate = -1;
    expect(DynamicRate::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time))->toBeFalse();

    // Test with invalid max rate time
    $max_rate = 3;
    $max_rate_time = 25;
    expect(DynamicRate::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time))->toBeFalse();

    // Test with invalid min rate
    $max_rate_time = 22;
    $min_rate = -1;
    expect(DynamicRate::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time))->toBeFalse();

    // Test with invalid min rate time
    $min_rate = 0.5;
    $min_rate_time = -1;
    expect(DynamicRate::validateData($max_rate, $max_rate_time, $min_rate, $min_rate_time))->toBeFalse();
});

it('calculates logistic rate', function () {
    $max_rate = 3;
    $max_rate_time = 22;
    $min_rate = 0.5;
    $min_rate_time = 3;
    $time = 6;

    $expected_rate = 0.53;

    $rate = DynamicRate::logistic($max_rate, $max_rate_time, $min_rate, $min_rate_time, $time);

    expect($rate)->toBe($expected_rate);
});

it('calculates linear rate', function () {
    $max_rate = 3;
    $max_rate_time = 22;
    $min_rate = 0.5;
    $min_rate_time = 3;
    $time = 6;

    $expected_rate = 0.89;

    $rate = DynamicRate::linear($max_rate, $max_rate_time, $min_rate, $min_rate_time, $time);

    expect($rate)->toBe($expected_rate);
});

it('has the usual rate outside of the ranges', function () {
    $ranges = [
        ['start' => '00:00', 'end' => '07:59', 'rate' => 0.5],
        ['start' => '07:00', 'end' => '09:00', 'rate' => 3],
        ['start' => '19:30', 'end' => '23:59', 'rate' => 2],
    ];
    $rates = DynamicRate::ofDay(dynamicRateNode(DynamicRate::RANGES, ['ranges' => $ranges]));

    expect(array_slice($rates, 0, 11))->toBe([0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 3.0, 3.0, 1.5])
        ->and(array_slice($rates, 18))->toBe([1.5, 1.5, 2.0, 2.0, 2.0, 2.0]);
});

it('has the usual rate when it cannot tell another', function (int $type, array $config, int $is_dynamic = 1) {
    expect(array_unique(DynamicRate::ofDay(dynamicRateNode($type, $config, $is_dynamic))))->toBe([1.5]);
})->with([
    'a kind that is not there' => [9, ['max_rate' => 3, 'max_rate_time' => 22, 'min_rate' => 1, 'min_rate_time' => 3]],
    'no numbers' => [0, []],
    'empty numbers' => [1, ['max_rate' => '', 'max_rate_time' => '', 'min_rate' => '', 'min_rate_time' => '']],
    'no ranges' => [DynamicRate::RANGES, []],
    'switched off' => [DynamicRate::RANGES, ['ranges' => [['start' => '00:00', 'end' => '23:59', 'rate' => 9]]], 0],
]);

it('knows the highest rate of a day', function (int $type, array $config, float $highest, int $is_dynamic = 1) {
    expect(DynamicRate::highestOf(collect([dynamicRateNode($type, $config, $is_dynamic)])))->toBe([$highest]);
})->with([
    'between two hours' => [DynamicRate::RANGES, ['ranges' => [['start' => '12:10', 'end' => '12:20', 'rate' => 9]]], 9.0],
    'the usual one, between two ranges' => [
        DynamicRate::RANGES,
        ['ranges' => [['start' => '00:00', 'end' => '11:59', 'rate' => 1], ['start' => '12:01', 'end' => '23:59', 'rate' => 1]]],
        1.5,
    ],
    'never the usual one' => [DynamicRate::RANGES, ['ranges' => [['start' => '00:00', 'end' => '23:59', 'rate' => 0.5]]], 0.5],
    'of a range behind an earlier one' => [
        DynamicRate::RANGES,
        ['ranges' => [['start' => '10:00', 'end' => '14:00', 'rate' => 2], ['start' => '12:00', 'end' => '13:00', 'rate' => 9]]],
        2.0,
    ],
    'of a range partly behind an earlier one' => [
        DynamicRate::RANGES,
        ['ranges' => [['start' => '10:00', 'end' => '14:00', 'rate' => 2], ['start' => '12:00', 'end' => '14:01', 'rate' => 9]]],
        9.0,
    ],
    'with the two rates swapped' => [1, ['max_rate' => 1, 'max_rate_time' => 22, 'min_rate' => 9, 'min_rate_time' => 3], 9.0],
    'by the hour' => [0, ['max_rate' => 3, 'max_rate_time' => 22, 'min_rate' => 0.5, 'min_rate_time' => 3], 3.0],
    'switched off' => [DynamicRate::RANGES, ['ranges' => [['start' => '00:00', 'end' => '23:59', 'rate' => 9]]], 1.5, 0],
]);

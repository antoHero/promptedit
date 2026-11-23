<?php

use App\Pixelforge\Money;

test('formats nanodollars exactly', function (int $nano, string $expected) {
    expect(Money::formatNano($nano))->toBe($expected);
})->with([
    [0, '0.000000000'],
    [1, '0.000000001'],
    [46_125_000, '0.046125000'],
    [12_500_000_000, '12.500000000'],
]);

test('parseNano round-trips', function (string $amount) {
    expect(Money::formatNano(Money::parseNano($amount)))->toBe($amount);
})->with(['0.000000000', '0.169080000', '0.373875000', '1.000000001', '25.500000000']);

test('parseNano accepts short forms', function () {
    expect(Money::parseNano('0.5'))->toBe(500_000_000)
        ->and(Money::parseNano('3'))->toBe(3_000_000_000);
});

test('parseNano rejects over-precise input', function () {
    Money::parseNano('0.1234567891');
})->throws(InvalidArgumentException::class);

test('rounded display is half-up and display-only', function () {
    expect(Money::formatPicoRounded(467_343_750_000, 6))->toBe('0.467344')
        ->and(Money::formatPicoRounded(467_343_750_000, 2))->toBe('0.47');
});
